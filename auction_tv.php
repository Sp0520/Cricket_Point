<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

$pdo = db();
$tid = (int)($_GET['tournament_id'] ?? 0);
$tRow = null;
if ($tid > 0) {
    $st = $pdo->prepare('SELECT id, tournament_name FROM tournaments WHERE id = :id LIMIT 1');
    $st->execute([':id' => $tid]);
    $tRow = $st->fetch() ?: null;
}

if (isset($_GET['json'])) {
    header('Content-Type: application/json; charset=utf-8');
    $budgets = [];
    $sold = [];
    $pending = [];
    if ($tid > 0) {
        try {
            $stB = $pdo->prepare('SELECT t.team_name, ab.starting_purse, ab.remaining_purse, ab.max_players FROM auction_budgets ab JOIN teams t ON t.id = ab.team_id WHERE ab.tournament_id = :tid ORDER BY ab.remaining_purse DESC');
            $stB->execute([':tid' => $tid]);
            $budgets = $stB->fetchAll() ?: [];

            $stS = $pdo->prepare("SELECT al.id AS lot_id, p.full_name, t.team_name, al.sold_price FROM auction_lots al JOIN players p ON p.id = al.player_id LEFT JOIN teams t ON t.id = al.sold_team_id WHERE al.tournament_id = :tid AND al.status = 'sold' ORDER BY al.updated_at DESC, al.id DESC LIMIT 12");
            $stS->execute([':tid' => $tid]);
            $sold = $stS->fetchAll() ?: [];

            $stP = $pdo->prepare("SELECT al.id AS lot_id, p.full_name, al.base_price FROM auction_lots al JOIN players p ON p.id = al.player_id WHERE al.tournament_id = :tid AND al.status = 'pending' ORDER BY al.id ASC LIMIT 12");
            $stP->execute([':tid' => $tid]);
            $pending = $stP->fetchAll() ?: [];
        } catch (Throwable $e) {}
    }
    echo json_encode(['budgets' => $budgets, 'sold' => $sold, 'pending' => $pending, 'ts' => date('H:i:s')]);
    exit;
}

