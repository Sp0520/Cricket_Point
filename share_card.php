<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';

$matchId = (int)($_GET['match_id'] ?? 0);
if ($matchId <= 0) {
    http_response_code(404);
    exit('Match ID required.');
}

$match = fetch_match_with_tournament($matchId);
if (!$match) {
    http_response_code(404);
    exit('Match not found.');
}

$scorecard = fetch_match_scorecard($matchId);
$gsScoreLine = '';
if (!empty($match['result_summary'])) {
    $gsScoreLine = (string)$match['result_summary'];
} elseif (!empty($match['gully_state'])) {
    $gs = json_decode((string)$match['gully_state'], true);
    if (is_array($gs) && !empty($gs['started'])) {
        $gRuns = (int)($gs['runs'] ?? 0);
        $gWkts = (int)($gs['wickets'] ?? 0);
        $gBalls = (int)($gs['balls'] ?? 0);
        $gOv = intdiv($gBalls, 6) . '.' . ($gBalls % 6);
        $gsScoreLine = "LIVE: {$gRuns}/{$gWkts} ({$gOv} ov)";
    }
}
$topBat = null;
$topBowl = null;
foreach ($scorecard as $r) {
    if ($topBat === null || (int)$r['runs'] > (int)$topBat['runs']) {
        $topBat = $r;
    }
    if ($topBowl === null || (int)$r['wickets'] > (int)$topBowl['wickets']) {
        $topBowl = $r;
    }
}

$payload = [
    'app' => APP_NAME,
    'match_name' => (string)$match['match_name'],
    'tournament' => (string)($match['tournament_name'] ?? 'Friendly Match'),
    'date' => (string)($match['match_date'] ?? ''),
    'venue' => (string)($match['venue'] ?? ''),
    'result' => $gsScoreLine,
    'mom_name' => (string)($match['mom_name'] ?? 'TBD'),
    'mom_points' => (int)($match['man_of_match_points'] ?? 0),
    'top_bat' => $topBat ? ($topBat['full_name'] . ' — ' . (int)$topBat['runs'] . ' runs (' . (int)$topBat['fours'] . 'x4, ' . (int)$topBat['sixes'] . 'x6)') : '—',
    'top_bowl' => $topBowl ? ($topBowl['full_name'] . ' — ' . (int)$topBowl['wickets'] . ' wkts') : '—',
    'top5' => array_slice(array_map(static fn($r) => [
        'name' => (string)$r['full_name'],
        'runs' => (int)$r['runs'],
        'wkts' => (int)$r['wickets'],
        'pts' => (int)$r['points'],
    ], $scorecard), 0, 5),
];

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <div>
    <h2 class="fw-bold mb-1"><i class="fas fa-share-alt text-success me-2"></i>Shareable Match Card</h2>
    <div class="cp-muted">Download a crisp 1080×1080 PNG ready for WhatsApp, Instagram, or group chats.</div>
  </div>
  <div class="d-flex gap-2">
    <button class="btn btn-cp px-4" onclick="downloadCard()"><i class="fas fa-download me-1"></i> Download PNG</button>
    <button class="btn btn-outline-info" onclick="shareCard()"><i class="fab fa-whatsapp me-1"></i> Share</button>
    <a class="btn btn-outline-secondary" href="match_scoreboard.php?match_id=<?= (int)$matchId ?>">Back to Scoreboard</a>
  </div>
</div>

<div class="cp-card p-3 p-md-4 text-center">
  <canvas id="shareCanvas" width="1080" height="1080" style="max-width:540px;width:100%;height:auto;border-radius:18px;box-shadow:0 20px 60px rgba(0,0,0,0.55);"></canvas>
</div>

<script>
const cardData = <?= json_encode($payload, JSON_UNESCAPED_UNICODE) ?>;

function roundRect(ctx, x, y, w, h, r) {
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.arcTo(x + w, y, x + w, y + h, r);
  ctx.arcTo(x + w, y + h, x, y + h, r);
  ctx.arcTo(x, y + h, x, y, r);
  ctx.arcTo(x, y, x + w, y, r);
  ctx.closePath();
}

