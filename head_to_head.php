<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database/cricket_db.php';

$pdo = db();
$players = $pdo->query('SELECT id, full_name FROM players ORDER BY full_name ASC')->fetchAll() ?: [];
$batterId = (int)($_GET['batter_id'] ?? 0);
$bowlerId = (int)($_GET['bowler_id'] ?? 0);

// Top rivalries quick-pick (highest volume batter vs bowler matchups)
$rivalries = [];
try {
    $rivalries = $pdo->query('
        SELECT b.striker_id, b.bowler_id,
               p1.full_name AS batter_name, p2.full_name AS bowler_name,
               COUNT(*) AS balls,
               SUM(b.runs_off_bat) AS runs,
               SUM(CASE WHEN b.is_wicket = 1 AND b.wicket_type NOT IN (\'run_out\', \'other\') THEN 1 ELSE 0 END) AS outs
        FROM ball_by_ball b
        JOIN players p1 ON p1.id = b.striker_id
        JOIN players p2 ON p2.id = b.bowler_id
        WHERE b.striker_id IS NOT NULL AND b.bowler_id IS NOT NULL
        GROUP BY b.striker_id, b.bowler_id, p1.full_name, p2.full_name
        HAVING COUNT(*) >= 1
        ORDER BY balls DESC, outs DESC
        LIMIT 8
    ')->fetchAll() ?: [];
} catch (Throwable $e) {
    $rivalries = [];
}

$summary = null;
$shots = [];
$pitchPoints = [];
$phases = [
    'pp' => ['label' => 'Powerplay (1–6)', 'runs' => 0, 'balls' => 0, 'outs' => 0],
    'mid' => ['label' => 'Middle (7–15)', 'runs' => 0, 'balls' => 0, 'outs' => 0],
    'death' => ['label' => 'Death (16+)', 'runs' => 0, 'balls' => 0, 'outs' => 0],
];
$wicketTypes = [];

if ($batterId > 0 && $bowlerId > 0) {
    $hasSpatial = has_table_column($pdo, 'ball_by_ball', 'shot_angle');
    $hasPitch = has_table_column($pdo, 'ball_by_ball', 'pitch_x') && has_table_column($pdo, 'ball_by_ball', 'pitch_y');
    $cols = 'over_number, runs_off_bat, extra_type, is_wicket, wicket_type'
        . ($hasSpatial ? ', shot_angle, shot_distance' : '')
        . ($hasPitch ? ', pitch_x, pitch_y' : '');

    $st = $pdo->prepare("SELECT {$cols} FROM ball_by_ball WHERE striker_id = :bat AND bowler_id = :bowl ORDER BY id ASC");
    $st->execute([':bat' => $batterId, ':bowl' => $bowlerId]);
    $balls = $st->fetchAll() ?: [];

    $runs = 0; $faced = 0; $fours = 0; $sixes = 0; $dots = 0; $outs = 0;
    foreach ($balls as $b) {
        $r = (int)$b['runs_off_bat'];
        $et = (string)$b['extra_type'];
        $ov = (int)($b['over_number'] ?? 0) + 1;
        $phaseKey = $ov <= 6 ? 'pp' : ($ov <= 15 ? 'mid' : 'death');

        if ($et !== 'wide') {
            $faced++;
            $phases[$phaseKey]['balls']++;
        }
        $runs += $r;
        $phases[$phaseKey]['runs'] += $r;

        if ($r === 4) $fours++;
        elseif ($r === 6) $sixes++;
        elseif ($r === 0 && $et === 'none') $dots++;

        $isBowlerOut = !empty($b['is_wicket']) && !in_array((string)$b['wicket_type'], ['run_out', 'other'], true);
        if ($isBowlerOut) {
            $outs++;
            $phases[$phaseKey]['outs']++;
            $wt = (string)($b['wicket_type'] ?: 'wicket');
            $wicketTypes[$wt] = ($wicketTypes[$wt] ?? 0) + 1;
        }
        if ($hasSpatial && $b['shot_angle'] !== null && $b['shot_distance'] !== null) {
            $shots[] = [
                'angle' => (float)$b['shot_angle'],
                'dist' => (float)$b['shot_distance'],
                'runs' => $r,
                'wkt' => !empty($b['is_wicket']),
            ];
        }
        if ($hasPitch && $b['pitch_x'] !== null && $b['pitch_y'] !== null) {
            $pitchPoints[] = [
                'x' => (float)$b['pitch_x'],
                'y' => (float)$b['pitch_y'],
                'runs' => $r,
                'wkt' => !empty($b['is_wicket']),
            ];
        }
    }
    $summary = [
        'runs' => $runs,
        'balls' => $faced,
        'sr' => $faced > 0 ? round(($runs / $faced) * 100, 1) : 0.0,
        'avg' => $outs > 0 ? round($runs / $outs, 1) : null,
        'fours' => $fours,
        'sixes' => $sixes,
        'dots' => $dots,
        'outs' => $outs,
        'dot_pct' => $faced > 0 ? round(($dots / $faced) * 100, 1) : 0.0,
    ];
}

require_once __DIR__ . '/header.php';
?>

<div class="mb-4">
  <div class="cp-section-label"><i class="fas fa-crosshairs me-1"></i> Matchup Analytics</div>
  <h2 class="fw-bold mb-1">Batter vs Bowler Head-to-Head</h2>
  <div class="cp-muted">Career ball-by-ball matchups, phase splits, dismissal modes, shot wheel &amp; bowling pitch heatmap.</div>
</div>

<div class="cp-card p-4 mb-4">
  <form method="get" class="row g-3 align-items-end">
    <div class="col-md-5">
      <label class="form-label small cp-muted">Batter</label>
      <select name="batter_id" class="form-select" required>
        <option value="">-- Select Batter --</option>
        <?php foreach ($players as $p): ?>
          <option value="<?= (int)$p['id'] ?>" <?= $batterId === (int)$p['id'] ? 'selected' : '' ?>><?= h((string)$p['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-5">
      <label class="form-label small cp-muted">Bowler</label>
      <select name="bowler_id" class="form-select" required>
        <option value="">-- Select Bowler --</option>
        <?php foreach ($players as $p): ?>
          <option value="<?= (int)$p['id'] ?>" <?= $bowlerId === (int)$p['id'] ? 'selected' : '' ?>><?= h((string)$p['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2 d-grid">
      <button type="submit" class="btn btn-cp">Compare</button>
    </div>
  </form>
</div>

<?php if ($summary !== null): ?>
  <div class="row g-4 mb-4">
    <div class="col-lg-6">
      <div class="cp-card p-4 h-100">
        <h5 class="fw-bold mb-3">Matchup Summary</h5>
        <div class="row g-3 text-center mb-4">
          <div class="col-6 col-md-3"><div class="cp-kpi"><div class="small cp-muted">Runs</div><div class="cp-kpi-val text-warning"><?= $summary['runs'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="cp-kpi"><div class="small cp-muted">Balls</div><div class="cp-kpi-val"><?= $summary['balls'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="cp-kpi"><div class="small cp-muted">SR</div><div class="cp-kpi-val text-success"><?= number_format($summary['sr'], 1) ?></div></div></div>
          <div class="col-6 col-md-3"><div class="cp-kpi"><div class="small cp-muted">Outs</div><div class="cp-kpi-val text-danger"><?= $summary['outs'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="cp-kpi"><div class="small cp-muted">4s</div><div class="fs-4 fw-bold text-info"><?= $summary['fours'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="cp-kpi"><div class="small cp-muted">6s</div><div class="fs-4 fw-bold text-success"><?= $summary['sixes'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="cp-kpi"><div class="small cp-muted">Dot %</div><div class="fs-4 fw-bold"><?= number_format($summary['dot_pct'], 1) ?>%</div></div></div>
          <div class="col-6 col-md-3"><div class="cp-kpi"><div class="small cp-muted">Avg</div><div class="fs-4 fw-bold"><?= $summary['avg'] !== null ? number_format($summary['avg'], 1) : '∞' ?></div></div></div>
        </div>

        <h6 class="fw-bold mb-2"><i class="fas fa-layer-group text-info me-2"></i>Phase Breakdown</h6>
        <div class="row g-2 mb-3">
          <?php foreach ($phases as $ph): ?>
            <?php $pSr = $ph['balls'] > 0 ? round(($ph['runs'] / $ph['balls']) * 100, 1) : 0.0; ?>
            <div class="col-4">
              <div class="p-2 rounded-3 bg-dark bg-opacity-50 border border-secondary border-opacity-25 text-center">
                <div class="small cp-muted" style="font-size:.72rem;"><?= h($ph['label']) ?></div>
                <div class="fw-bold"><?= $ph['runs'] ?> (<?= $ph['balls'] ?>)</div>
                <div class="small text-danger"><?= $ph['outs'] ?>W · <span class="text-success">SR <?= number_format($pSr, 0) ?></span></div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>

        <?php if ($wicketTypes): ?>
          <h6 class="fw-bold mb-2"><i class="fas fa-skull-crossbones text-danger me-2"></i>Dismissal Modes</h6>
          <div class="d-flex flex-wrap gap-2">
            <?php foreach ($wicketTypes as $wt => $cnt): ?>
              <span class="badge bg-danger bg-opacity-25 text-danger border border-danger border-opacity-50 px-3 py-2 text-capitalize">
                <?= h(str_replace('_', ' ', $wt)) ?>: <?= (int)$cnt ?>
              </span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="col-lg-3 col-md-6">
      <div class="cp-card p-4 text-center h-100">
        <h6 class="fw-bold mb-2"><i class="fas fa-chart-pie text-success me-1"></i>Shot Wheel</h6>
        <canvas id="h2hWheel" width="240" height="240" style="max-width:100%;border-radius:50%;"></canvas>
        <div class="small cp-muted mt-2"><?= count($shots) ?> tracked shot(s)</div>
      </div>
    </div>

    <div class="col-lg-3 col-md-6">
      <div class="cp-card p-4 text-center h-100">
        <h6 class="fw-bold mb-2"><i class="fas fa-fire text-warning me-1"></i>Pitch Heatmap</h6>
        <canvas id="h2hPitch" width="200" height="250" style="max-width:100%;border-radius:12px;"></canvas>
        <div class="small cp-muted mt-2"><?= count($pitchPoints) ?> tracked pitch map(s)</div>
      </div>
    </div>
  </div>

  <script>
    (function () {
      const shots = <?= json_encode($shots) ?>;
      const c = document.getElementById('h2hWheel');
      const ctx = c.getContext('2d');
      const cx = c.width / 2, cy = c.height / 2, r = c.width * 0.45;
      ctx.fillStyle = '#0c3120';
      ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.fill();
      ctx.strokeStyle = 'rgba(255,255,255,0.45)'; ctx.lineWidth = 2;
      ctx.beginPath(); ctx.arc(cx, cy, r - 4, 0, Math.PI * 2); ctx.stroke();
      ctx.strokeStyle = 'rgba(255,255,255,0.18)'; ctx.lineWidth = 1;
      ctx.beginPath(); ctx.arc(cx, cy, r * 0.45, 0, Math.PI * 2); ctx.stroke();
      shots.forEach((s) => {
        const rad = (s.angle - 90) * Math.PI / 180;
        const d = Math.min(1, s.dist / 100) * (r - 6);
        const tx = cx + Math.cos(rad) * d, ty = cy + Math.sin(rad) * d;
        ctx.strokeStyle = s.wkt ? '#ef4444' : (s.runs === 6 ? '#22c55e' : (s.runs === 4 ? '#38bdf8' : '#cbd5e1'));
        ctx.lineWidth = 2.4;
        ctx.beginPath(); ctx.moveTo(cx, cy); ctx.lineTo(tx, ty); ctx.stroke();
      });

      const pitchPts = <?= json_encode($pitchPoints) ?>;
      const pc = document.getElementById('h2hPitch');
      const pctx = pc.getContext('2d');
      // Draw stylized pitch strip
      pctx.fillStyle = '#14261c';
      pctx.fillRect(0, 0, pc.width, pc.height);
      const sx = pc.width * 0.22, sw = pc.width * 0.56, sy = 16, sh = pc.height - 32;
      pctx.fillStyle = '#c9ae82';
      pctx.fillRect(sx, sy, sw, sh);
      // Crease lines & length zones
      pctx.strokeStyle = 'rgba(255,255,255,0.75)';
      pctx.lineWidth = 2;
      pctx.beginPath();
      pctx.moveTo(sx, sy + 24); pctx.lineTo(sx + sw, sy + 24);
      pctx.moveTo(sx, sy + sh - 24); pctx.lineTo(sx + sw, sy + sh - 24);
      pctx.stroke();
      pctx.setLineDash([4, 4]);
      pctx.strokeStyle = 'rgba(0,0,0,0.22)';
      pctx.lineWidth = 1;
      [0.25, 0.5, 0.75].forEach(f => {
        pctx.beginPath();
        pctx.moveTo(sx, sy + sh * f); pctx.lineTo(sx + sw, sy + sh * f);
        pctx.stroke();
      });
      pctx.setLineDash([]);
      // Plot pitch points with subtle glow
      pitchPts.forEach(p => {
        const px = sx + (Math.min(100, Math.max(0, p.x)) / 100) * sw;
        const py = sy + (Math.min(100, Math.max(0, p.y)) / 100) * sh;
        const color = p.wkt ? 'rgba(239,68,68,0.85)' : (p.runs >= 4 ? 'rgba(34,197,94,0.85)' : 'rgba(56,189,248,0.75)');
        const g = pctx.createRadialGradient(px, py, 2, px, py, 16);
        g.addColorStop(0, color);
        g.addColorStop(1, 'rgba(0,0,0,0)');
        pctx.fillStyle = g;
        pctx.beginPath(); pctx.arc(px, py, 16, 0, Math.PI * 2); pctx.fill();
        pctx.fillStyle = p.wkt ? '#ef4444' : (p.runs >= 4 ? '#16a34a' : '#0ea5e9');
        pctx.beginPath(); pctx.arc(px, py, 4, 0, Math.PI * 2); pctx.fill();
      });
      // Stumps markers
      pctx.fillStyle = '#fef08a';
      [0.42, 0.5, 0.58].forEach(fx => {
        pctx.fillRect(sx + sw * fx - 1.5, sy + 6, 3, 10);
        pctx.fillRect(sx + sw * fx - 1.5, sy + sh - 16, 3, 10);
      });
    })();
  </script>
<?php endif; ?>

<?php if ($rivalries): ?>
  <div class="cp-card p-4">
    <h5 class="fw-bold mb-3"><i class="fas fa-bolt text-warning me-2"></i>Top Recorded Rivalries</h5>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr><th>Batter</th><th>vs Bowler</th><th class="text-end">Balls</th><th class="text-end">Runs</th><th class="text-end">Outs</th><th class="text-end">View</th></tr>
        </thead>
        <tbody>
          <?php foreach ($rivalries as $rv): ?>
            <tr>
              <td class="fw-semibold"><?= h((string)$rv['batter_name']) ?></td>
              <td class="cp-muted"><?= h((string)$rv['bowler_name']) ?></td>
              <td class="text-end"><?= (int)$rv['balls'] ?></td>
              <td class="text-end fw-bold text-warning"><?= (int)$rv['runs'] ?></td>
              <td class="text-end fw-bold text-danger"><?= (int)$rv['outs'] ?></td>
              <td class="text-end">
                <a class="btn btn-sm btn-outline-info" href="head_to_head.php?batter_id=<?= (int)$rv['striker_id'] ?>&bowler_id=<?= (int)$rv['bowler_id'] ?>">Analyze</a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
