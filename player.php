<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/header.php';

$playerId = (int)($_GET['id'] ?? 0);
if ($playerId <= 0) {
    http_response_code(404);
    echo 'Player not found';
    exit;
}

$player = fetch_player_totals($playerId);
if (!$player) {
    http_response_code(404);
    echo 'Player not found';
    exit;
}

$rank = fetch_player_rank($playerId);
$matches = fetch_player_match_rows($playerId);

// Career aggregates & milestone badges
$totRuns = 0; $totFours = 0; $totSixes = 0; $totWkts = 0;
$totCatches = 0; $totRunouts = 0; $totStump = 0; $totMaidens = 0;
$fifties = 0; $hundreds = 0; $threeW = 0; $fiveW = 0;
$highScore = 0; $bestWkts = 0;

foreach ($matches as $m) {
    $r = (int)$m['runs'];
    $w = (int)$m['wickets'];
    $totRuns += $r;
    $totFours += (int)$m['fours'];
    $totSixes += (int)$m['sixes'];
    $totWkts += $w;
    $totCatches += (int)$m['catches'];
    $totRunouts += (int)$m['runouts'];
    $totStump += (int)$m['stumpings'];
    $totMaidens += (int)$m['maiden_overs'];
    if ($r > $highScore) $highScore = $r;
    if ($w > $bestWkts) $bestWkts = $w;
    if ($r >= 100) $hundreds++;
    elseif ($r >= 50) $fifties++;
    if ($w >= 5) $fiveW++;
    elseif ($w >= 3) $threeW++;
}

$badges = [];
if ($hundreds > 0) $badges[] = ['label' => "Century Maker ×{$hundreds}", 'color' => 'warning', 'icon' => 'fa-crown'];
if ($fifties > 0) $badges[] = ['label' => "Half-Century ×{$fifties}", 'color' => 'info', 'icon' => 'fa-star'];
if ($fiveW > 0) $badges[] = ['label' => "5-Wicket Haul ×{$fiveW}", 'color' => 'danger', 'icon' => 'fa-fire'];
if ($threeW > 0) $badges[] = ['label' => "3-Wicket Haul ×{$threeW}", 'color' => 'primary', 'icon' => 'fa-bolt'];
if ($totSixes >= 10) $badges[] = ['label' => 'Boundary King', 'color' => 'success', 'icon' => 'fa-meteor'];
if (($totCatches + $totRunouts + $totStump) >= 5) $badges[] = ['label' => 'Sharp Fielder', 'color' => 'secondary', 'icon' => 'fa-hands'];

$chartMatches = array_reverse(array_slice($matches, 0, 10));
$chartLabels = array_map(static fn($m) => (string)$m['match_date'], $chartMatches);
$chartPts = array_map(static fn($m) => (int)$m['points'], $chartMatches);
$chartRuns = array_map(static fn($m) => (int)$m['runs'], $chartMatches);
$chartWkts = array_map(static fn($m) => (int)$m['wickets'], $chartMatches);
?>

<div class="cp-card p-4 p-md-5 mb-3">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
    <div class="d-flex align-items-center gap-3">
      <?php if (!empty($player['photo_path'])): ?>
        <img class="player-photo" style="width:84px;height:84px;border-radius:18px;" src="<?= h(url_for((string)$player['photo_path'])) ?>" alt="photo">
      <?php else: ?>
        <div class="player-photo d-flex align-items-center justify-content-center cp-muted" style="width:84px;height:84px;border-radius:18px;">N/A</div>
      <?php endif; ?>
      <div>
        <div class="cp-section-label"><i class="fas fa-user-circle me-1"></i> Player Profile</div>
        <h2 class="fw-bold mb-1"><?= h((string)$player['full_name']) ?></h2>
        <div class="cp-muted mb-2">Player ID: <?= (int)$player['id'] ?> · <?= count($matches) ?> matches recorded</div>
        <div class="d-flex flex-wrap gap-2 mb-2">
          <a href="player_card.php?id=<?= (int)$player['id'] ?>" class="btn btn-sm btn-outline-success"><i class="fas fa-id-card me-1"></i>Share Card PNG</a>
          <a href="compare_players.php?p1=<?= (int)$player['id'] ?>" class="btn btn-sm btn-outline-info"><i class="fas fa-balance-scale me-1"></i>Compare</a>
          <a href="head_to_head.php?batter_id=<?= (int)$player['id'] ?>" class="btn btn-sm btn-outline-warning"><i class="fas fa-crosshairs me-1"></i>Matchups</a>
        </div>
        <?php if ($badges): ?>
          <div class="d-flex flex-wrap gap-1">
            <?php foreach ($badges as $b): ?>
              <span class="badge bg-<?= h($b['color']) ?> <?= in_array($b['color'], ['warning','info'], true) ? 'text-dark' : '' ?> rounded-pill px-2 py-1">
                <i class="fas <?= h($b['icon']) ?> me-1"></i><?= h($b['label']) ?>
              </span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
      <div class="cp-kpi text-center" style="min-width:105px;">
        <div class="cp-muted small">Points</div>
        <div class="cp-kpi-val text-warning"><?= (int)$player['total_points'] ?></div>
      </div>
      <div class="cp-kpi text-center" style="min-width:95px;">
        <div class="cp-muted small">Rank</div>
        <div class="cp-kpi-val"><?= $rank ? ('#' . (int)$rank) : '—' ?></div>
      </div>
      <div class="cp-kpi text-center" style="min-width:95px;">
        <div class="cp-muted small">Runs (HS)</div>
        <div class="cp-kpi-val text-white"><?= $totRuns ?> <span class="small cp-muted fs-6">(<?= $highScore ?>)</span></div>
      </div>
      <div class="cp-kpi text-center" style="min-width:95px;">
        <div class="cp-muted small">Wkts (Best)</div>
        <div class="cp-kpi-val text-info"><?= $totWkts ?> <span class="small cp-muted fs-6">(<?= $bestWkts ?>)</span></div>
      </div>
    </div>
  </div>