function drawCard() {
  const canvas = document.getElementById('shareCanvas');
  const ctx = canvas.getContext('2d');
  const W = canvas.width, H = canvas.height;

  // Stadium dark gradient background
  const bg = ctx.createLinearGradient(0, 0, W, H);
  bg.addColorStop(0, '#071116');
  bg.addColorStop(0.5, '#0c231c');
  bg.addColorStop(1, '#081219');
  ctx.fillStyle = bg;
  ctx.fillRect(0, 0, W, H);

  // Subtle green pitch glow
  const glow = ctx.createRadialGradient(W / 2, 220, 40, W / 2, 220, 560);
  glow.addColorStop(0, 'rgba(21,209,122,0.22)');
  glow.addColorStop(1, 'rgba(21,209,122,0)');
  ctx.fillStyle = glow;
  ctx.fillRect(0, 0, W, H);

  // Border frame
  ctx.strokeStyle = 'rgba(21,209,122,0.45)';
  ctx.lineWidth = 4;
  roundRect(ctx, 36, 36, W - 72, H - 72, 32);
  ctx.stroke();

  // Header badge
  ctx.fillStyle = '#15d17a';
  ctx.font = 'bold 26px system-ui, sans-serif';
  ctx.textAlign = 'center';
  ctx.fillText(cardData.app.toUpperCase() + ' · MATCH SUMMARY', W / 2, 110);

  // Match title
  ctx.fillStyle = '#ffffff';
  ctx.font = 'bold 52px system-ui, sans-serif';
  ctx.fillText(cardData.match_name, W / 2, 190, W - 140);

  ctx.fillStyle = '#9ec7b3';
  ctx.font = '26px system-ui, sans-serif';
  const meta = [cardData.tournament, cardData.date, cardData.venue].filter(Boolean).join(' • ');
  ctx.fillText(meta, W / 2, 232, W - 140);
  if (cardData.result) {
    ctx.fillStyle = '#4ade80';
    ctx.font = 'bold 28px system-ui, sans-serif';
    ctx.fillText(cardData.result, W / 2, 272, W - 140);
  }

  // Man of the Match Spotlight
  ctx.fillStyle = 'rgba(250, 204, 21, 0.12)';
  ctx.strokeStyle = 'rgba(250, 204, 21, 0.65)';
  ctx.lineWidth = 3;
  roundRect(ctx, 90, 290, W - 180, 170, 24);
  ctx.fill();
  ctx.stroke();

  ctx.fillStyle = '#facc15';
  ctx.font = 'bold 24px system-ui, sans-serif';
  ctx.fillText('★ MAN OF THE MATCH ★', W / 2, 345);
  ctx.fillStyle = '#ffffff';
  ctx.font = 'bold 50px system-ui, sans-serif';
  ctx.fillText(cardData.mom_name, W / 2, 405, W - 240);
  ctx.fillStyle = '#fde68a';
  ctx.font = 'bold 26px system-ui, sans-serif';
  ctx.fillText(`${cardData.mom_points} FANTASY POINTS`, W / 2, 444);

  // Top Bat & Bowl cards
  const boxY = 495;
  const boxW = (W - 210) / 2;
  [[90, 'TOP BATTER', cardData.top_bat, '#38bdf8'], [120 + boxW, 'TOP BOWLER', cardData.top_bowl, '#a78bfa']].forEach(([x, lbl, val, col]) => {
    ctx.fillStyle = 'rgba(255,255,255,0.05)';
    ctx.strokeStyle = 'rgba(255,255,255,0.14)';
    ctx.lineWidth = 2;
    roundRect(ctx, x, boxY, boxW, 120, 18);
    ctx.fill();
    ctx.stroke();
    ctx.textAlign = 'left';
    ctx.fillStyle = col;
    ctx.font = 'bold 20px system-ui, sans-serif';
    ctx.fillText(lbl, x + 26, boxY + 42);
    ctx.fillStyle = '#ffffff';
    ctx.font = 'bold 24px system-ui, sans-serif';
    ctx.fillText(val, x + 26, boxY + 84, boxW - 52);
  });

  // Top 5 Performers Table
  ctx.textAlign = 'left';
  ctx.fillStyle = '#15d17a';
  ctx.font = 'bold 24px system-ui, sans-serif';
  ctx.fillText('TOP PERFORMERS', 96, 675);

  let y = 710;
  cardData.top5.forEach((p, idx) => {
    ctx.fillStyle = idx % 2 === 0 ? 'rgba(255,255,255,0.05)' : 'rgba(255,255,255,0.02)';
    roundRect(ctx, 90, y, W - 180, 56, 12);
    ctx.fill();
    ctx.fillStyle = '#15d17a';
    ctx.font = 'bold 24px system-ui, sans-serif';
    ctx.textAlign = 'left';
    ctx.fillText(`#${idx + 1}`, 116, y + 36);
    ctx.fillStyle = '#ffffff';
    ctx.fillText(p.name, 180, y + 36, 420);
    ctx.fillStyle = '#9ec7b3';
    ctx.textAlign = 'right';
    ctx.fillText(`${p.runs}r · ${p.wkts}w`, 800, y + 36);
    ctx.fillStyle = '#facc15';
    ctx.fillText(`${p.pts} pts`, W - 116, y + 36);
    y += 66;
  });

  // Footer
  ctx.textAlign = 'center';
  ctx.fillStyle = '#6c8b7d';
  ctx.font = '20px system-ui, sans-serif';
  ctx.fillText('Generated by CricketPoints Live Scoring Platform', W / 2, H - 58);
}

function downloadCard() {
  const canvas = document.getElementById('shareCanvas');
  const link = document.createElement('a');
  link.download = `match-${<?= (int)$matchId ?>}-card.png`;
  link.href = canvas.toDataURL('image/png');
  link.click();
}

async function shareCard() {
  const canvas = document.getElementById('shareCanvas');
  if (navigator.share && canvas.toBlob) {
    canvas.toBlob(async (blob) => {
      if (!blob) return downloadCard();
      const file = new File([blob], 'match-card.png', { type: 'image/png' });
      try {
        await navigator.share({ title: cardData.match_name, files: [file] });
      } catch (e) {}
    });
  } else {
    downloadCard();
  }
}

drawCard();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
