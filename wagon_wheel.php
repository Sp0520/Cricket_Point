<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database/cricket_db.php';

$matchId = (int)($_GET['match_id'] ?? 0);
$innings = (int)($_GET['innings'] ?? 1);
$match = $matchId > 0 ? get_match_details($matchId) : null;

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-bullseye me-1"></i> Spatial Shot Tracking</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-crosshairs text-success me-2"></i>Wagon Wheel &amp; Pitch Map</h2>
    <div class="cp-muted"><?= $match ? h((string)$match['match_name']) : 'Interactive shot-direction & bowler pitch heatmap viewer' ?></div>
  </div>
  <?php if ($matchId > 0): ?>
    <div class="d-flex gap-2">
      <a class="btn btn-sm <?= $innings === 1 ? 'btn-cp' : 'btn-outline-secondary' ?>" href="?match_id=<?= $matchId ?>&innings=1">Innings 1</a>
      <a class="btn btn-sm <?= $innings === 2 ? 'btn-cp' : 'btn-outline-secondary' ?>" href="?match_id=<?= $matchId ?>&innings=2">Innings 2</a>
      <a class="btn btn-sm btn-outline-info" href="match_scoreboard.php?match_id=<?= $matchId ?>&innings=<?= $innings ?>">3D Scoreboard</a>
    </div>
  <?php endif; ?>
</div>

<div class="row g-4">
  <div class="col-lg-6">
    <div class="cp-card p-4 text-center h-100">
      <h5 class="fw-bold mb-2">Shot Wagon Wheel</h5>
      <div class="small cp-muted mb-3">
        <span class="me-2"><span class="badge bg-secondary">1-2</span> Singles/Doubles</span>
        <span class="me-2"><span class="badge bg-primary">4</span> Boundary</span>
        <span class="me-2"><span class="badge bg-success">6</span> Six</span>
        <span><span class="badge bg-danger">W</span> Wicket</span>
      </div>
      <canvas id="wagonCanvas" width="460" height="460" style="max-width:100%;height:auto;border-radius:50%;"></canvas>
      <div id="wagonMsg" class="small cp-muted mt-3"></div>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="cp-card p-4 text-center h-100">
      <h5 class="fw-bold mb-2">Bowler Pitch Map</h5>
      <div class="small cp-muted mb-3">Landing zones along the 22-yard strip (Yorker / Full / Good / Short)</div>
      <canvas id="pitchCanvas" width="360" height="460" style="max-width:100%;height:auto;border-radius:14px;"></canvas>
      <div id="pitchMsg" class="small cp-muted mt-3"></div>
    </div>
  </div>
</div>

<script>
const wwMatchId = <?= (int)$matchId ?>;
const wwInnings = <?= (int)$innings ?>;

function drawWagonBase(ctx, W, H) {
  const cx = W / 2, cy = H / 2, r = W * 0.45;
  ctx.clearRect(0, 0, W, H);
  // Outfield
  const g = ctx.createRadialGradient(cx, cy, 10, cx, cy, r);
  g.addColorStop(0, '#1a5a35');
  g.addColorStop(1, '#0d311d');
  ctx.fillStyle = g;
  ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.fill();
  // Boundary rope
  ctx.strokeStyle = 'rgba(255,255,255,0.65)';
  ctx.lineWidth = 3;
  ctx.beginPath(); ctx.arc(cx, cy, r - 6, 0, Math.PI * 2); ctx.stroke();
  // 30-yard circle
  ctx.setLineDash([6, 6]);
  ctx.strokeStyle = 'rgba(255,255,255,0.35)';
  ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.arc(cx, cy, r * 0.48, 0, Math.PI * 2); ctx.stroke();
  ctx.setLineDash([]);
  // Pitch strip
  ctx.fillStyle = '#c8a97e';
  ctx.fillRect(cx - 10, cy - 32, 20, 64);
  return { cx, cy, r: r - 10 };
}

