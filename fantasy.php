<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/lib/cricket_math.php';

$pdo = db();
$tableMissing = false;

// Auto-ensure Fantasy & Private League tables exist
try {
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS fantasy_teams (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          user_id INT UNSIGNED NOT NULL,
          match_id INT UNSIGNED NOT NULL,
          team_name VARCHAR(80) NOT NULL DEFAULT \'My Fantasy XI\',
          captain_player_id INT UNSIGNED NOT NULL,
          vice_captain_player_id INT UNSIGNED NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          UNIQUE KEY uq_ft_user_match (user_id, match_id),
          KEY idx_ft_match (match_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS fantasy_team_players (
          fantasy_team_id INT UNSIGNED NOT NULL,
          player_id INT UNSIGNED NOT NULL,
          PRIMARY KEY (fantasy_team_id, player_id),
          KEY idx_ftp_player (player_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS fantasy_leagues (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          name VARCHAR(80) NOT NULL,
          invite_code VARCHAR(12) NOT NULL,
          tournament_id INT UNSIGNED NULL,
          owner_user_id INT UNSIGNED NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (id),
          UNIQUE KEY uq_fl_code (invite_code),
          KEY idx_fl_owner (owner_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS fantasy_league_members (
          league_id INT UNSIGNED NOT NULL,
          user_id INT UNSIGNED NOT NULL,
          joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (league_id, user_id),
          KEY idx_flm_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ');
} catch (Throwable $e) {
    $tableMissing = true;
}

$u = current_user();
$isAdmin = $u && ($u['role'] ?? '') === 'admin';

$matches = $pdo->query('
    SELECT m.id, m.match_name, m.match_date, m.status, m.tournament_id, t.tournament_name
    FROM matches m
    LEFT JOIN tournaments t ON t.id = m.tournament_id
    ORDER BY m.match_date DESC, m.id DESC
    LIMIT 40
')->fetchAll() ?: [];

$matchId = isset($_GET['match_id']) ? (int)$_GET['match_id'] : (count($matches) ? (int)$matches[0]['id'] : 0);
$selectedMatch = null;
foreach ($matches as $m) {
    if ((int)$m['id'] === $matchId) {
        $selectedMatch = $m;
        break;
    }
}

$viewTab = (string)($_GET['tab'] ?? 'match');
if (!in_array($viewTab, ['match', 'season', 'leagues'], true)) {
    $viewTab = 'match';
}
$selectedLeagueId = isset($_GET['league_id']) ? (int)$_GET['league_id'] : 0;

$isMatchLocked = $selectedMatch ? cp_is_fantasy_locked((string)($selectedMatch['status'] ?? '')) : false;

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$u) {
        $err = 'Please log in to continue.';
    } elseif (!verify_csrf_token()) {
        $err = 'Invalid CSRF token. Please refresh and try again.';
    } else {
        $postAction = (string)($_POST['action'] ?? 'save_team');
        try {
            if ($postAction === 'create_league') {
                $lname = mb_substr(trim((string)($_POST['league_name'] ?? '')), 0, 80);
                if ($lname === '') {
                    throw new RuntimeException('Enter a name for your private league.');
                }
                $code = cp_generate_league_code(6);
                $tid = isset($selectedMatch['tournament_id']) && (int)$selectedMatch['tournament_id'] > 0 ? (int)$selectedMatch['tournament_id'] : null;
                $insL = $pdo->prepare('INSERT INTO fantasy_leagues (name, invite_code, tournament_id, owner_user_id) VALUES (:n, :c, :t, :o)');
                $insL->execute([':n' => $lname, ':c' => $code, ':t' => $tid, ':o' => (int)$u['id']]);
                $newLid = (int)$pdo->lastInsertId();
                $pdo->prepare('INSERT IGNORE INTO fantasy_league_members (league_id, user_id) VALUES (:l, :u)')->execute([':l' => $newLid, ':u' => (int)$u['id']]);
                $selectedLeagueId = $newLid;
                $viewTab = 'leagues';
                $msg = "Private league \"{$lname}\" created! Share invite code: {$code}";
            } elseif ($postAction === 'join_league') {
                $code = strtoupper(trim((string)($_POST['invite_code'] ?? '')));
                $stF = $pdo->prepare('SELECT id, name FROM fantasy_leagues WHERE invite_code = :c LIMIT 1');
                $stF->execute([':c' => $code]);
                $lg = $stF->fetch();
                if (!$lg) {
                    throw new RuntimeException('No league found with that invite code.');
                }
                $pdo->prepare('INSERT IGNORE INTO fantasy_league_members (league_id, user_id) VALUES (:l, :u)')->execute([':l' => (int)$lg['id'], ':u' => (int)$u['id']]);
                $selectedLeagueId = (int)$lg['id'];
                $viewTab = 'leagues';
                $msg = 'Joined league "' . $lg['name'] . '"!';
            } else {
                $postMatchId = (int)($_POST['match_id'] ?? 0);
                $stCheck = $pdo->prepare('SELECT status FROM matches WHERE id = :mid LIMIT 1');
                $stCheck->execute([':mid' => $postMatchId]);
                $mStatus = (string)($stCheck->fetchColumn() ?: '');
                $lockedNow = cp_is_fantasy_locked($mStatus);
                $adminOverride = $isAdmin && !empty($_POST['admin_override']);

                if ($lockedNow && !$adminOverride) {
                    throw new RuntimeException('This match is ' . strtoupper($mStatus) . ' — Fantasy XI edits are locked.');
                }

                $teamName = mb_substr(trim((string)($_POST['team_name'] ?? 'My Fantasy XI')), 0, 80);
                if ($teamName === '') $teamName = 'My Fantasy XI';

                $rawIds = isset($_POST['player_ids']) && is_array($_POST['player_ids']) ? $_POST['player_ids'] : [];
                $playerIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn($v) => $v > 0)));
                $captainId = (int)($_POST['captain_id'] ?? 0);
                $viceCaptainId = (int)($_POST['vice_captain_id'] ?? 0);

                if ($postMatchId <= 0) {
                    throw new RuntimeException('Please select a valid match.');
                } elseif (count($playerIds) < 1 || count($playerIds) > 11) {
                    throw new RuntimeException('Pick between 1 and 11 players for your Fantasy XI.');
                } elseif (!in_array($captainId, $playerIds, true)) {
                    throw new RuntimeException('Captain must be one of your selected players.');
                } elseif (count($playerIds) > 1 && (!in_array($viceCaptainId, $playerIds, true) || $viceCaptainId === $captainId)) {
                    throw new RuntimeException('Vice-Captain must be a different selected player.');
                }

                if ($viceCaptainId === 0 || $viceCaptainId === $captainId) {
                    $viceCaptainId = $captainId;
                }

                $pdo->beginTransaction();
                $st = $pdo->prepare('
                    INSERT INTO fantasy_teams (user_id, match_id, team_name, captain_player_id, vice_captain_player_id)
                    VALUES (:uid, :mid, :name, :cap, :vc)
                    ON DUPLICATE KEY UPDATE
                        team_name = VALUES(team_name),
                        captain_player_id = VALUES(captain_player_id),
                        vice_captain_player_id = VALUES(vice_captain_player_id)
                ');
                $st->execute([
                    ':uid' => (int)$u['id'],
                    ':mid' => $postMatchId,
                    ':name' => $teamName,
                    ':cap' => $captainId,
                    ':vc' => $viceCaptainId,
                ]);
                $idSt = $pdo->prepare('SELECT id FROM fantasy_teams WHERE user_id = :uid AND match_id = :mid LIMIT 1');
                $idSt->execute([':uid' => (int)$u['id'], ':mid' => $postMatchId]);
                $ftId = (int)$idSt->fetchColumn();

                $pdo->prepare('DELETE FROM fantasy_team_players WHERE fantasy_team_id = :ftid')->execute([':ftid' => $ftId]);
                $insP = $pdo->prepare('INSERT INTO fantasy_team_players (fantasy_team_id, player_id) VALUES (:ftid, :pid)');
                foreach ($playerIds as $pid) {
                    $insP->execute([':ftid' => $ftId, ':pid' => $pid]);
                }
                $pdo->commit();
                $matchId = $postMatchId;
                $msg = 'Fantasy XI saved! Scores update live from match points.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $err = $e->getMessage();
        }
    }
}

// Fetch user's private leagues
$myLeagues = [];
$leagueMemberIds = [];
if ($u && !$tableMissing) {
    try {
        $stL = $pdo->prepare('
            SELECT fl.*, (SELECT COUNT(*) FROM fantasy_league_members m2 WHERE m2.league_id = fl.id) AS member_count
            FROM fantasy_leagues fl
            JOIN fantasy_league_members m ON m.league_id = fl.id
            WHERE m.user_id = :uid
            ORDER BY fl.created_at DESC
        ');
        $stL->execute([':uid' => (int)$u['id']]);
        $myLeagues = $stL->fetchAll() ?: [];

        if ($selectedLeagueId > 0) {
            $stM = $pdo->prepare('SELECT user_id FROM fantasy_league_members WHERE league_id = :lid');
            $stM->execute([':lid' => $selectedLeagueId]);
            $leagueMemberIds = array_map('intval', $stM->fetchAll(PDO::FETCH_COLUMN) ?: []);
        }
    } catch (Throwable $e) {}
}

// Fetch player pool & points for selected match
$poolPlayers = [];
$pointsMap = [];
$myTeam = null;
$myPlayerIds = [];
$leaderboard = [];

if ($matchId > 0) {
    $stPool = $pdo->prepare('
        SELECT p.id, p.full_name, p.photo_path,
               COALESCE(SUM(s.points), 0) AS match_pts,
               COALESCE(SUM(s.runs), 0) AS match_runs,
               COALESCE(SUM(s.wickets), 0) AS match_wkts
        FROM players p
        LEFT JOIN player_match_stats s ON s.player_id = p.id AND s.match_id = :mid
        GROUP BY p.id, p.full_name, p.photo_path
        ORDER BY match_pts DESC, p.full_name ASC
    ');
    $stPool->execute([':mid' => $matchId]);
    $poolPlayers = $stPool->fetchAll() ?: [];

    foreach ($poolPlayers as $pp) {
        $pointsMap[(int)$pp['id']] = (float)$pp['match_pts'];
    }

    if (!$tableMissing) {
        try {
            if ($u) {
                $stMy = $pdo->prepare('SELECT * FROM fantasy_teams WHERE user_id = :uid AND match_id = :mid LIMIT 1');
                $stMy->execute([':uid' => (int)$u['id'], ':mid' => $matchId]);
                $myTeam = $stMy->fetch() ?: null;
                if ($myTeam) {
                    $stMp = $pdo->prepare('SELECT player_id FROM fantasy_team_players WHERE fantasy_team_id = :ftid');
                    $stMp->execute([':ftid' => (int)$myTeam['id']]);
                    $myPlayerIds = array_map('intval', $stMp->fetchAll(PDO::FETCH_COLUMN) ?: []);
                }
            }

            $stAll = $pdo->prepare('SELECT ft.*, u.name AS owner_name FROM fantasy_teams ft JOIN users u ON u.id = ft.user_id WHERE ft.match_id = :mid');
            $stAll->execute([':mid' => $matchId]);
            $allTeams = $stAll->fetchAll() ?: [];

            $stPlayers = $pdo->prepare('SELECT ftp.fantasy_team_id, ftp.player_id FROM fantasy_team_players ftp JOIN fantasy_teams ft ON ft.id = ftp.fantasy_team_id WHERE ft.match_id = :mid');
            $stPlayers->execute([':mid' => $matchId]);
            $byTeam = [];
            foreach ($stPlayers->fetchAll() ?: [] as $row) {
                $byTeam[(int)$row['fantasy_team_id']][] = (int)$row['player_id'];
            }

            foreach ($allTeams as $ft) {
                if ($selectedLeagueId > 0 && !in_array((int)$ft['user_id'], $leagueMemberIds, true)) {
                    continue;
                }
                $ftId = (int)$ft['id'];
                $pIds = $byTeam[$ftId] ?? [];
                $scored = cp_score_fantasy_team($pointsMap, $pIds, (int)$ft['captain_player_id'], (int)$ft['vice_captain_player_id']);
                $leaderboard[] = [
                    'id' => $ftId,
                    'team_name' => (string)$ft['team_name'],
                    'owner_name' => (string)$ft['owner_name'],
                    'user_id' => (int)$ft['user_id'],
                    'player_count' => count($pIds),
                    'total_points' => $scored['total_points'],
                ];
            }
            usort($leaderboard, static fn($a, $b) => $b['total_points'] <=> $a['total_points']);
        } catch (Throwable $e) {
            $tableMissing = true;
        }
    }
}

// Season / Tournament-Wide Fantasy Leaderboard
$seasonBoard = [];
if (!$tableMissing) {
    try {
        $allFt = $pdo->query('SELECT ft.id, ft.user_id, ft.match_id, ft.captain_player_id, ft.vice_captain_player_id, u.name AS owner_name FROM fantasy_teams ft JOIN users u ON u.id = ft.user_id')->fetchAll() ?: [];
        if ($allFt) {
            $allPtsRows = $pdo->query('SELECT match_id, player_id, SUM(points) AS pts FROM player_match_stats GROUP BY match_id, player_id')->fetchAll() ?: [];
            $matchPts = [];
            foreach ($allPtsRows as $r) {
                $matchPts[(int)$r['match_id']][(int)$r['player_id']] = (float)$r['pts'];
            }
            $allFtp = $pdo->query('SELECT fantasy_team_id, player_id FROM fantasy_team_players')->fetchAll() ?: [];
            $ftSquads = [];
            foreach ($allFtp as $r) {
                $ftSquads[(int)$r['fantasy_team_id']][] = (int)$r['player_id'];
            }
            $userTotals = [];
            foreach ($allFt as $ft) {
                $uid = (int)$ft['user_id'];
                if ($selectedLeagueId > 0 && !in_array($uid, $leagueMemberIds, true)) {
                    continue;
                }
                $scored = cp_score_fantasy_team($matchPts[(int)$ft['match_id']] ?? [], $ftSquads[(int)$ft['id']] ?? [], (int)$ft['captain_player_id'], (int)$ft['vice_captain_player_id']);
                if (!isset($userTotals[$uid])) {
                    $userTotals[$uid] = ['user_id' => $uid, 'owner_name' => (string)$ft['owner_name'], 'matches' => 0, 'total_points' => 0.0];
                }
                $userTotals[$uid]['matches']++;
                $userTotals[$uid]['total_points'] = round($userTotals[$uid]['total_points'] + $scored['total_points'], 1);
            }
            $seasonBoard = array_values($userTotals);
            usort($seasonBoard, static fn($a, $b) => $b['total_points'] <=> $a['total_points']);
        }
    } catch (Throwable $e) {}
}

$playerNameMap = [];
foreach ($poolPlayers as $pp) {
    $playerNameMap[(int)$pp['id']] = (string)$pp['full_name'];
}

$cpPageTitle = 'Fantasy XI & Contest Leaderboard — ' . APP_NAME;
$cpPageDescription = 'Pick your Fantasy XI, crown your Captain (2×) and Vice-Captain (1.5×), join private friend leagues, and climb the live leaderboard.';
require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-gamepad me-1"></i> Fantasy Contest Arena</div>
    <h2 class="fw-bold mb-1">Fantasy XI &amp; Leagues</h2>
    <div class="cp-muted">Pick up to 11 players, crown Captain (2×) &amp; Vice-Captain (1.5×), and compete in private friend leagues.</div>
  </div>
  <form method="get" class="d-flex flex-wrap gap-2 align-items-center">
    <input type="hidden" name="tab" value="<?= h($viewTab) ?>">
    <?php if ($selectedLeagueId > 0): ?><input type="hidden" name="league_id" value="<?= $selectedLeagueId ?>"><?php endif; ?>
    <select name="match_id" class="form-select" onchange="this.form.submit()" style="min-width:220px;">
      <?php if (!$matches): ?><option value="0">No matches available</option><?php endif; ?>
      <?php foreach ($matches as $m): ?>
        <option value="<?= (int)$m['id'] ?>" <?= $matchId === (int)$m['id'] ? 'selected' : '' ?>>
          <?= h((string)$m['match_name']) ?> (<?= h((string)$m['match_date']) ?>)
        </option>
      <?php endforeach; ?>
    </select>
    <?php if ($matchId > 0): ?>
      <a href="match.php?id=<?= $matchId ?>" class="btn btn-outline-light btn-sm text-nowrap">Scorecard</a>
    <?php endif; ?>
  </form>
</div>

<!-- Mode Tabs -->
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-sm <?= $viewTab === 'match' ? 'btn-cp' : 'btn-outline-secondary text-light' ?>" href="fantasy.php?match_id=<?= $matchId ?>&tab=match<?= $selectedLeagueId > 0 ? '&league_id=' . $selectedLeagueId : '' ?>"><i class="fas fa-users-cog me-1"></i>Match XI</a>
    <a class="btn btn-sm <?= $viewTab === 'season' ? 'btn-cp' : 'btn-outline-secondary text-light' ?>" href="fantasy.php?match_id=<?= $matchId ?>&tab=season<?= $selectedLeagueId > 0 ? '&league_id=' . $selectedLeagueId : '' ?>"><i class="fas fa-globe me-1"></i>Season Standings</a>
    <a class="btn btn-sm <?= $viewTab === 'leagues' ? 'btn-cp' : 'btn-outline-secondary text-light' ?>" href="fantasy.php?match_id=<?= $matchId ?>&tab=leagues"><i class="fas fa-user-friends me-1"></i>Private Leagues</a>
  </div>
  <?php if ($myLeagues): ?>
    <form method="get" class="d-flex align-items-center gap-2">
      <input type="hidden" name="match_id" value="<?= $matchId ?>">
      <input type="hidden" name="tab" value="<?= h($viewTab) ?>">
      <select name="league_id" class="form-select form-select-sm" onchange="this.form.submit()" style="min-width:190px;">
        <option value="0">All Players (Global)</option>
        <?php foreach ($myLeagues as $lg): ?>
          <option value="<?= (int)$lg['id'] ?>" <?= $selectedLeagueId === (int)$lg['id'] ? 'selected' : '' ?>><?= h((string)$lg['name']) ?> (<?= h((string)$lg['invite_code']) ?>)</option>
        <?php endforeach; ?>
      </select>
    </form>
  <?php endif; ?>
</div>

<?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>
<?php if ($tableMissing): ?>
  <div class="alert alert-warning">
    <i class="fas fa-database me-1"></i>
    Fantasy tables are not migrated yet. Admin can run <a href="run_migration.php" class="alert-link">run_migration.php</a>.
  </div>
<?php endif; ?>

<?php if ($viewTab === 'season'): ?>
  <div class="cp-card p-4">
    <h5 class="fw-bold mb-3"><i class="fas fa-trophy text-warning me-2"></i>Season-Wide Fantasy Leaderboard <?= $selectedLeagueId > 0 ? '<span class="badge cp-badge ms-1">League Filter</span>' : '' ?></h5>
    <?php if (!$seasonBoard): ?>
      <div class="cp-empty-state">No fantasy entries recorded yet.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead><tr><th style="width:70px;">Rank</th><th>Manager</th><th class="text-center">Matches</th><th class="text-end">Total Points</th></tr></thead>
          <tbody>
            <?php foreach ($seasonBoard as $i => $row): ?>
              <tr>
                <td class="fw-bold <?= $i === 0 ? 'text-warning' : 'cp-muted' ?>">#<?= $i + 1 ?></td>
                <td class="fw-semibold"><?= h($row['owner_name']) ?></td>
                <td class="text-center cp-muted"><?= (int)$row['matches'] ?></td>
                <td class="text-end fw-bold text-warning fs-5"><?= number_format((float)$row['total_points'], 1) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>

<?php elseif ($viewTab === 'leagues'): ?>
  <div class="row g-4">
    <div class="col-lg-5">
      <div class="cp-card p-4 mb-3">
        <h5 class="fw-bold mb-3"><i class="fas fa-plus-circle text-success me-2"></i>Create Private League</h5>
        <?php if (!$u): ?>
          <div class="small cp-muted">Please <a href="login.php" class="text-success">log in</a> to create or join leagues.</div>
        <?php else: ?>
          <form method="post" class="d-flex gap-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_league">
            <input type="text" name="league_name" class="form-control" maxlength="80" placeholder="e.g. Office Premier League" required>
            <button type="submit" class="btn btn-cp text-nowrap">Create</button>
          </form>
        <?php endif; ?>
      </div>
      <div class="cp-card p-4">
        <h5 class="fw-bold mb-3"><i class="fas fa-sign-in-alt text-info me-2"></i>Join with Invite Code</h5>
        <?php if (!$u): ?>
          <div class="small cp-muted">Please <a href="login.php" class="text-info">log in</a> first.</div>
        <?php else: ?>
          <form method="post" class="d-flex gap-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="join_league">
            <input type="text" name="invite_code" class="form-control text-uppercase" maxlength="12" placeholder="6-CHAR CODE" required>
            <button type="submit" class="btn btn-outline-info text-nowrap">Join</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <div class="col-lg-7">
      <div class="cp-card p-4 h-100">
        <h5 class="fw-bold mb-3"><i class="fas fa-user-friends text-warning me-2"></i>My Private Leagues</h5>
        <?php if (!$myLeagues): ?>
          <div class="cp-empty-state">You haven't joined any private leagues yet.</div>
        <?php else: ?>
          <div class="vstack gap-2">
            <?php foreach ($myLeagues as $lg): ?>
              <div class="p-3 rounded-3 border border-secondary bg-dark bg-opacity-25 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                  <div class="fw-bold"><?= h((string)$lg['name']) ?></div>
                  <div class="small cp-muted">Invite Code: <code class="text-warning fw-bold"><?= h((string)$lg['invite_code']) ?></code> • <?= (int)$lg['member_count'] ?> member(s)</div>
                </div>
                <div class="d-flex gap-2">
                  <a class="btn btn-sm btn-outline-success" href="fantasy.php?match_id=<?= $matchId ?>&tab=match&league_id=<?= (int)$lg['id'] ?>">Match Board</a>
                  <a class="btn btn-sm btn-outline-warning" href="fantasy.php?match_id=<?= $matchId ?>&tab=season&league_id=<?= (int)$lg['id'] ?>">Season Board</a>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

<?php else: ?>
  <?php if ($isMatchLocked): ?>
    <div class="alert alert-info d-flex justify-content-between align-items-center flex-wrap gap-2">
      <span><i class="fas fa-lock me-2"></i><strong>Match Locked:</strong> This match is <code><?= h(strtoupper((string)($selectedMatch['status'] ?? 'locked'))) ?></code> — Fantasy XI edits are locked for fair play.</span>
      <?php if ($isAdmin): ?><span class="small">Admin can tick override below if needed.</span><?php endif; ?>
    </div>
  <?php else: ?>
    <div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2">
      <span><i class="fas fa-circle-check me-2"></i><strong>OPEN FOR PICKS:</strong> Match status is <code><?= h(strtoupper((string)($selectedMatch['status'] ?? 'scheduled'))) ?></code> — picks lock automatically when play goes LIVE.</span>
    </div>
  <?php endif; ?>

  <div class="row g-4">
    <!-- Builder -->
    <div class="col-lg-7">
      <div class="cp-card p-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 class="fw-bold mb-0"><i class="fas fa-users-cog text-success me-2"></i>Build Your Fantasy XI</h5>
          <span class="badge cp-badge rounded-pill" id="fxCountBadge">Selected: <?= count($myPlayerIds) ?> / 11</span>
        </div>

        <?php if (!$u): ?>
          <div class="cp-empty-state">
            <i class="fas fa-lock fa-2x text-warning mb-2"></i>
            <div class="fw-semibold mb-1">Log in to create your Fantasy XI</div>
            <div class="small cp-muted mb-3">Join the live leaderboard for <?= $selectedMatch ? h((string)$selectedMatch['match_name']) : 'any match' ?>.</div>
            <a href="login.php" class="btn btn-cp btn-sm px-4">Login / Join</a>
          </div>
        <?php elseif (!$poolPlayers): ?>
          <div class="cp-empty-state">No players found in the database yet.</div>
        <?php else: ?>
          <form method="post" id="fantasyForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_team">
            <input type="hidden" name="match_id" value="<?= $matchId ?>">

            <div class="row g-2 mb-3">
              <div class="col-md-6">
                <label class="form-label small cp-muted">Fantasy Team Name</label>
                <input type="text" name="team_name" class="form-control" maxlength="80" value="<?= h((string)($myTeam['team_name'] ?? (($u['name'] ?? 'My') . ' XI'))) ?>" required <?= ($isMatchLocked && !$isAdmin) ? 'disabled' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label small cp-muted">Captain (2×)</label>
                <select name="captain_id" id="fxCaptain" class="form-select" required <?= ($isMatchLocked && !$isAdmin) ? 'disabled' : '' ?>>
                  <option value="">-- C --</option>
                  <?php foreach ($poolPlayers as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= (int)($myTeam['captain_player_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= h((string)$p['full_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-3">
                <label class="form-label small cp-muted">Vice-Capt (1.5×)</label>
                <select name="vice_captain_id" id="fxViceCaptain" class="form-select" required <?= ($isMatchLocked && !$isAdmin) ? 'disabled' : '' ?>>
                  <option value="">-- VC --</option>
                  <?php foreach ($poolPlayers as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= (int)($myTeam['vice_captain_player_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= h((string)$p['full_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="mb-2">
              <input type="search" id="fxSearch" class="form-control form-control-sm" placeholder="Filter players by name...">
            </div>

            <div class="table-responsive" style="max-height:420px;overflow-y:auto;">
              <table class="table table-hover align-middle mb-0">
                <thead style="position:sticky;top:0;z-index:2;background:#0e191f;">
                  <tr>
                    <th style="width:44px;">Pick</th>
                    <th>Player</th>
                    <th class="text-end">Runs</th>
                    <th class="text-end">Wkts</th>
                    <th class="text-end">Match Pts</th>
                  </tr>
                </thead>
                <tbody id="fxPlayerRows">
                  <?php foreach ($poolPlayers as $p): ?>
                    <?php $checked = in_array((int)$p['id'], $myPlayerIds, true); ?>
                    <tr class="fx-row" data-name="<?= h(strtolower((string)$p['full_name'])) ?>">
                      <td>
                        <input type="checkbox" class="form-check-input fx-check" name="player_ids[]" value="<?= (int)$p['id'] ?>" <?= $checked ? 'checked' : '' ?> <?= ($isMatchLocked && !$isAdmin) ? 'disabled' : '' ?>>
                      </td>
                      <td>
                        <div class="d-flex align-items-center gap-2">
                          <?php if (!empty($p['photo_path'])): ?>
                            <img src="<?= h(url_for((string)$p['photo_path'])) ?>" alt="" class="player-photo" style="width:34px;height:34px;border-radius:10px;">
                          <?php endif; ?>
                          <span class="fw-semibold"><?= h((string)$p['full_name']) ?></span>
                        </div>
                      </td>
                      <td class="text-end cp-muted"><?= (int)$p['match_runs'] ?></td>
                      <td class="text-end cp-muted"><?= (int)$p['match_wkts'] ?></td>
                      <td class="text-end fw-bold text-warning"><?= (int)$p['match_pts'] ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3 border-top border-secondary">
              <div class="small cp-muted">
                <?php if ($isMatchLocked && $isAdmin): ?>
                  <label class="form-check-label text-warning">
                    <input type="checkbox" name="admin_override" value="1" class="form-check-input me-1"> Admin unlock override
                  </label>
                <?php else: ?>
                  Captain gets 2× points, Vice-Captain gets 1.5× points.
                <?php endif; ?>
              </div>
              <button type="submit" class="btn btn-cp px-4" <?= ($isMatchLocked && !$isAdmin) ? 'disabled' : '' ?>>
                <i class="fas <?= $isMatchLocked ? 'fa-lock' : 'fa-save' ?> me-1"></i><?= $isMatchLocked ? 'Locked' : 'Save Fantasy XI' ?>
              </button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <!-- Contest Leaderboard -->
    <div class="col-lg-5">
      <div class="cp-card p-4 h-100">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 class="fw-bold mb-0"><i class="fas fa-trophy text-warning me-2"></i>Contest Leaderboard</h5>
          <span class="badge bg-dark border border-secondary"><?= count($leaderboard) ?> Entries</span>
        </div>

        <?php if (!$leaderboard): ?>
          <div class="cp-empty-state">
            <i class="fas fa-ranking-star fa-2x text-info mb-2"></i>
            <div class="small cp-muted">No Fantasy XIs submitted for this filter yet. Be the first!</div>
          </div>
        <?php else: ?>
          <div class="vstack gap-2">
            <?php foreach ($leaderboard as $i => $row): ?>
              <?php $isMe = $u && (int)$u['id'] === $row['user_id']; ?>
              <div class="p-3 rounded-3 d-flex justify-content-between align-items-center <?= $isMe ? 'border border-success bg-success bg-opacity-10' : 'border border-secondary bg-dark bg-opacity-25' ?>">
                <div class="d-flex align-items-center gap-3">
                  <span class="fw-bold fs-5 <?= $i === 0 ? 'text-warning' : 'cp-muted' ?>">#<?= $i + 1 ?></span>
                  <div>
                    <div class="fw-bold"><?= h($row['team_name']) ?> <?= $isMe ? '<span class="badge cp-badge ms-1">You</span>' : '' ?></div>
                    <div class="small cp-muted"><?= h($row['owner_name']) ?> • <?= $row['player_count'] ?> players</div>
                  </div>
                </div>
                <div class="text-end">
                  <div class="fw-bold fs-4 text-warning"><?= number_format((float)$row['total_points'], 1) ?></div>
                  <div class="small cp-muted">pts</div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if ($myTeam && $myPlayerIds): ?>
          <?php $myScored = cp_score_fantasy_team($pointsMap, $myPlayerIds, (int)$myTeam['captain_player_id'], (int)$myTeam['vice_captain_player_id']); ?>
          <hr class="border-secondary my-4">
          <h6 class="fw-bold mb-2">Your Team Breakdown</h6>
          <div class="vstack gap-1 small">
            <?php foreach ($myScored['breakdown'] as $pid => $info): ?>
              <div class="d-flex justify-content-between py-1 border-bottom border-secondary border-opacity-25">
                <span>
                  <?= h($playerNameMap[$pid] ?? ('Player #' . $pid)) ?>
                  <?php if ($info['role'] === 'C'): ?><span class="badge bg-warning text-dark ms-1">C 2×</span><?php endif; ?>
                  <?php if ($info['role'] === 'VC'): ?><span class="badge bg-info text-dark ms-1">VC 1.5×</span><?php endif; ?>
                </span>
                <span class="fw-semibold text-success"><?= number_format((float)$info['points'], 1) ?> pts</span>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <script>
  (function () {
    const isLocked = <?= ($isMatchLocked && !$isAdmin) ? 'true' : 'false' ?>;
    const checks = Array.from(document.querySelectorAll('.fx-check'));
    const badge = document.getElementById('fxCountBadge');
    const capSel = document.getElementById('fxCaptain');
    const vcSel = document.getElementById('fxViceCaptain');
    const search = document.getElementById('fxSearch');

    function syncCount() {
      const picked = checks.filter(c => c.checked).length;
      if (badge) {
        badge.textContent = `Selected: ${picked} / 11`;
        badge.className = picked > 11 ? 'badge bg-danger rounded-pill' : 'badge cp-badge rounded-pill';
      }
      if (!isLocked) {
        if (picked >= 11) {
          checks.forEach(c => { if (!c.checked) c.disabled = true; });
        } else {
          checks.forEach(c => { c.disabled = false; });
        }
      }
    }

    checks.forEach(c => c.addEventListener('change', () => {
      syncCount();
      if (c.checked && capSel && !capSel.value) capSel.value = c.value;
      else if (c.checked && vcSel && !vcSel.value && capSel.value !== c.value) vcSel.value = c.value;
    }));

    if (search) {
      search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase();
        document.querySelectorAll('.fx-row').forEach(r => {
          r.style.display = !q || (r.dataset.name || '').includes(q) ? '' : 'none';
        });
      });
    }
    syncCount();
  })();
  </script>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
