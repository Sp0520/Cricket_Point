<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/header.php';

$pdo = db();
sync_pending_gully_stats($pdo);

$q = trim((string)($_GET['q'] ?? ''));
$tab = (string)($_GET['tab'] ?? 'points');
if (!in_array($tab, ['points', 'runs', 'wickets', 'sixes', 'sr', 'fielding'], true)) {
    $tab = 'points';
}
$tournamentId = isset($_GET['tournament_id']) && $_GET['tournament_id'] !== '' ? (int)$_GET['tournament_id'] : 0;

$tournaments = $pdo->query('SELECT id, tournament_name FROM tournaments ORDER BY start_date DESC, id DESC')->fetchAll() ?: [];

$whereParts = [];
$params = [];
if ($q !== '') {
    $whereParts[] = 'p.full_name LIKE :q';
    $params[':q'] = '%' . $q . '%';
}
$joinMatch = '';
if ($tournamentId > 0) {
    $joinMatch = 'LEFT JOIN matches m ON m.id = s.match_id AND m.tournament_id = :tid';
    $params[':tid'] = $tournamentId;
    $statsFilter = 'm.id IS NOT NULL';
} else {
    $joinMatch = '';
    $statsFilter = '1=1';
}

$orderMap = [
    'points' => 'total_points DESC, total_runs DESC, p.full_name ASC',
    'runs' => 'total_runs DESC, strike_rate DESC, p.full_name ASC',
    'wickets' => 'total_wickets DESC, economy ASC, p.full_name ASC',
    'sixes' => 'total_sixes DESC, total_fours DESC, p.full_name ASC',
    'sr' => 'strike_rate DESC, total_runs DESC, p.full_name ASC',
    'fielding' => 'total_dismissals DESC, total_catches DESC, p.full_name ASC',
];
$orderBy = $orderMap[$tab];
$havingSql = $tab === 'sr' ? 'HAVING SUM(CASE WHEN ' . $statsFilter . ' THEN s.balls_faced ELSE 0 END) >= 10' : '';
$whereSql = $whereParts ? ('WHERE ' . implode(' AND ', $whereParts)) : '';

$sql = "
  SELECT
    p.id,
    p.full_name,
    p.photo_path,
    COUNT(DISTINCT CASE WHEN $statsFilter THEN s.match_id END) AS matches_played,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.points ELSE 0 END), 0) AS total_points,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.runs ELSE 0 END), 0) AS total_runs,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.balls_faced ELSE 0 END), 0) AS total_balls_faced,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.fours ELSE 0 END), 0) AS total_fours,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.sixes ELSE 0 END), 0) AS total_sixes,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.wickets ELSE 0 END), 0) AS total_wickets,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.catches ELSE 0 END), 0) AS total_catches,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.runouts ELSE 0 END), 0) AS total_runouts,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.stumpings ELSE 0 END), 0) AS total_stumpings,
    COALESCE(SUM(CASE WHEN $statsFilter THEN (s.catches + s.runouts + s.stumpings) ELSE 0 END), 0) AS total_dismissals,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.balls_bowled ELSE 0 END), 0) AS total_balls_bowled,
    COALESCE(SUM(CASE WHEN $statsFilter THEN s.runs_conceded ELSE 0 END), 0) AS total_runs_conceded,
    CASE WHEN SUM(CASE WHEN $statsFilter THEN s.balls_faced ELSE 0 END) > 0
         THEN ROUND(SUM(CASE WHEN $statsFilter THEN s.runs ELSE 0 END) / SUM(CASE WHEN $statsFilter THEN s.balls_faced ELSE 0 END) * 100, 2)
         ELSE 0 END AS strike_rate,
    CASE WHEN SUM(CASE WHEN $statsFilter THEN s.balls_bowled ELSE 0 END) > 0
         THEN ROUND(SUM(CASE WHEN $statsFilter THEN s.runs_conceded ELSE 0 END) / (SUM(CASE WHEN $statsFilter THEN s.balls_bowled ELSE 0 END) / 6), 2)
         ELSE 99.99 END AS economy
  FROM players p
  LEFT JOIN player_match_stats s ON s.player_id = p.id
  $joinMatch
  $whereSql
  GROUP BY p.id, p.full_name, p.photo_path
  $havingSql
  ORDER BY $orderBy
";
$st = $pdo->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll() ?: [];

$tabs = [
    'points' => ['label' => 'MVP Points', 'icon' => 'fa-crown', 'color' => 'warning'],
    'runs' => ['label' => 'Orange Cap (Runs)', 'icon' => 'fa-fire', 'color' => 'danger'],
    'wickets' => ['label' => 'Purple Cap (Wickets)', 'icon' => 'fa-bolt', 'color' => 'info'],
    'sixes' => ['label' => 'Most Sixes', 'icon' => 'fa-star', 'color' => 'success'],
    'sr' => ['label' => 'Best Strike Rate', 'icon' => 'fa-tachometer-alt', 'color' => 'light'],
    'fielding' => ['label' => 'Golden Gloves (Fielding)', 'icon' => 'fa-hand-paper', 'color' => 'success'],
];

