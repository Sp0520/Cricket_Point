<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

$pdo = db();
$players = $pdo->query('SELECT id, full_name FROM players ORDER BY full_name ASC')->fetchAll() ?: [];
$p1Id = (int)($_GET['p1'] ?? (count($players) >= 1 ? (int)$players[0]['id'] : 0));
$p2Id = (int)($_GET['p2'] ?? (count($players) >= 2 ? (int)$players[1]['id'] : 0));

function load_compare_stats(PDO $pdo, int $pid): ?array
{
    if ($pid <= 0) return null;
    $st = $pdo->prepare('
        SELECT p.id, p.full_name, p.photo_path,
               COUNT(DISTINCT s.match_id) AS matches,
               COALESCE(SUM(s.runs),0) AS runs,
               COALESCE(SUM(s.balls_faced),0) AS bf,
               COALESCE(SUM(s.fours),0) AS fours,
               COALESCE(SUM(s.sixes),0) AS sixes,
               COALESCE(SUM(s.wickets),0) AS wickets,
               COALESCE(SUM(s.catches + s.runouts + s.stumpings),0) AS fielding,
               COALESCE(SUM(s.points),0) AS points,
               COALESCE(SUM(s.balls_bowled),0) AS bb,
               COALESCE(SUM(s.runs_conceded),0) AS rc
        FROM players p
        LEFT JOIN player_match_stats s ON s.player_id = p.id
        WHERE p.id = :id
        GROUP BY p.id, p.full_name, p.photo_path
        LIMIT 1
    ');
    $st->execute([':id' => $pid]);
    $r = $st->fetch();
    if (!$r) return null;
    $r['sr'] = (int)$r['bf'] > 0 ? round(((int)$r['runs'] / (int)$r['bf']) * 100, 1) : 0.0;
    $r['econ'] = (int)$r['bb'] > 0 ? round((int)$r['rc'] / ((int)$r['bb'] / 6), 2) : 0.0;
    return $r;
}

$p1 = load_compare_stats($pdo, $p1Id);
$p2 = load_compare_stats($pdo, $p2Id);

require_once __DIR__ . '/header.php';
?>

<div class="mb-4">
  <div class="cp-section-label"><i class="fas fa-chart-radar me-1"></i> Side-by-Side Analytics</div>
  <h2 class="fw-bold mb-1"><i class="fas fa-balance-scale text-info me-2"></i>Compare Players</h2>
  <div class="cp-muted">Side-by-side radar chart and career stats comparison.</div>
</div>

<div class="cp-card p-4 mb-4">
  <form method="get" class="row g-3 align-items-end">
    <div class="col-md-5">
      <label class="form-label">Player 1</label>
      <select name="p1" class="form-select">
        <?php foreach ($players as $p): ?>
          <option value="<?= (int)$p['id'] ?>" <?= $p1Id === (int)$p['id'] ? 'selected' : '' ?>><?= h((string)$p['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-5">
      <label class="form-label">Player 2</label>
      <select name="p2" class="form-select">
        <?php foreach ($players as $p): ?>
          <option value="<?= (int)$p['id'] ?>" <?= $p2Id === (int)$p['id'] ? 'selected' : '' ?>><?= h((string)$p['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2 d-grid"><button type="submit" class="btn btn-cp">Compare</button></div>
  </form>
</div>

<?php if ($p1 && $p2): ?>
  <div class="row g-4">
    <div class="col-lg-6">
      <div class="cp-card p-4 h-100">
        <div class="table-responsive">
          <table class="table align-middle mb-0">
            <thead>
              <tr>
                <th class="text-success"><?= h((string)$p1['full_name']) ?></th>
                <th class="text-center cp-muted">Metric</th>
                <th class="text-end text-info"><?= h((string)$p2['full_name']) ?></th>
              </tr>
            </thead>
            <tbody>
              <?php
              $rows = [
                  ['Matches', (int)$p1['matches'], (int)$p2['matches']],
                  ['Fantasy Points', (int)$p1['points'], (int)$p2['points']],
                  ['Runs', (int)$p1['runs'], (int)$p2['runs']],
                  ['Strike Rate', (float)$p1['sr'], (float)$p2['sr']],
                  ['Fours', (int)$p1['fours'], (int)$p2['fours']],
                  ['Sixes', (int)$p1['sixes'], (int)$p2['sixes']],
                  ['Wickets', (int)$p1['wickets'], (int)$p2['wickets']],
                  ['Fielding', (int)$p1['fielding'], (int)$p2['fielding']],
              ];
              foreach ($rows as [$label, $v1, $v2]):
              ?>
                <tr>
                  <td class="<?= $v1 >= $v2 ? 'fw-bold text-success' : 'cp-muted' ?>"><?= $v1 ?></td>
                  <td class="text-center small cp-muted"><?= h($label) ?></td>
                  <td class="text-end <?= $v2 >= $v1 ? 'fw-bold text-info' : 'cp-muted' ?>"><?= $v2 ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <div class="col-lg-6">
      <div class="cp-card p-4 text-center h-100">
        <h5 class="fw-bold mb-3">Radar Profile (Normalized)</h5>
        <div style="height:300px;"><canvas id="compareRadar"></canvas></div>
      </div>
    </div>
  </div>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
  <script>
    const maxOf = (a, b) => Math.max(1, a, b);
    const s1 = <?= json_encode($p1) ?>;
    const s2 = <?= json_encode($p2) ?>;
    const labels = ['Points', 'Runs', 'Strike Rate', 'Sixes', 'Wickets', 'Fielding'];
    const raw1 = [Number(s1.points), Number(s1.runs), Number(s1.sr), Number(s1.sixes), Number(s1.wickets), Number(s1.fielding)];
    const raw2 = [Number(s2.points), Number(s2.runs), Number(s2.sr), Number(s2.sixes), Number(s2.wickets), Number(s2.fielding)];
    const norm = (arr) => arr.map((v, i) => Math.round((v / maxOf(raw1[i], raw2[i])) * 100));
    new Chart(document.getElementById('compareRadar'), {
      type: 'radar',
      data: {
        labels,
        datasets: [
          { label: s1.full_name, data: norm(raw1), borderColor: '#15d17a', backgroundColor: 'rgba(21,209,122,0.22)' },
          { label: s2.full_name, data: norm(raw2), borderColor: '#38bdf8', backgroundColor: 'rgba(56,189,248,0.22)' }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: { r: { beginAtZero: true, max: 100, grid: { color: 'rgba(255,255,255,0.1)' }, pointLabels: { color: '#dbeee4' }, ticks: { display: false } } },
        plugins: { legend: { labels: { color: '#dbeee4' } } }
      }
    });
  </script>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
