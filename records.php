<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';

$pdo = db();
$tournaments = $pdo->query('SELECT id, tournament_name FROM tournaments ORDER BY start_date DESC, id DESC')->fetchAll() ?: [];
$tid = isset($_GET['tournament_id']) && $_GET['tournament_id'] !== '' ? (int)$_GET['tournament_id'] : 0;
$whereM = $tid > 0 ? 'WHERE m.tournament_id = :tid' : '';
$params = $tid > 0 ? [':tid' => $tid] : [];

$fetchTop = static function (string $sql) use ($pdo, $params): array {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll() ?: [];
};

$topScores = $fetchTop("
    SELECT s.runs, s.balls_faced, s.fours, s.sixes, s.strike_rate, p.id AS player_id, p.full_name, m.id AS match_id, m.match_name, m.match_date
    FROM player_match_stats s
    JOIN players p ON p.id = s.player_id
    JOIN matches m ON m.id = s.match_id
    $whereM
    ORDER BY s.runs DESC, s.strike_rate DESC
    LIMIT 10
");

$topBowling = $fetchTop("
    SELECT s.wickets, s.runs_conceded, s.balls_bowled, s.economy, p.id AS player_id, p.full_name, m.id AS match_id, m.match_name
    FROM player_match_stats s
    JOIN players p ON p.id = s.player_id
    JOIN matches m ON m.id = s.match_id
    " . ($tid > 0 ? 'WHERE m.tournament_id = :tid AND s.wickets > 0' : 'WHERE s.wickets > 0') . "
    ORDER BY s.wickets DESC, s.runs_conceded ASC, s.economy ASC
    LIMIT 10
");

$topSixes = $fetchTop("
    SELECT s.sixes, s.fours, s.runs, p.id AS player_id, p.full_name, m.id AS match_id, m.match_name
    FROM player_match_stats s
    JOIN players p ON p.id = s.player_id
    JOIN matches m ON m.id = s.match_id
    " . ($tid > 0 ? 'WHERE m.tournament_id = :tid AND s.sixes > 0' : 'WHERE s.sixes > 0') . "
    ORDER BY s.sixes DESC, s.runs DESC
    LIMIT 10
");

$topMvpMatch = $fetchTop("
    SELECT s.points, s.runs, s.wickets, p.id AS player_id, p.full_name, m.id AS match_id, m.match_name
    FROM player_match_stats s
    JOIN players p ON p.id = s.player_id
    JOIN matches m ON m.id = s.match_id
    $whereM
    ORDER BY s.points DESC
    LIMIT 10
");

$topTeamTotals = $fetchTop("
    SELECT m.id AS match_id, m.match_name, b.innings, SUM(b.total_runs) AS team_runs,
           SUM(CASE WHEN b.is_wicket = 1 THEN 1 ELSE 0 END) AS team_wkts
    FROM ball_by_ball b
    JOIN matches m ON m.id = b.match_id
    $whereM
    GROUP BY m.id, m.match_name, b.innings
    ORDER BY team_runs DESC
    LIMIT 10
");

$topFielding = $fetchTop("
    SELECT (s.catches + s.runouts + s.stumpings) AS dism, s.catches, s.runouts, s.stumpings,
           p.id AS player_id, p.full_name, m.id AS match_id, m.match_name
    FROM player_match_stats s
    JOIN players p ON p.id = s.player_id
    JOIN matches m ON m.id = s.match_id
    " . ($tid > 0 ? 'WHERE m.tournament_id = :tid AND (s.catches + s.runouts + s.stumpings) > 0' : 'WHERE (s.catches + s.runouts + s.stumpings) > 0') . "
    ORDER BY dism DESC, s.catches DESC
    LIMIT 10
");

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-award me-1"></i> All-Time Milestones</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-trophy text-warning me-2"></i>Records &amp; Hall of Fame</h2>
    <div class="cp-muted">Highest scores, best bowling figures, most sixes, MVP performances, and team totals.</div>
  </div>
  <form method="get" class="d-flex gap-2">
    <select name="tournament_id" class="form-select" onchange="this.form.submit()" style="min-width:220px;">
      <option value="">All-Time Records</option>
      <?php foreach ($tournaments as $t): ?>
        <option value="<?= (int)$t['id'] ?>" <?= $tid === (int)$t['id'] ? 'selected' : '' ?>><?= h((string)$t['tournament_name']) ?></option>
      <?php endforeach; ?>
    </select>
    <a class="btn btn-outline-light" href="export.php?type=leaderboard<?= $tid > 0 ? '&tournament_id=' . $tid : '' ?>"><i class="fas fa-file-csv me-1"></i>CSV</a>
  </form>
</div>

<div class="row g-4">
  <div class="col-lg-6">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3 text-warning"><i class="fas fa-fire me-2"></i>Highest Individual Scores</h5>
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>#</th><th>Batter</th><th>Match</th><th class="text-end">Runs</th><th class="text-end">SR</th></tr></thead>
          <tbody>
            <?php if (!$topScores): ?><tr><td colspan="5" class="cp-muted py-3 text-center">No records yet.</td></tr><?php endif; ?>
            <?php foreach ($topScores as $i => $r): ?>
              <tr>
                <td><?= $i + 1 ?></td>
                <td><a class="text-light text-decoration-none fw-semibold" href="player.php?id=<?= (int)$r['player_id'] ?>"><?= h((string)$r['full_name']) ?></a></td>
                <td class="small cp-muted"><?= h((string)$r['match_name']) ?></td>
                <td class="text-end fw-bold text-warning"><?= (int)$r['runs'] ?> <span class="small cp-muted">(<?= (int)$r['balls_faced'] ?>)</span></td>
                <td class="text-end small cp-muted"><?= number_format((float)$r['strike_rate'], 1) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3 text-info"><i class="fas fa-bolt me-2"></i>Best Bowling Figures</h5>
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>#</th><th>Bowler</th><th>Match</th><th class="text-end">Figs</th><th class="text-end">Econ</th></tr></thead>
          <tbody>
            <?php if (!$topBowling): ?><tr><td colspan="5" class="cp-muted py-3 text-center">No records yet.</td></tr><?php endif; ?>
            <?php foreach ($topBowling as $i => $r): ?>
              <tr>
                <td><?= $i + 1 ?></td>
                <td><a class="text-light text-decoration-none fw-semibold" href="player.php?id=<?= (int)$r['player_id'] ?>"><?= h((string)$r['full_name']) ?></a></td>
                <td class="small cp-muted"><?= h((string)$r['match_name']) ?></td>
                <td class="text-end fw-bold text-info"><?= (int)$r['wickets'] ?>/<?= (int)$r['runs_conceded'] ?></td>
                <td class="text-end small cp-muted"><?= number_format((float)$r['economy'], 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3 text-success"><i class="fas fa-star me-2"></i>Most Sixes (Innings)</h5>
      <table class="table table-sm align-middle mb-0">
        <tbody>
          <?php if (!$topSixes): ?><tr><td class="cp-muted py-3 text-center">No sixes recorded yet.</td></tr><?php endif; ?>
          <?php foreach ($topSixes as $i => $r): ?>
            <tr>
              <td class="fw-semibold"><?= $i + 1 ?>. <a class="text-light text-decoration-none" href="player.php?id=<?= (int)$r['player_id'] ?>"><?= h((string)$r['full_name']) ?></a></td>
              <td class="text-end fw-bold text-success"><?= (int)$r['sixes'] ?>×6</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3 text-warning"><i class="fas fa-crown me-2"></i>Best MVP Match</h5>
      <table class="table table-sm align-middle mb-0">
        <tbody>
          <?php if (!$topMvpMatch): ?><tr><td class="cp-muted py-3 text-center">No stats yet.</td></tr><?php endif; ?>
          <?php foreach ($topMvpMatch as $i => $r): ?>
            <tr>
              <td class="fw-semibold"><?= $i + 1 ?>. <a class="text-light text-decoration-none" href="player.php?id=<?= (int)$r['player_id'] ?>"><?= h((string)$r['full_name']) ?></a></td>
              <td class="text-end fw-bold text-warning"><?= (int)$r['points'] ?> pts</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3 text-light"><i class="fas fa-chart-bar me-2"></i>Highest Team Totals</h5>
      <table class="table table-sm align-middle mb-0">
        <tbody>
          <?php if (!$topTeamTotals): ?><tr><td class="cp-muted py-3 text-center">No ball-by-ball innings yet.</td></tr><?php endif; ?>
          <?php foreach ($topTeamTotals as $i => $r): ?>
            <tr>
              <td class="small"><?= $i + 1 ?>. <?= h((string)$r['match_name']) ?> <span class="cp-muted">(Inn <?= (int)$r['innings'] ?>)</span></td>
              <td class="text-end fw-bold"><?= (int)$r['team_runs'] ?>/<?= (int)$r['team_wkts'] ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="col-12">
    <div class="cp-card p-4">
      <h5 class="fw-bold mb-3 text-success"><i class="fas fa-hand-paper me-2"></i>Best Fielding Matches (Golden Gloves)</h5>
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
          <thead><tr><th>#</th><th>Player</th><th>Match</th><th class="text-end">C / RO / St</th><th class="text-end">Total</th></tr></thead>
          <tbody>
            <?php if (!$topFielding): ?><tr><td colspan="5" class="cp-muted py-3 text-center">No fielding dismissals recorded yet.</td></tr><?php endif; ?>
            <?php foreach ($topFielding as $i => $r): ?>
              <tr>
                <td><?= $i + 1 ?></td>
                <td><a class="text-light text-decoration-none fw-semibold" href="player.php?id=<?= (int)$r['player_id'] ?>"><?= h((string)$r['full_name']) ?></a></td>
                <td class="small cp-muted"><?= h((string)$r['match_name']) ?></td>
                <td class="text-end small cp-muted"><?= (int)$r['catches'] ?> / <?= (int)$r['runouts'] ?> / <?= (int)$r['stumpings'] ?></td>
                <td class="text-end fw-bold text-success"><?= (int)$r['dism'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