require_once __DIR__ . '/header.php';
?>
<style>
  .tv-sold-flash {
    position: fixed;
    inset: 0;
    background: radial-gradient(circle at center, rgba(21,209,122,0.32), rgba(7,13,17,0.92));
    z-index: 2000;
    display: flex;
    align-items: center;
    justify-content: center;
    animation: tvFadeIn .25s ease;
  }
  .tv-sold-card {
    background: linear-gradient(145deg, #0d2219, #081318);
    border: 2px solid var(--cp-green);
    border-radius: 28px;
    padding: 40px 56px;
    text-align: center;
    box-shadow: 0 0 60px rgba(21,209,122,0.45);
    animation: tvPop .35s cubic-bezier(.16,1,.3,1);
  }
  @keyframes tvPop { from { transform: scale(0.75); opacity: 0; } to { transform: scale(1); opacity: 1; } }
  @keyframes tvFadeIn { from { opacity: 0; } to { opacity: 1; } }
  .tv-timer-ring {
    font-family: 'Outfit', sans-serif;
    font-size: 2rem;
    font-weight: 800;
    min-width: 72px;
    text-align: center;
  }
</style>

<!-- Dramatic SOLD! Broadcast Overlay -->
<div id="tvSoldOverlay" class="tv-sold-flash d-none" onclick="this.classList.add('d-none')">
  <div class="tv-sold-card">
    <div class="badge bg-success text-dark px-3 py-2 fs-6 mb-3"><i class="fas fa-gavel me-1"></i> SOLD!</div>
    <h1 class="display-4 fw-bold text-white mb-2" id="tvSoldName">Player Name</h1>
    <div class="fs-3 text-warning fw-bold mb-1" id="tvSoldPrice">0</div>
    <div class="fs-5 cp-muted" id="tvSoldTeam">Team Name</div>
  </div>
</div>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-broadcast-tower me-1"></i> Real-Time SSE Feed</div>
    <h2 class="fw-bold mb-0"><i class="fas fa-tv text-warning me-2"></i>Auction Live TV Board</h2>
    <div class="cp-muted"><?= $tRow ? h((string)$tRow['tournament_name']) : 'Read-only live spectator display' ?></div>
  </div>
  <div class="d-flex flex-wrap align-items-center gap-2">
    <div class="cp-card px-3 py-1 d-flex align-items-center gap-2">
      <div class="small cp-muted">Shot Clock</div>
      <div class="tv-timer-ring text-success" id="tvCountdown">30</div>
      <button type="button" class="btn btn-sm btn-outline-success py-0 px-2" onclick="resetCountdown()" title="Reset 30s"><i class="fas fa-redo"></i></button>
    </div>
    <button type="button" id="tvSoundBtn" class="btn btn-sm btn-outline-warning" onclick="toggleSound()">
      <i class="fas fa-volume-mute me-1"></i>Sound Off
    </button>
    <span class="badge bg-danger px-3 py-2" id="tvLiveBadge"><span class="cp-live-dot"></span><span id="tvConnMode">SSE</span> · <span id="tvTime">--:--:--</span></span>
  </div>
</div>

<!-- Live Active Lot Spotlight (synced from auction_room.php) -->
<div id="tvBlockCard" class="cp-card p-4 mb-4 d-none border border-warning border-opacity-50" style="background:linear-gradient(135deg, rgba(250,204,21,0.12), rgba(11,19,24,0.96));">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
    <div>
      <span class="badge bg-danger mb-2"><span class="cp-live-dot"></span>ON THE BLOCK NOW</span>
      <h2 class="fw-bold mb-1" id="tvBlockName">Player</h2>
      <div class="cp-muted">Base: <span id="tvBlockBase">0</span> · Leading: <strong class="text-success" id="tvBlockLeader">Waiting for bids</strong></div>
    </div>
    <div class="text-end">
      <div class="small cp-muted">Current Bid</div>
      <div class="display-5 fw-bold text-warning" id="tvBlockBid">0</div>
    </div>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-4">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold text-success mb-3"><i class="fas fa-wallet me-2"></i>Remaining Team Purses</h5>
      <div id="tvBudgets" class="vstack gap-3"><div class="cp-muted small">Loading...</div></div>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold text-warning mb-3"><i class="fas fa-gavel me-2"></i>Latest Sold Players</h5>
      <div id="tvSold" class="vstack gap-2"><div class="cp-muted small">Waiting for bids...</div></div>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold text-info mb-3"><i class="fas fa-hourglass-half me-2"></i>Up Next in Pool</h5>
      <div id="tvPending" class="vstack gap-2"><div class="cp-muted small">No pending lots</div></div>
    </div>
  </div>
</div>

<script>
const tvTid = <?= $tid ?>;
let lastSoldLotId = null;
let firstLoad = true;
let soundEnabled = false;
let countdownSec = 30;
let pollTimer = null;

function esc(s) { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; }

function playGavelChime() {
  if (!soundEnabled) return;
  try {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    const ctx = new AudioCtx();
    [523.25, 659.25, 783.99].forEach((freq, i) => {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = 'triangle';
      osc.frequency.value = freq;
      gain.gain.setValueAtTime(0.001, ctx.currentTime + i * 0.12);
      gain.gain.exponentialRampToValueAtTime(0.18, ctx.currentTime + i * 0.12 + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + i * 0.12 + 0.35);
      osc.connect(gain); gain.connect(ctx.destination);
      osc.start(ctx.currentTime + i * 0.12);
      osc.stop(ctx.currentTime + i * 0.12 + 0.38);
    });
  } catch (e) {}
}

function toggleSound() {
  soundEnabled = !soundEnabled;
  const btn = document.getElementById('tvSoundBtn');
  btn.innerHTML = soundEnabled
    ? '<i class="fas fa-volume-up me-1"></i>Sound On'
    : '<i class="fas fa-volume-mute me-1"></i>Sound Off';
  btn.className = soundEnabled ? 'btn btn-sm btn-warning text-dark' : 'btn btn-sm btn-outline-warning';
  if (soundEnabled) playGavelChime();
}

function resetCountdown(sec = 30) {
  countdownSec = sec;
  updateCountdownUi();
}
function updateCountdownUi() {
  const el = document.getElementById('tvCountdown');
  if (!el) return;
  el.textContent = String(countdownSec).padStart(2, '0');
  el.className = 'tv-timer-ring ' + (countdownSec <= 5 ? 'text-danger' : (countdownSec <= 12 ? 'text-warning' : 'text-success'));
}
setInterval(() => {
  if (countdownSec > 0) { countdownSec--; updateCountdownUi(); }
}, 1000);

function flashSold(player) {
  document.getElementById('tvSoldName').textContent = player.full_name || 'Player';
  document.getElementById('tvSoldPrice').textContent = Number(player.sold_price || 0).toLocaleString() + ' pts';
  document.getElementById('tvSoldTeam').textContent = 'Sold to ' + (player.team_name || 'Team');
  const overlay = document.getElementById('tvSoldOverlay');
  overlay.classList.remove('d-none');
  playGavelChime();
  resetCountdown(30);
  setTimeout(() => overlay.classList.add('d-none'), 4200);
}

function renderData(d) {
  document.getElementById('tvTime').textContent = d.ts || '';
  const bEl = document.getElementById('tvBudgets');
  bEl.innerHTML = (d.budgets || []).length
    ? d.budgets.map(b => {
        const pct = Math.max(0, Math.min(100, Math.round((Number(b.remaining_purse) / Math.max(1, Number(b.starting_purse))) * 100)));
        return `<div><div class="d-flex justify-content-between mb-1"><strong>${esc(b.team_name)}</strong><span class="text-success fw-bold">${Number(b.remaining_purse).toLocaleString()}</span></div><div class="progress" style="height:8px;background:rgba(255,255,255,0.08);"><div class="progress-bar bg-success" style="width:${pct}%"></div></div></div>`;
      }).join('')
    : '<div class="cp-muted small">No team budgets configured yet.</div>';

  const soldList = d.sold || [];
  if (soldList.length > 0) {
    const newestId = soldList[0].lot_id ?? soldList[0].full_name;
    if (!firstLoad && newestId !== lastSoldLotId) {
      flashSold(soldList[0]);
    }
    lastSoldLotId = newestId;
  }
  firstLoad = false;

  const ls = d.live_state || null;
  const blockCard = document.getElementById('tvBlockCard');
  if (blockCard) {
    if (ls && ls.active_lot_id) {
      blockCard.classList.remove('d-none');
      document.getElementById('tvBlockName').textContent = ls.active_player_name || 'Active Lot';
      document.getElementById('tvBlockBase').textContent = Number(ls.active_base_price || 0).toLocaleString();
      document.getElementById('tvBlockLeader').textContent = ls.leading_team_name || 'No bids yet';
      document.getElementById('tvBlockBid').textContent = Number(ls.current_bid || 0).toLocaleString();
      if (typeof ls.timer_remaining_sec === 'number' && ls.timer_remaining_sec <= 60) {
        resetCountdown(Math.max(0, ls.timer_remaining_sec));
      }
    } else {
      blockCard.classList.add('d-none');
    }
  }

  const sEl = document.getElementById('tvSold');
  sEl.innerHTML = soldList.length
    ? soldList.map(s => `<div class="p-2 px-3 rounded-3 border border-success border-opacity-50 bg-success bg-opacity-10 d-flex justify-content-between align-items-center"><div><div class="fw-bold">${esc(s.full_name)}</div><div class="small cp-muted">${esc(s.team_name)}</div></div><span class="badge bg-success fs-6">${Number(s.sold_price).toLocaleString()}</span></div>`).join('')
    : '<div class="cp-muted small">No players sold yet.</div>';

  const pEl = document.getElementById('tvPending');
  pEl.innerHTML = (d.pending || []).length
    ? d.pending.map(p => `<div class="p-2 px-3 rounded-3 border border-secondary border-opacity-50 d-flex justify-content-between"><span>${esc(p.full_name)}</span><span class="small text-info">Base ${Number(p.base_price).toLocaleString()}</span></div>`).join('')
    : '<div class="cp-muted small">All lots processed!</div>';
}

function pollFallback() {
  if (!tvTid) return;
  fetch(`auction_tv.php?tournament_id=${tvTid}&json=1`)
    .then(r => r.json())
    .then(d => renderData(d))
    .catch(() => {});
}

if (tvTid > 0) {
  if (window.EventSource) {
    const es = new EventSource(`api/auction_stream.php?tournament_id=${tvTid}`);
    es.addEventListener('update', (ev) => {
      try {
        document.getElementById('tvConnMode').textContent = 'LIVE SSE';
        renderData(JSON.parse(ev.data));
      } catch (e) {}
    });
    es.onerror = () => {
      document.getElementById('tvConnMode').textContent = 'POLL';
      if (!pollTimer) {
        pollFallback();
        pollTimer = setInterval(pollFallback, 4000);
      }
    };
  } else {
    document.getElementById('tvConnMode').textContent = 'POLL';
    pollFallback();
    pollTimer = setInterval(pollFallback, 4000);
  }
}
</script>
<?php require_once __DIR__ . '/footer.php'; ?>
