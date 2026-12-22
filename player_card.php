<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';

$playerId = (int)($_GET['id'] ?? 0);
if ($playerId <= 0) {
    http_response_code(404);
    exit('Player ID required.');
}

$player = fetch_player_totals($playerId);
if (!$player) {
    http_response_code(404);
    exit('Player not found.');
}

$rank = fetch_player_rank($playerId);
$matches = fetch_player_match_rows($playerId);

$totRuns = 0; $totFours = 0; $totSixes = 0; $totWkts = 0;
$fifties = 0; $hundreds = 0; $hs = 0; $bestWkts = 0;
foreach ($matches as $m) {
    $r = (int)$m['runs'];
    $w = (int)$m['wickets'];
    $totRuns += $r;
    $totFours += (int)$m['fours'];
    $totSixes += (int)$m['sixes'];
    $totWkts += $w;
    if ($r > $hs) $hs = $r;
    if ($w > $bestWkts) $bestWkts = $w;
    if ($r >= 100) $hundreds++;
    elseif ($r >= 50) $fifties++;
}

$payload = [
    'app' => APP_NAME,
    'name' => (string)$player['full_name'],
    'rank' => $rank ? ('#' . $rank) : '—',
    'points' => (int)$player['total_points'],
    'matches' => count($matches),
    'runs' => $totRuns,
    'hs' => $hs,
    'wkts' => $totWkts,
    'best_wkts' => $bestWkts,
    'fours' => $totFours,
    'sixes' => $totSixes,
    'fifties' => $fifties,
    'hundreds' => $hundreds,
    'photo' => !empty($player['photo_path']) ? url_for((string)$player['photo_path']) : '',
];

$cpPageTitle = $player['full_name'] . ' — Shareable Stat Card | ' . APP_NAME;
$cpPageDescription = $player['full_name'] . ': ' . (int)$player['total_points'] . ' MVP pts, ' . $totRuns . ' runs, ' . $totWkts . ' wickets.';
require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-id-card me-1"></i> Player Stat Card</div>
    <h2 class="fw-bold mb-1"><?= h((string)$player['full_name']) ?> — Share Card</h2>
    <div class="cp-muted">1080×1080 broadcast-dark PNG ready for Instagram, WhatsApp, or LinkedIn.</div>
  </div>
  <div class="d-flex gap-2">
    <button type="button" class="btn btn-cp px-4" onclick="downloadPlayerCard()"><i class="fas fa-download me-1"></i>Download PNG</button>
    <a class="btn btn-outline-light" href="player.php?id=<?= $playerId ?>">Back to Profile</a>
  </div>
</div>

<div class="cp-card p-3 p-md-4 text-center">
  <canvas id="playerCardCanvas" width="1080" height="1080" style="max-width:520px;width:100%;height:auto;border-radius:18px;box-shadow:0 20px 60px rgba(0,0,0,0.55);"></canvas>
</div>

<script>
const pData = <?= json_encode($payload, JSON_UNESCAPED_UNICODE) ?>;

function roundRect(ctx, x, y, w, h, r) {
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.arcTo(x + w, y, x + w, y + h, r);
  ctx.arcTo(x + w, y + h, x, y + h, r);
  ctx.arcTo(x, y + h, x, y, r);
  ctx.arcTo(x, y, x + w, y, r);
  ctx.closePath();
}