function drawPitchBase(ctx, W, H) {
  ctx.clearRect(0, 0, W, H);
  ctx.fillStyle = '#0e331f';
  ctx.fillRect(0, 0, W, H);
  // Pitch strip
  ctx.fillStyle = '#c8a97e';
  ctx.fillRect(W * 0.2, 30, W * 0.6, H - 60);
  // Length bands
  const zones = [
    [30, 85, 'rgba(239,68,68,0.18)', 'YORKER'],
    [115, 100, 'rgba(56,189,248,0.16)', 'FULL'],
    [215, 110, 'rgba(34,197,94,0.18)', 'GOOD'],
    [325, 105, 'rgba(250,204,21,0.18)', 'SHORT'],
  ];
  ctx.font = 'bold 11px system-ui, sans-serif';
  ctx.textAlign = 'right';
  zones.forEach(([y, h, col, label]) => {
    ctx.fillStyle = col;
    ctx.fillRect(W * 0.2, y, W * 0.6, h);
    ctx.fillStyle = 'rgba(255,255,255,0.75)';
    ctx.fillText(label, W * 0.17, y + h / 2 + 4);
  });
  // Crease lines
  ctx.strokeStyle = '#fff';
  ctx.lineWidth = 2;
  ctx.beginPath(); ctx.moveTo(W * 0.2, 58); ctx.lineTo(W * 0.8, 58); ctx.stroke();
  ctx.beginPath(); ctx.moveTo(W * 0.2, H - 58); ctx.lineTo(W * 0.8, H - 58); ctx.stroke();
}

function renderData(balls) {
  const wc = document.getElementById('wagonCanvas');
  const wctx = wc.getContext('2d');
  const { cx, cy, r } = drawWagonBase(wctx, wc.width, wc.height);

  const pc = document.getElementById('pitchCanvas');
  const pctx = pc.getContext('2d');
  drawPitchBase(pctx, pc.width, pc.height);

  let shotCount = 0;
  let pitchCount = 0;

  balls.forEach((b) => {
    const runs = Number(b.runs_off_bat || 0);
    const isWkt = Number(b.is_wicket || 0) === 1;
    let color = '#cbd5e1';
    if (isWkt) color = '#ef4444';
    else if (runs === 6) color = '#22c55e';
    else if (runs === 4) color = '#3b82f6';
    else if (runs === 0) color = '#94a3b8';

    if (b.shot_angle !== null && b.shot_distance !== null) {
      shotCount++;
      const rad = (Number(b.shot_angle) - 90) * Math.PI / 180;
      const dist = Math.min(1, Math.max(0.08, Number(b.shot_distance) / 100)) * r;
      const tx = cx + Math.cos(rad) * dist;
      const ty = cy + Math.sin(rad) * dist;
      wctx.strokeStyle = color;
      wctx.lineWidth = runs >= 4 || isWkt ? 3 : 2;
      wctx.beginPath(); wctx.moveTo(cx, cy); wctx.lineTo(tx, ty); wctx.stroke();
      wctx.fillStyle = color;
      wctx.beginPath(); wctx.arc(tx, ty, runs >= 4 || isWkt ? 5 : 3.5, 0, Math.PI * 2); wctx.fill();
    }

    if (b.pitch_x !== null && b.pitch_y !== null) {
      pitchCount++;
      const px = pc.width * 0.2 + (Math.min(100, Math.max(0, Number(b.pitch_x))) / 100) * (pc.width * 0.6);
      const py = 30 + (Math.min(100, Math.max(0, Number(b.pitch_y))) / 100) * (pc.height - 60);
      pctx.fillStyle = color;
      pctx.beginPath(); pctx.arc(px, py, isWkt ? 7 : 5, 0, Math.PI * 2); pctx.fill();
      pctx.strokeStyle = '#0b1114';
      pctx.lineWidth = 1.5;
      pctx.stroke();
    }
  });

  document.getElementById('wagonMsg').textContent = shotCount > 0
    ? `Showing ${shotCount} tracked shot(s).`
    : 'No shot coordinates recorded for this innings yet. Pass shot_angle & shot_distance in live scoring to populate.';
  document.getElementById('pitchMsg').textContent = pitchCount > 0
    ? `Showing ${pitchCount} tracked delivery pitch point(s).`
    : 'No pitch coordinates recorded yet. Pass pitch_x & pitch_y in live scoring to populate.';
}

if (wwMatchId > 0) {
  fetch(`api/wagon_wheel.php?match_id=${wwMatchId}&innings=${wwInnings}`)
    .then(r => r.json())
    .then(d => renderData(d.balls || []))
    .catch(() => renderData([]));
} else {
  renderData([]);
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