</div>

<!-- Career Summary & Form Guide Chart -->
<div class="row g-3 mb-3">
  <div class="col-lg-4">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3">Career Totals</h5>
      <div class="row g-2 small">
        <div class="col-6 d-flex justify-content-between border-bottom border-secondary py-2"><span class="cp-muted">Fours</span><strong><?= $totFours ?></strong></div>
        <div class="col-6 d-flex justify-content-between border-bottom border-secondary py-2"><span class="cp-muted">Sixes</span><strong><?= $totSixes ?></strong></div>
        <div class="col-6 d-flex justify-content-between border-bottom border-secondary py-2"><span class="cp-muted">50s / 100s</span><strong><?= $fifties ?> / <?= $hundreds ?></strong></div>
        <div class="col-6 d-flex justify-content-between border-bottom border-secondary py-2"><span class="cp-muted">3W / 5W</span><strong><?= $threeW ?> / <?= $fiveW ?></strong></div>
        <div class="col-6 d-flex justify-content-between border-bottom border-secondary py-2"><span class="cp-muted">Catches</span><strong><?= $totCatches ?></strong></div>
        <div class="col-6 d-flex justify-content-between border-bottom border-secondary py-2"><span class="cp-muted">Runouts</span><strong><?= $totRunouts ?></strong></div>
        <div class="col-6 d-flex justify-content-between py-2"><span class="cp-muted">Stumpings</span><strong><?= $totStump ?></strong></div>
        <div class="col-6 d-flex justify-content-between py-2"><span class="cp-muted">Maidens</span><strong><?= $totMaidens ?></strong></div>
        <div class="col-12 d-flex justify-content-between border-top border-secondary pt-2 mt-1"><span class="text-success fw-semibold"><i class="fas fa-hand-paper me-1"></i>Total Fielding Dismissals</span><strong class="text-success"><?= $totCatches + $totRunouts + $totStump ?></strong></div>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <div class="cp-card p-4 h-100">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h5 class="fw-bold mb-0">Recent Form (Last 10 Matches)</h5>
        <span class="small cp-muted">Points & Runs</span>
      </div>
      <?php if (!$chartMatches): ?>
        <div class="cp-muted py-5 text-center">Play a match to unlock your performance chart.</div>
      <?php else: ?>
        <div style="height:220px;"><canvas id="playerFormChart"></canvas></div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="cp-card p-3 p-md-4">
  <div class="d-flex justify-content-between align-items-end mb-2">
    <div>
      <div class="fw-bold">Match Performance History</div>
      <div class="cp-muted small">Points are calculated automatically from the active scoring rules.</div>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead>
        <tr>
          <th>Match</th>
          <th class="text-end">Runs</th>
          <th class="text-end">4s</th>
          <th class="text-end">6s</th>
          <th class="text-end">Wkts</th>
          <th class="text-end">Catches</th>
          <th class="text-end">Runouts</th>
          <th class="text-end">Stump</th>
          <th class="text-end">Maidens</th>
          <th class="text-end">Points</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$matches): ?>
          <tr><td colspan="10" class="cp-muted py-4 text-center">No match stats yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($matches as $m): ?>
          <tr>
            <td>
              <a href="match.php?id=<?= (int)$m['match_id'] ?>" class="fw-semibold text-light text-decoration-none"><?= h((string)$m['match_name']) ?></a>
              <div class="small cp-muted"><?= h((string)$m['match_date']) ?><?= !empty($m['venue']) ? ' • ' . h((string)$m['venue']) : '' ?></div>
            </td>
            <td class="text-end"><?= (int)$m['runs'] ?></td>
            <td class="text-end"><?= (int)$m['fours'] ?></td>
            <td class="text-end"><?= (int)$m['sixes'] ?></td>
            <td class="text-end"><?= (int)$m['wickets'] ?></td>
            <td class="text-end"><?= (int)$m['catches'] ?></td>
            <td class="text-end"><?= (int)$m['runouts'] ?></td>
            <td class="text-end"><?= (int)$m['stumpings'] ?></td>
            <td class="text-end"><?= (int)$m['maiden_overs'] ?></td>
            <td class="text-end fw-bold text-warning"><?= (int)$m['points'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($chartMatches): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
new Chart(document.getElementById('playerFormChart'), {
  type: 'line',
  data: {
    labels: <?= json_encode($chartLabels) ?>,
    datasets: [
      {
        label: 'Points',
        data: <?= json_encode($chartPts) ?>,
        borderColor: '#15d17a',
        backgroundColor: 'rgba(21,209,122,0.16)',
        tension: 0.35,
        fill: true
      },
      {
        label: 'Runs',
        data: <?= json_encode($chartRuns) ?>,
        borderColor: '#38bdf8',
        backgroundColor: 'transparent',
        tension: 0.35
      }
    ]
  },
  options: {
    responsive: true,
    maintainAspectRatio: false,
    plugins: { legend: { labels: { color: '#cfe4da' } } },
    scales: {
      x: { ticks: { color: '#8fa99c' }, grid: { color: 'rgba(255,255,255,0.06)' } },
      y: { beginAtZero: true, ticks: { color: '#8fa99c' }, grid: { color: 'rgba(255,255,255,0.06)' } }
    }
  }
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