function drawPlayerCard() {
  const c = document.getElementById('playerCardCanvas');
  const ctx = c.getContext('2d');
  const W = c.width, H = c.height;

  // Broadcast dark gradient
  const bg = ctx.createLinearGradient(0, 0, W, H);
  bg.addColorStop(0, '#060f14');
  bg.addColorStop(0.5, '#0c241b');
  bg.addColorStop(1, '#07121a');
  ctx.fillStyle = bg;
  ctx.fillRect(0, 0, W, H);

  const glow = ctx.createRadialGradient(W / 2, 260, 40, W / 2, 260, 520);
  glow.addColorStop(0, 'rgba(21,209,122,0.26)');
  glow.addColorStop(1, 'rgba(21,209,122,0)');
  ctx.fillStyle = glow;
  ctx.fillRect(0, 0, W, H);

  // Outer frame
  roundRect(ctx, 44, 44, W - 88, H - 88, 36);
  ctx.strokeStyle = 'rgba(21,209,122,0.45)';
  ctx.lineWidth = 3;
  ctx.stroke();

  // Brand tag
  ctx.fillStyle = '#15d17a';
  ctx.font = 'bold 28px Outfit, Segoe UI, sans-serif';
  ctx.textAlign = 'center';
  ctx.fillText(pData.app.toUpperCase() + '  •  CAREER CARD', W / 2, 126);

  // Rank pill
  roundRect(ctx, W / 2 - 110, 165, 220, 54, 27);
  ctx.fillStyle = 'rgba(250,204,21,0.16)';
  ctx.fill();
  ctx.strokeStyle = 'rgba(250,204,21,0.6)';
  ctx.lineWidth = 2;
  ctx.stroke();
  ctx.fillStyle = '#facc15';
  ctx.font = 'bold 28px Outfit, Segoe UI, sans-serif';
  ctx.fillText('RANK ' + pData.rank, W / 2, 202);

  // Player Name
  ctx.fillStyle = '#ffffff';
  ctx.font = 'bold 74px Outfit, Segoe UI, sans-serif';
  ctx.fillText(pData.name, W / 2, 340);

  ctx.fillStyle = '#98b6a7';
  ctx.font = '28px Inter, Segoe UI, sans-serif';
  ctx.fillText(pData.matches + ' Matches Recorded', W / 2, 392);

  // Hero MVP Points Box
  roundRect(ctx, 180, 440, W - 360, 170, 26);
  ctx.fillStyle = 'rgba(21,209,122,0.12)';
  ctx.fill();
  ctx.strokeStyle = 'rgba(21,209,122,0.45)';
  ctx.lineWidth = 2;
  ctx.stroke();
  ctx.fillStyle = '#98b6a7';
  ctx.font = 'bold 24px Inter, Segoe UI, sans-serif';
  ctx.fillText('TOTAL MVP POINTS', W / 2, 492);
  ctx.fillStyle = '#facc15';
  ctx.font = 'bold 84px Outfit, Segoe UI, sans-serif';
  ctx.fillText(String(pData.points), W / 2, 576);

  // 4-stat grid
  const stats = [
    ['RUNS', String(pData.runs), 'HS ' + pData.hs, '#38bdf8'],
    ['WICKETS', String(pData.wkts), 'Best ' + pData.best_wkts + 'W', '#15d17a'],
    ['4s / 6s', pData.fours + ' / ' + pData.sixes, 'Boundaries', '#facc15'],
    ['50s / 100s', pData.fifties + ' / ' + pData.hundreds, 'Milestones', '#f472b6'],
  ];
  const bw = 420, bh = 140, gap = 40, startX = (W - (bw * 2 + gap)) / 2, startY = 660;
  stats.forEach((s, i) => {
    const col = i % 2, row = Math.floor(i / 2);
    const x = startX + col * (bw + gap), y = startY + row * (bh + 28);
    roundRect(ctx, x, y, bw, bh, 22);
    ctx.fillStyle = 'rgba(255,255,255,0.045)';
    ctx.fill();
    ctx.strokeStyle = 'rgba(255,255,255,0.12)';
    ctx.lineWidth = 2;
    ctx.stroke();
    ctx.fillStyle = '#98b6a7';
    ctx.font = 'bold 22px Inter, Segoe UI, sans-serif';
    ctx.fillText(s[0], x + bw / 2, y + 40);
    ctx.fillStyle = s[3];
    ctx.font = 'bold 52px Outfit, Segoe UI, sans-serif';
    ctx.fillText(s[1], x + bw / 2, y + 96);
    ctx.fillStyle = '#98b6a7';
    ctx.font = '20px Inter, Segoe UI, sans-serif';
    ctx.fillText(s[2], x + bw / 2, y + 126);
  });

  // Footer
  ctx.fillStyle = '#648375';
  ctx.font = '22px Inter, Segoe UI, sans-serif';
  ctx.fillText('cricket-point.onrender.com', W / 2, H - 72);
}

function downloadPlayerCard() {
  const c = document.getElementById('playerCardCanvas');
  const a = document.createElement('a');
  a.download = (pData.name || 'player').toLowerCase().replace(/[^a-z0-9]+/g, '_') + '_card.png';
  a.href = c.toDataURL('image/png');
  a.click();
}

drawPlayerCard();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