$topLeader = $rows[0] ?? null;
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
  <div>
    <div class="cp-section-label"><i class="fas fa-crown me-1"></i> Rankings &amp; Caps</div>
    <h2 class="fw-bold mb-1">Leaderboard &amp; Tournament Caps</h2>
    <div class="cp-muted">Filter by tournament, MVP fantasy points, Orange Cap, Purple Cap, Sixes & Strike Rate.</div>
  </div>
  <form class="d-flex flex-wrap gap-2" method="get" action="leaderboard.php">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <select class="form-select" name="tournament_id" onchange="this.form.submit()" style="min-width:190px;">
      <option value="">All Tournaments</option>
      <?php foreach ($tournaments as $t): ?>
        <option value="<?= (int)$t['id'] ?>" <?= $tournamentId === (int)$t['id'] ? 'selected' : '' ?>>
          <?= h((string)$t['tournament_name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
    <input class="form-control" name="q" placeholder="Search player..." value="<?= h($q) ?>" style="min-width:200px;">
    <button class="btn btn-outline-light" type="submit">Search</button>
  </form>
</div>

<!-- Category Tabs -->
<div class="d-flex flex-wrap gap-2 mb-4">
  <?php foreach ($tabs as $key => $meta): ?>
    <a href="leaderboard.php?tab=<?= h($key) ?><?= $tournamentId > 0 ? '&tournament_id=' . (int)$tournamentId : '' ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>"
       class="btn btn-sm <?= $tab === $key ? 'btn-cp' : 'btn-outline-secondary text-light' ?>">
      <i class="fas <?= h($meta['icon']) ?> me-1"></i> <?= h($meta['label']) ?>
    </a>
  <?php endforeach; ?>
</div>

<?php if ($topLeader && $tab !== 'sr' && ((int)$topLeader['total_points'] > 0 || (int)$topLeader['total_runs'] > 0 || (int)$topLeader['total_wickets'] > 0)): ?>
  <div class="cp-card p-3 p-md-4 mb-4 border border-<?= h($tabs[$tab]['color']) ?> border-opacity-50">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
      <div class="d-flex align-items-center gap-3">
        <?php if (!empty($topLeader['photo_path'])): ?>
          <img class="player-photo" style="width:64px;height:64px;border-radius:16px;" src="<?= h(url_for((string)$topLeader['photo_path'])) ?>" alt="">
        <?php else: ?>
          <div class="player-photo d-flex align-items-center justify-content-center cp-muted" style="width:64px;height:64px;">#1</div>
        <?php endif; ?>
        <div>
          <span class="badge bg-<?= h($tabs[$tab]['color']) ?> text-dark mb-1"><?= h($tabs[$tab]['label']) ?> Leader</span>
          <h4 class="fw-bold mb-0"><?= h((string)$topLeader['full_name']) ?></h4>
        </div>
      </div>
      <div class="d-flex gap-3 text-center">
        <div class="cp-kpi px-3 py-2">
          <div class="small cp-muted">Points</div>
          <div class="cp-kpi-val text-warning"><?= (int)$topLeader['total_points'] ?></div>
        </div>
        <div class="cp-kpi px-3 py-2">
          <div class="small cp-muted">Runs</div>
          <div class="cp-kpi-val text-white"><?= (int)$topLeader['total_runs'] ?></div>
        </div>
        <div class="cp-kpi px-3 py-2">
          <div class="small cp-muted">Wickets</div>
          <div class="cp-kpi-val text-info"><?= (int)$topLeader['total_wickets'] ?></div>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>

<div class="cp-card p-3 p-md-4">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead>
        <tr>
          <th style="width:70px;">Rank</th>
          <th>Player</th>
          <th class="text-center">Mat</th>
          <th class="text-end">Runs</th>
          <th class="text-end">SR</th>
          <th class="text-end">4s/6s</th>
          <th class="text-end">Wkts</th>
          <th class="text-end">Fielding</th>
          <th class="text-end">Econ</th>
          <th class="text-end">Points</th>
          <th class="text-end">Profile</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="11" class="cp-muted py-4 text-center">No players found for this filter.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $idx => $r): ?>
          <tr>
            <td class="fw-semibold">#<?= $idx + 1 ?></td>
            <td>
              <div class="d-flex align-items-center gap-3">
                <?php if (!empty($r['photo_path'])): ?>
                  <img class="player-photo" src="<?= h(url_for((string)$r['photo_path'])) ?>" alt="photo">
                <?php else: ?>
                  <div class="player-photo d-flex align-items-center justify-content-center cp-muted">N/A</div>
                <?php endif; ?>
                <div>
                  <div class="fw-bold"><?= h((string)$r['full_name']) ?></div>
                  <div class="small cp-muted">ID: <?= (int)$r['id'] ?></div>
                </div>
              </div>
            </td>
            <td class="text-center cp-muted"><?= (int)$r['matches_played'] ?></td>
            <td class="text-end <?= $tab === 'runs' ? 'fw-bold text-warning' : '' ?>"><?= (int)$r['total_runs'] ?></td>
            <td class="text-end <?= $tab === 'sr' ? 'fw-bold text-success' : 'cp-muted' ?>"><?= number_format((float)$r['strike_rate'], 1) ?></td>
            <td class="text-end <?= $tab === 'sixes' ? 'fw-bold text-success' : 'cp-muted' ?>"><?= (int)$r['total_fours'] ?>/<?= (int)$r['total_sixes'] ?></td>
            <td class="text-end <?= $tab === 'wickets' ? 'fw-bold text-info' : '' ?>"><?= (int)$r['total_wickets'] ?></td>
            <td class="text-end <?= $tab === 'fielding' ? 'fw-bold text-success' : 'cp-muted' ?>" title="Catches / Run Outs / Stumpings"><?= (int)$r['total_catches'] ?>/<?= (int)$r['total_runouts'] ?>/<?= (int)$r['total_stumpings'] ?></td>
            <td class="text-end cp-muted"><?= (float)$r['economy'] >= 99 ? '—' : number_format((float)$r['economy'], 2) ?></td>
            <td class="text-end fw-bold <?= $tab === 'points' ? 'text-warning' : '' ?>"><?= (int)$r['total_points'] ?></td>
            <td class="text-end">
              <a class="btn btn-sm btn-outline-success" href="player.php?id=<?= (int)$r['id'] ?>">View</a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
