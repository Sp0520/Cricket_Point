<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/lib/cricket_math.php';

$pdo = db();
// Auto-ensure Fantasy tables exist so the page works seamlessly even before run_migration.php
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
} catch (Throwable $e) {
    // Fallback warning banner below will notify Admin if DDL is restricted.
}
$u = current_user();
$matches = $pdo->query('
    SELECT m.id, m.match_name, m.match_date, m.status, t.tournament_name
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

$msg = '';
$err = '';

// Handle fantasy team submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$u) {
        $err = 'Please log in to save your Fantasy XI.';
    } elseif (!verify_csrf_token()) {
        $err = 'Invalid CSRF token. Please refresh and try again.';
    } else {
        $postMatchId = (int)($_POST['match_id'] ?? 0);
        $teamName = trim((string)($_POST['team_name'] ?? 'My Fantasy XI'));
        if ($teamName === '') {
            $teamName = 'My Fantasy XI';
        }
        $teamName = mb_substr($teamName, 0, 80);

        $rawIds = isset($_POST['player_ids']) && is_array($_POST['player_ids']) ? $_POST['player_ids'] : [];
        $playerIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn($v) => $v > 0)));
        $captainId = (int)($_POST['captain_id'] ?? 0);
        $viceCaptainId = (int)($_POST['vice_captain_id'] ?? 0);

        if ($postMatchId <= 0) {
            $err = 'Please select a valid match.';
        } elseif (count($playerIds) < 1 || count($playerIds) > 11) {
            $err = 'Pick between 1 and 11 players for your Fantasy XI.';
        } elseif (!in_array($captainId, $playerIds, true)) {
            $err = 'Captain must be one of your selected players.';
        } elseif (count($playerIds) > 1 && (!in_array($viceCaptainId, $playerIds, true) || $viceCaptainId === $captainId)) {
            $err = 'Vice-Captain must be a different selected player.';
        } else {
            if ($viceCaptainId === 0 || $viceCaptainId === $captainId) {
                $viceCaptainId = $captainId;
            }
            try {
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
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $err = 'Fantasy tables not found yet. Ask Admin to run run_migration.php.';
            }
        }
    }
}

// Fetch player pool & points for selected match
$poolPlayers = [];
$pointsMap = [];
$myTeam = null;
$myPlayerIds = [];
$leaderboard = [];
$tableMissing = false;

if ($matchId > 0) {
    $poolPlayers = $pdo->prepare('
        SELECT p.id, p.full_name, p.photo_path,
               COALESCE(SUM(s.points), 0) AS match_pts,
               COALESCE(SUM(s.runs), 0) AS match_runs,
               COALESCE(SUM(s.wickets), 0) AS match_wkts
        FROM players p
        LEFT JOIN player_match_stats s ON s.player_id = p.id AND s.match_id = :mid
        GROUP BY p.id, p.full_name, p.photo_path
        ORDER BY match_pts DESC, p.full_name ASC
    ');
    $poolPlayers->execute([':mid' => $matchId]);
    $poolPlayers = $poolPlayers->fetchAll() ?: [];

    foreach ($poolPlayers as $pp) {
        $pointsMap[(int)$pp['id']] = (float)$pp['match_pts'];
    }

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

        $stAll = $pdo->prepare('
            SELECT ft.*, u.name AS owner_name
            FROM fantasy_teams ft
            JOIN users u ON u.id = ft.user_id
            WHERE ft.match_id = :mid
        ');
        $stAll->execute([':mid' => $matchId]);
        $allTeams = $stAll->fetchAll() ?: [];

        $stPlayers = $pdo->prepare('
            SELECT ftp.fantasy_team_id, ftp.player_id
            FROM fantasy_team_players ftp
            JOIN fantasy_teams ft ON ft.id = ftp.fantasy_team_id
            WHERE ft.match_id = :mid
        ');
        $stPlayers->execute([':mid' => $matchId]);
        $byTeam = [];
        foreach ($stPlayers->fetchAll() ?: [] as $row) {
            $byTeam[(int)$row['fantasy_team_id']][] = (int)$row['player_id'];
        }

        foreach ($allTeams as $ft) {
            $ftId = (int)$ft['id'];
            $pIds = $byTeam[$ftId] ?? [];
            $scored = cp_score_fantasy_team(
                $pointsMap,
                $pIds,
                (int)$ft['captain_player_id'],
                (int)$ft['vice_captain_player_id']
            );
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

$playerNameMap = [];
foreach ($poolPlayers as $pp) {
    $playerNameMap[(int)$pp['id']] = (string)$pp['full_name'];
}

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-gamepad me-1"></i> Fantasy Contest Arena</div>
    <h2 class="fw-bold mb-1">Fantasy XI &amp; Contest Leaderboard</h2>
    <div class="cp-muted">Pick up to 11 players, crown your Captain (2×) &amp; Vice-Captain (1.5×), and compete live.</div>
  </div>
  <form method="get" class="d-flex gap-2 align-items-center">
    <select name="match_id" class="form-select" onchange="this.form.submit()" style="min-width:240px;">
      <?php if (!$matches): ?>
        <option value="0">No matches available</option>
      <?php endif; ?>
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

<?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>
<?php if ($tableMissing): ?>
  <div class="alert alert-warning">
    <i class="fas fa-database me-1"></i>
    Fantasy tables are not migrated yet. Admin can run <a href="run_migration.php" class="alert-link">run_migration.php</a> to enable Fantasy contests.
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
          <input type="hidden" name="match_id" value="<?= $matchId ?>">

          <div class="row g-2 mb-3">
            <div class="col-md-6">
              <label class="form-label small cp-muted">Fantasy Team Name</label>
              <input type="text" name="team_name" class="form-control" maxlength="80" value="<?= h((string)($myTeam['team_name'] ?? (($u['name'] ?? 'My') . ' XI'))) ?>" required>
            </div>
            <div class="col-md-3">
              <label class="form-label small cp-muted">Captain (2×)</label>
              <select name="captain_id" id="fxCaptain" class="form-select" required>
                <option value="">-- C --</option>
                <?php foreach ($poolPlayers as $p): ?>
                  <option value="<?= (int)$p['id'] ?>" <?= (int)($myTeam['captain_player_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= h((string)$p['full_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label small cp-muted">Vice-Capt (1.5×)</label>
              <select name="vice_captain_id" id="fxViceCaptain" class="form-select" required>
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
                      <input type="checkbox" class="form-check-input fx-check" name="player_ids[]" value="<?= (int)$p['id'] ?>" <?= $checked ? 'checked' : '' ?>>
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

          <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top border-secondary">
            <div class="small cp-muted">Captain gets 2× points, Vice-Captain gets 1.5× points.</div>
            <button type="submit" class="btn btn-cp px-4"><i class="fas fa-save me-1"></i>Save Fantasy XI</button>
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
          <div class="small cp-muted">No Fantasy XIs submitted for this match yet. Be the first!</div>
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
    if (picked >= 11) {
      checks.forEach(c => { if (!c.checked) c.disabled = true; });
    } else {
      checks.forEach(c => { c.disabled = false; });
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

<?php require_once __DIR__ . '/footer.php'; ?>
