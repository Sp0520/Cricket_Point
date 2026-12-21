<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database/cricket_db.php';

$pdo = db();
$players = $pdo->query('SELECT id, full_name FROM players ORDER BY full_name ASC')->fetchAll() ?: [];
$batterId = (int)($_GET['batter_id'] ?? 0);
$bowlerId = (int)($_GET['bowler_id'] ?? 0);

$summary = null;
$shots = [];
if ($batterId > 0 && $bowlerId > 0) {
    $hasSpatial = has_table_column($pdo, 'ball_by_ball', 'shot_angle');
    $cols = 'runs_off_bat, extra_type, is_wicket, wicket_type' . ($hasSpatial ? ', shot_angle, shot_distance' : '');
    $st = $pdo->prepare("SELECT {$cols} FROM ball_by_ball WHERE striker_id = :bat AND bowler_id = :bowl ORDER BY id ASC");
    $st->execute([':bat' => $batterId, ':bowl' => $bowlerId]);
    $balls = $st->fetchAll() ?: [];

    $runs = 0; $faced = 0; $fours = 0; $sixes = 0; $dots = 0; $outs = 0;
    foreach ($balls as $b) {
        $r = (int)$b['runs_off_bat'];
        $et = (string)$b['extra_type'];
        if ($et !== 'wide') $faced++;
        $runs += $r;
        if ($r === 4) $fours++;
        elseif ($r === 6) $sixes++;
        elseif ($r === 0 && $et === 'none') $dots++;
        if (!empty($b['is_wicket']) && !in_array((string)$b['wicket_type'], ['run_out', 'other'], true)) {
            $outs++;
        }
        if ($hasSpatial && $b['shot_angle'] !== null && $b['shot_distance'] !== null) {
            $shots[] = ['angle' => (float)$b['shot_angle'], 'dist' => (float)$b['shot_distance'], 'runs' => $r, 'wkt' => !empty($b['is_wicket'])];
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
  <h2 class="fw-bold mb-1"><i class="fas fa-user-friends text-info me-2"></i>Batter vs Bowler Head-to-Head</h2>
  <div class="cp-muted">Compare career ball-by-ball matchups, dismissals, strike rate, and shot wheel.</div>
</div>

<div class="cp-card p-4 mb-4">
  <form method="get" class="row g-3 align-items-end">
    <div class="col-md-5">
      <label class="form-label">Batter</label>
      <select name="batter_id" class="form-select" required>
        <option value="">-- Select Batter --</option>
        <?php foreach ($players as $p): ?>
          <option value="<?= (int)$p['id'] ?>" <?= $batterId === (int)$p['id'] ? 'selected' : '' ?>><?= h((string)$p['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-5">
      <label class="form-label">Bowler</label>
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
  <div class="row g-4">
    <div class="col-lg-7">
      <div class="cp-card p-4 h-100">
        <h5 class="fw-bold mb-3">Matchup Stats</h5>
        <div class="row g-3 text-center">
          <div class="col-6 col-md-3"><div class="p-3 rounded bg-dark bg-opacity-50"><div class="small cp-muted">Runs</div><div class="fs-3 fw-bold text-warning"><?= $summary['runs'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="p-3 rounded bg-dark bg-opacity-50"><div class="small cp-muted">Balls</div><div class="fs-3 fw-bold"><?= $summary['balls'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="p-3 rounded bg-dark bg-opacity-50"><div class="small cp-muted">Strike Rate</div><div class="fs-3 fw-bold text-success"><?= number_format($summary['sr'], 1) ?></div></div></div>
          <div class="col-6 col-md-3"><div class="p-3 rounded bg-dark bg-opacity-50"><div class="small cp-muted">Dismissals</div><div class="fs-3 fw-bold text-danger"><?= $summary['outs'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="p-3 rounded bg-dark bg-opacity-50"><div class="small cp-muted">Fours</div><div class="fs-4 fw-bold text-primary"><?= $summary['fours'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="p-3 rounded bg-dark bg-opacity-50"><div class="small cp-muted">Sixes</div><div class="fs-4 fw-bold text-success"><?= $summary['sixes'] ?></div></div></div>
          <div class="col-6 col-md-3"><div class="p-3 rounded bg-dark bg-opacity-50"><div class="small cp-muted">Dot %</div><div class="fs-4 fw-bold"><?= number_format($summary['dot_pct'], 1) ?>%</div></div></div>
          <div class="col-6 col-md-3"><div class="p-3 rounded bg-dark bg-opacity-50"><div class="small cp-muted">Average</div><div class="fs-4 fw-bold"><?= $summary['avg'] !== null ? number_format($summary['avg'], 1) : '∞' ?></div></div></div>
        </div>
      </div>
    </div>
    <div class="col-lg-5">
      <div class="cp-card p-4 text-center h-100">
        <h5 class="fw-bold mb-2">Head-to-Head Shot Wheel</h5>
        <canvas id="h2hWheel" width="300" height="300" style="max-width:100%;border-radius:50%;"></canvas>
        <div class="small cp-muted mt-2"><?= count($shots) ?> tracked shot(s)</div>
      </div>
    </div>
  </div>
  <script>
    const shots = <?= json_encode($shots) ?>;
    const c = document.getElementById('h2hWheel');
    const ctx = c.getContext('2d');
    const cx = c.width / 2, cy = c.height / 2, r = c.width * 0.45;
    ctx.fillStyle = '#0e3a22';
    ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,0.5)'; ctx.lineWidth = 2;
    ctx.beginPath(); ctx.arc(cx, cy, r - 4, 0, Math.PI * 2); ctx.stroke();
    shots.forEach((s) => {
      const rad = (s.angle - 90) * Math.PI / 180;
      const d = Math.min(1, s.dist / 100) * (r - 6);
      const tx = cx + Math.cos(rad) * d, ty = cy + Math.sin(rad) * d;
      ctx.strokeStyle = s.wkt ? '#ef4444' : (s.runs === 6 ? '#22c55e' : (s.runs === 4 ? '#3b82f6' : '#cbd5e1'));
      ctx.lineWidth = 2.5;
      ctx.beginPath(); ctx.moveTo(cx, cy); ctx.lineTo(tx, ty); ctx.stroke();
    });
  </script>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
