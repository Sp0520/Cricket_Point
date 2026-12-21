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

            $stS = $pdo->prepare("SELECT p.full_name, t.team_name, al.sold_price FROM auction_lots al JOIN players p ON p.id = al.player_id LEFT JOIN teams t ON t.id = al.sold_team_id WHERE al.tournament_id = :tid AND al.status = 'sold' ORDER BY al.updated_at DESC LIMIT 12");
            $stS->execute([':tid' => $tid]);
            $sold = $stS->fetchAll() ?: [];

            $stP = $pdo->prepare("SELECT p.full_name, al.base_price FROM auction_lots al JOIN players p ON p.id = al.player_id WHERE al.tournament_id = :tid AND al.status = 'pending' ORDER BY al.id ASC LIMIT 12");
            $stP->execute([':tid' => $tid]);
            $pending = $stP->fetchAll() ?: [];
        } catch (Throwable $e) {}
    }
    echo json_encode(['budgets' => $budgets, 'sold' => $sold, 'pending' => $pending, 'ts' => date('H:i:s')]);
    exit;
}

require_once __DIR__ . '/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h2 class="fw-bold mb-0"><i class="fas fa-tv text-warning me-2"></i>Auction Live TV Board</h2>
    <div class="cp-muted"><?= $tRow ? h((string)$tRow['tournament_name']) : 'Read-only live spectator display (auto-refreshes every 3s)' ?></div>
  </div>
  <span class="badge bg-danger px-3 py-2"><i class="fas fa-circle me-1"></i> LIVE · <span id="tvTime">--:--:--</span></span>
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
function esc(s) { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; }
function refreshTv() {
  if (!tvTid) return;
  fetch(`auction_tv.php?tournament_id=${tvTid}&json=1`)
    .then(r => r.json())
    .then(d => {
      document.getElementById('tvTime').textContent = d.ts || '';
      const bEl = document.getElementById('tvBudgets');
      bEl.innerHTML = (d.budgets || []).length
        ? d.budgets.map(b => {
            const pct = Math.max(0, Math.min(100, Math.round((Number(b.remaining_purse) / Math.max(1, Number(b.starting_purse))) * 100)));
            return `<div><div class="d-flex justify-content-between mb-1"><strong>${esc(b.team_name)}</strong><span class="text-success fw-bold">${Number(b.remaining_purse).toLocaleString()}</span></div><div class="progress" style="height:8px;background:rgba(255,255,255,0.08);"><div class="progress-bar bg-success" style="width:${pct}%"></div></div></div>`;
          }).join('')
        : '<div class="cp-muted small">No team budgets configured yet.</div>';

      const sEl = document.getElementById('tvSold');
      sEl.innerHTML = (d.sold || []).length
        ? d.sold.map(s => `<div class="p-2 rounded border border-success border-opacity-50 bg-success bg-opacity-10 d-flex justify-content-between align-items-center"><div><div class="fw-bold">${esc(s.full_name)}</div><div class="small cp-muted">${esc(s.team_name)}</div></div><span class="badge bg-success fs-6">${Number(s.sold_price).toLocaleString()}</span></div>`).join('')
        : '<div class="cp-muted small">No players sold yet.</div>';

      const pEl = document.getElementById('tvPending');
      pEl.innerHTML = (d.pending || []).length
        ? d.pending.map(p => `<div class="p-2 rounded border border-secondary d-flex justify-content-between"><span>${esc(p.full_name)}</span><span class="small text-info">Base ${Number(p.base_price).toLocaleString()}</span></div>`).join('')
        : '<div class="cp-muted small">All lots processed!</div>';
    })
    .catch(() => {});
}
refreshTv();
setInterval(refreshTv, 3000);
</script>
<?php require_once __DIR__ . '/footer.php'; ?>
