<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/database/cricket_db.php';
require_once __DIR__ . '/database/points_calculator.php';

require_admin_or_organizer();

$pdo = db();
$matchId = (int)($_GET['match_id'] ?? $_POST['match_id'] ?? 0);
$innings = (int)($_GET['innings'] ?? $_POST['innings'] ?? 1);
if ($matchId <= 0) {
    exit('Valid match_id required.');
}

$match = get_match_details($matchId);
if (!$match) {
    http_response_code(404);
    exit('Match not found.');
}
if (!can_access_match_row($match)) {
    http_response_code(403);
    exit('Access Denied: You do not own this match.');
}

$msg = '';
$err = '';

function rebuild_innings_stats_from_balls(PDO $pdo, int $matchId, int $innings): void
{
    $st = $pdo->prepare('SELECT * FROM ball_by_ball WHERE match_id = :mid AND innings = :inn ORDER BY id ASC');
    $st->execute([':mid' => $matchId, ':inn' => $innings]);
    $balls = $st->fetchAll() ?: [];

    $stats = [];
    $touch = static function (array &$s, int $pid): void {
        if ($pid <= 0) return;
        if (!isset($s[$pid])) {
            $s[$pid] = [
                'runs' => 0, 'fours' => 0, 'sixes' => 0, 'balls_faced' => 0, 'is_out' => 0,
                'wickets' => 0, 'balls_bowled' => 0, 'runs_conceded' => 0,
                'catches' => 0, 'runouts' => 0, 'stumpings' => 0, 'maiden_overs' => 0,
            ];
        }
    };

    foreach ($balls as $b) {
        $striker = (int)($b['striker_id'] ?? 0);
        $bowler = (int)($b['bowler_id'] ?? 0);
        $fielder = (int)($b['fielder_id'] ?? 0);
        $runsOffBat = (int)($b['runs_off_bat'] ?? 0);
        $extras = (int)($b['extras'] ?? 0);
        $extraType = (string)($b['extra_type'] ?? 'none');
        $isLegal = (int)($b['is_legal'] ?? 1) === 1;
        $isWkt = (int)($b['is_wicket'] ?? 0) === 1;
        $wktType = (string)($b['wicket_type'] ?? 'none');

        if ($striker > 0) {
            $touch($stats, $striker);
            if ($extraType !== 'wide') {
                $stats[$striker]['balls_faced']++;
            }
            $stats[$striker]['runs'] += $runsOffBat;
            if ($runsOffBat === 4) $stats[$striker]['fours']++;
            if ($runsOffBat === 6) $stats[$striker]['sixes']++;
            if ($isWkt) $stats[$striker]['is_out'] = 1;
        }
        if ($bowler > 0) {
            $touch($stats, $bowler);
            if ($isLegal) $stats[$bowler]['balls_bowled']++;
            if (!in_array($extraType, ['bye', 'leg_bye'], true)) {
                $stats[$bowler]['runs_conceded'] += ($runsOffBat + $extras);
            }
            if ($isWkt && !in_array($wktType, ['run_out', 'other'], true)) {
                $stats[$bowler]['wickets']++;
            }
        }
        if ($isWkt && $fielder > 0) {
            $touch($stats, $fielder);
            if ($wktType === 'caught') $stats[$fielder]['catches']++;
            elseif ($wktType === 'run_out') $stats[$fielder]['runouts']++;
            elseif ($wktType === 'stumped') $stats[$fielder]['stumpings']++;
        }
    }

    $pdo->prepare('DELETE FROM player_match_stats WHERE match_id = :mid AND innings_number = :inn')
        ->execute([':mid' => $matchId, ':inn' => $innings]);

    $ins = $pdo->prepare('
        INSERT INTO player_match_stats (
            match_id, player_id, innings_number,
            runs, fours, sixes, balls_faced, is_out,
            wickets, balls_bowled, runs_conceded,
            catches, runouts, stumpings, maiden_overs,
            strike_rate, economy, fantasy_points, points
        ) VALUES (
            :mid, :pid, :inn,
            :runs, :fours, :sixes, :bf, :out,
            :wkts, :bb, :rc,
            :c, :ro, :st, :md,
            :sr, :econ, 0, 0
        )
    ');

    foreach ($stats as $pid => $s) {
        $sr = $s['balls_faced'] > 0 ? round(($s['runs'] / $s['balls_faced']) * 100, 2) : 0.0;
        $econ = $s['balls_bowled'] > 0 ? round($s['runs_conceded'] / ($s['balls_bowled'] / 6), 2) : 0.0;
        $ins->execute([
            ':mid' => $matchId, ':pid' => $pid, ':inn' => $innings,
            ':runs' => $s['runs'], ':fours' => $s['fours'], ':sixes' => $s['sixes'],
            ':bf' => $s['balls_faced'], ':out' => $s['is_out'],
            ':wkts' => $s['wickets'], ':bb' => $s['balls_bowled'], ':rc' => $s['runs_conceded'],
            ':c' => $s['catches'], ':ro' => $s['runouts'], ':st' => $s['stumpings'], ':md' => $s['maiden_overs'],
            ':sr' => $sr, ':econ' => $econ,
        ]);
        FantasyPointsCalculator::recalculate_and_update_player_points($matchId, $pid, $innings);
    }

    // Recompute Man of the Match
    $momSt = $pdo->prepare('SELECT player_id, SUM(points) AS tot FROM player_match_stats WHERE match_id = :mid GROUP BY player_id ORDER BY tot DESC LIMIT 1');
    $momSt->execute([':mid' => $matchId]);
    $mom = $momSt->fetch();
    if ($mom) {
        $pdo->prepare('UPDATE matches SET man_of_match_player_id = :pid, man_of_match_points = :pts WHERE id = :mid')
            ->execute([':pid' => (int)$mom['player_id'], ':pts' => (int)$mom['tot'], ':mid' => $matchId]);
    }
}

$dlsResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        $err = 'Invalid CSRF token.';
    } else {
        $act = (string)($_POST['action'] ?? '');
        if ($act === 'update_ball') {
            $ballId = (int)($_POST['ball_id'] ?? 0);
            $runs = max(0, min(7, (int)($_POST['runs_off_bat'] ?? 0)));
            $extras = max(0, min(7, (int)($_POST['extras'] ?? 0)));
            $extraType = (string)($_POST['extra_type'] ?? 'none');
            if (!in_array($extraType, ['none', 'wide', 'no_ball', 'bye', 'leg_bye'], true)) $extraType = 'none';
            $isWkt = !empty($_POST['is_wicket']) ? 1 : 0;
            $wktType = $isWkt ? (string)($_POST['wicket_type'] ?? 'bowled') : 'none';
            $isLegal = in_array($extraType, ['wide', 'no_ball'], true) ? 0 : 1;
            $total = $runs + $extras;

            $upd = $pdo->prepare('
                UPDATE ball_by_ball
                SET runs_off_bat = :r, extras = :ex, extra_type = :et,
                    is_wicket = :iw, wicket_type = :wt, total_runs = :tot, is_legal = :leg
                WHERE id = :id AND match_id = :mid AND innings = :inn
            ');
            $upd->execute([
                ':r' => $runs, ':ex' => $extras, ':et' => $extraType,
                ':iw' => $isWkt, ':wt' => $wktType, ':tot' => $total, ':leg' => $isLegal,
                ':id' => $ballId, ':mid' => $matchId, ':inn' => $innings,
            ]);
            rebuild_innings_stats_from_balls($pdo, $matchId, $innings);
            $msg = "Updated delivery #{$ballId} and recalculated innings stats & points.";
        } elseif ($act === 'delete_ball') {
            $ballId = (int)($_POST['ball_id'] ?? 0);
            $pdo->prepare('DELETE FROM ball_by_ball WHERE id = :id AND match_id = :mid AND innings = :inn')
                ->execute([':id' => $ballId, ':mid' => $matchId, ':inn' => $innings]);
            rebuild_innings_stats_from_balls($pdo, $matchId, $innings);
            $msg = "Deleted delivery #{$ballId} and recalculated innings stats & points.";
        } elseif ($act === 'dls_calc') {
            $inn1Score = max(0, (int)($_POST['inn1_score'] ?? 0));
            $origOvers = max(1, (int)($_POST['orig_overs'] ?? 20));
            $revisedOvers = max(1, min($origOvers, (int)($_POST['revised_overs'] ?? 20)));
            $wktsLost = max(0, min(9, (int)($_POST['wkts_lost'] ?? 0)));
            // Standard resource-proportional simplified DLS estimate
            $wicketFactor = 1.0 - ($wktsLost * 0.045);
            $oversFactor = $revisedOvers / $origOvers;
            $par = (int)round($inn1Score * $oversFactor * $wicketFactor);
            $dlsTarget = max(1, $par + 1);
            $dlsResult = [
                'par' => $par,
                'target' => $dlsTarget,
                'revised_overs' => $revisedOvers,
                'orig_overs' => $origOvers,
            ];
            if (!empty($_POST['apply_overs'])) {
                $pdo->prepare('UPDATE matches SET overs_limit = :ov WHERE id = :mid')
                    ->execute([':ov' => $revisedOvers, ':mid' => $matchId]);
                $msg = "Applied revised overs ({$revisedOvers})! Revised Target (DLS estimate): {$dlsTarget}.";
            }
        } elseif ($act === 'create_super_over') {
            $ins = $pdo->prepare('
                INSERT INTO matches (
                    match_name, match_date, venue, overs_limit, wickets_limit, total_overs,
                    tournament_id, owner_user_id, team_a_id, team_b_id, batting_team_id, bowling_team_id, status
                ) VALUES (
                    :name, CURDATE(), :venue, 1, 2, 1,
                    :tid, :oid, :ta, :tb, :bat, :bowl, \'setup\'
                )
            ');
            $ins->execute([
                ':name' => $match['match_name'] . ' — SUPER OVER',
                ':venue' => $match['venue'],
                ':tid' => $match['tournament_id'],
                ':oid' => $match['owner_user_id'],
                ':ta' => $match['team_a_id'],
                ':tb' => $match['team_b_id'],
                ':bat' => $match['batting_team_id'],
                ':bowl' => $match['bowling_team_id'],
            ]);
            $newId = (int)$pdo->lastInsertId();
            header("Location: admin/scoring/setup.php?match_id={$newId}");
            exit;
        }
    }
}

$st = $pdo->prepare('
    SELECT b.*, s.full_name AS striker_name, bw.full_name AS bowler_name
    FROM ball_by_ball b
    LEFT JOIN players s ON s.id = b.striker_id
    LEFT JOIN players bw ON bw.id = b.bowler_id
    WHERE b.match_id = :mid AND b.innings = :inn
    ORDER BY b.id DESC
');
$st->execute([':mid' => $matchId, ':inn' => $innings]);
$balls = $st->fetchAll() ?: [];

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-sliders me-1"></i> Match Control</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-edit text-warning me-2"></i>Ball Editor, DLS &amp; Super Over</h2>
    <div class="cp-muted"><?= h((string)$match['match_name']) ?> · Innings <?= (int)$innings ?></div>
  </div>
  <div class="d-flex gap-2">
    <a class="btn btn-sm <?= $innings === 1 ? 'btn-cp' : 'btn-outline-secondary' ?>" href="?match_id=<?= $matchId ?>&innings=1">Inn 1</a>
    <a class="btn btn-sm <?= $innings === 2 ? 'btn-cp' : 'btn-outline-secondary' ?>" href="?match_id=<?= $matchId ?>&innings=2">Inn 2</a>
    <a class="btn btn-sm btn-outline-info" href="admin/scoring/live_scoring.php?match_id=<?= $matchId ?>&innings=<?= $innings ?>">Back to Scorer</a>
  </div>
</div>

<?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>

<div class="row g-3 mb-4">
  <div class="col-lg-8">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3"><i class="fas fa-cloud-rain text-info me-2"></i>Rain-Shortened / DLS Target Calculator</h5>
      <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="dls_calc">
        <div class="col-6 col-md-3">
          <label class="form-label small cp-muted">Inn 1 Score</label>
          <input type="number" name="inn1_score" class="form-control form-control-sm" value="150" min="0">
        </div>
        <div class="col-6 col-md-2">
          <label class="form-label small cp-muted">Orig Overs</label>
          <input type="number" name="orig_overs" class="form-control form-control-sm" value="<?= (int)($match['overs_limit'] ?? 20) ?>" min="1">
        </div>
        <div class="col-6 col-md-2">
          <label class="form-label small cp-muted">New Overs</label>
          <input type="number" name="revised_overs" class="form-control form-control-sm" value="<?= max(1, (int)($match['overs_limit'] ?? 20) - 4) ?>" min="1">
        </div>
        <div class="col-6 col-md-2">
          <label class="form-label small cp-muted">Wkts Lost</label>
          <input type="number" name="wkts_lost" class="form-control form-control-sm" value="0" min="0" max="9">
        </div>
        <div class="col-md-3 d-grid">
          <button type="submit" name="apply_overs" value="1" class="btn btn-sm btn-info">Calc & Apply Overs</button>
        </div>
      </form>
      <?php if ($dlsResult): ?>
        <div class="alert alert-info mt-3 mb-0 py-2">
          Par Score: <strong><?= (int)$dlsResult['par'] ?></strong> · Revised Target: <strong><?= (int)$dlsResult['target'] ?></strong> in <strong><?= (int)$dlsResult['revised_overs'] ?> overs</strong> (down from <?= (int)$dlsResult['orig_overs'] ?>).
        </div>
      <?php endif; ?>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="cp-card p-4 h-100 d-flex flex-column justify-content-between">
      <div>
        <h5 class="fw-bold mb-2"><i class="fas fa-bolt text-warning me-2"></i>Super Over</h5>
        <div class="small cp-muted mb-3">Match tied? Launch a 1-over, 2-wicket tiebreaker linked to this tournament.</div>
      </div>
      <form method="post" onsubmit="return confirm('Create a 1-over Super Over match?');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create_super_over">
        <button type="submit" class="btn btn-warning w-100 fw-bold">Launch Super Over</button>
      </form>
    </div>
  </div>
</div>

<div class="cp-card p-4">
  <h5 class="fw-bold mb-3">Ball-by-Ball Timeline (Latest First)</h5>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead>
        <tr>
          <th>Over.Ball</th>
          <th>Batter / Bowler</th>
          <th>Bat Runs</th>
          <th>Extras</th>
          <th>Type</th>
          <th>Wicket</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$balls): ?>
          <tr><td colspan="7" class="cp-muted py-4 text-center">No deliveries in `ball_by_ball` for this innings yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($balls as $b): ?>
          <tr>
            <form method="post">
              <?= csrf_field() ?>
              <input type="hidden" name="ball_id" value="<?= (int)$b['id'] ?>">
              <td class="font-monospace fw-bold"><?= (int)$b['over_number'] ?>.<?= (int)$b['ball_number'] ?></td>
              <td class="small">
                <div><?= h((string)($b['striker_name'] ?? '—')) ?></div>
                <div class="cp-muted"><?= h((string)($b['bowler_name'] ?? '—')) ?></div>
              </td>
              <td><input type="number" name="runs_off_bat" class="form-control form-control-sm" style="width:68px;" min="0" max="7" value="<?= (int)$b['runs_off_bat'] ?>"></td>
              <td><input type="number" name="extras" class="form-control form-control-sm" style="width:68px;" min="0" max="7" value="<?= (int)$b['extras'] ?>"></td>
              <td>
                <select name="extra_type" class="form-select form-select-sm" style="width:110px;">
                  <?php foreach (['none','wide','no_ball','bye','leg_bye'] as $et): ?>
                    <option value="<?= $et ?>" <?= $b['extra_type'] === $et ? 'selected' : '' ?>><?= $et ?></option>
                  <?php endforeach; ?>
                </select>
              </td>
              <td>
                <div class="d-flex align-items-center gap-1">
                  <input type="checkbox" class="form-check-input" name="is_wicket" value="1" <?= !empty($b['is_wicket']) ? 'checked' : '' ?>>
                  <select name="wicket_type" class="form-select form-select-sm" style="width:105px;">
                    <?php foreach (['none','bowled','caught','lbw','run_out','stumped','hit_wicket','other'] as $wt): ?>
                      <option value="<?= $wt ?>" <?= $b['wicket_type'] === $wt ? 'selected' : '' ?>><?= $wt ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </td>
              <td class="text-end text-nowrap">
                <button type="submit" name="action" value="update_ball" class="btn btn-sm btn-success">Save</button>
                <button type="submit" name="action" value="delete_ball" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this ball and recalculate stats?');">Del</button>
              </td>
            </form>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
