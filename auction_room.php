<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';

require_admin_or_organizer();

$pdo = db();
$u = current_user();
$isAdmin = is_admin_user();

// Auto-ensure live auction state table exists
try {
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS auction_live_state (
          tournament_id INT UNSIGNED NOT NULL,
          active_lot_id INT UNSIGNED NULL,
          current_bid INT NOT NULL DEFAULT 0,
          leading_team_id INT UNSIGNED NULL,
          timer_ends_at DATETIME NULL,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (tournament_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ');
} catch (Throwable $e) {}

$tournaments = $isAdmin
    ? ($pdo->query('SELECT id, tournament_name FROM tournaments ORDER BY start_date DESC, id DESC')->fetchAll() ?: [])
    : (static function (PDO $pdo, int $oid): array {
        $st = $pdo->prepare('SELECT id, tournament_name FROM tournaments WHERE owner_user_id = :oid ORDER BY start_date DESC, id DESC');
        $st->execute([':oid' => $oid]);
        return $st->fetchAll() ?: [];
    })($pdo, (int)($u['id'] ?? 0));

$teams = $pdo->query('SELECT id, team_name FROM teams ORDER BY team_name ASC')->fetchAll() ?: [];
$players = $pdo->query('SELECT id, full_name FROM players ORDER BY full_name ASC')->fetchAll() ?: [];
$tid = isset($_GET['tournament_id']) ? (int)$_GET['tournament_id'] : (count($tournaments) ? (int)$tournaments[0]['id'] : 0);

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        $err = 'Invalid CSRF token.';
    } else {
        $postTid = (int)($_POST['tournament_id'] ?? 0);
        $allowedTids = array_map(static fn($t) => (int)$t['id'], $tournaments);
        if (!in_array($postTid, $allowedTids, true)) {
            $err = 'Access Denied.';
        } else {
            $act = (string)($_POST['action'] ?? '');
            try {
                if ($act === 'set_purse') {
                    $teamId = (int)($_POST['team_id'] ?? 0);
                    $purse = max(100, (int)($_POST['starting_purse'] ?? 10000));
                    $maxP = max(1, (int)($_POST['max_players'] ?? 15));
                    $pdo->prepare('
                        INSERT INTO auction_budgets (tournament_id, team_id, starting_purse, remaining_purse, max_players)
                        VALUES (:tid, :team, :purse, :rem, :mp)
                        ON DUPLICATE KEY UPDATE starting_purse = VALUES(starting_purse), remaining_purse = VALUES(remaining_purse), max_players = VALUES(max_players)
                    ')->execute([':tid' => $postTid, ':team' => $teamId, ':purse' => $purse, ':rem' => $purse, ':mp' => $maxP]);
                    $msg = 'Team purse updated!';
                } elseif ($act === 'add_lot') {
                    $playerId = (int)($_POST['player_id'] ?? 0);
                    $base = max(0, (int)($_POST['base_price'] ?? 500));
                    $pdo->prepare('
                        INSERT INTO auction_lots (tournament_id, player_id, base_price, status)
                        VALUES (:tid, :pid, :bp, \'pending\')
                        ON DUPLICATE KEY UPDATE base_price = VALUES(base_price)
                    ')->execute([':tid' => $postTid, ':pid' => $playerId, ':bp' => $base]);
                    $msg = 'Player added to auction pool!';
                } elseif ($act === 'put_on_block') {
                    $lotId = (int)($_POST['lot_id'] ?? 0);
                    $stL = $pdo->prepare('SELECT base_price FROM auction_lots WHERE id = :id AND tournament_id = :tid LIMIT 1');
                    $stL->execute([':id' => $lotId, ':tid' => $postTid]);
                    $base = (int)($stL->fetchColumn() ?: 0);
                    $endsAt = date('Y-m-d H:i:s', time() + 30);
                    $pdo->prepare('
                        INSERT INTO auction_live_state (tournament_id, active_lot_id, current_bid, leading_team_id, timer_ends_at)
                        VALUES (:tid, :lid, :bid, NULL, :ends)
                        ON DUPLICATE KEY UPDATE active_lot_id = VALUES(active_lot_id), current_bid = VALUES(current_bid), leading_team_id = NULL, timer_ends_at = VALUES(timer_ends_at)
                    ')->execute([':tid' => $postTid, ':lid' => $lotId, ':bid' => $base, ':ends' => $endsAt]);
                    $msg = 'Lot is LIVE on the TV block with a 30s shot clock!';
                } elseif ($act === 'place_bid') {
                    $inc = (int)($_POST['increment'] ?? 0);
                    $teamId = (int)($_POST['leading_team_id'] ?? 0);
                    $stLs = $pdo->prepare('SELECT * FROM auction_live_state WHERE tournament_id = :tid LIMIT 1');
                    $stLs->execute([':tid' => $postTid]);
                    $ls = $stLs->fetch();
                    if (!$ls || empty($ls['active_lot_id'])) {
                        throw new RuntimeException('Put a lot on the block first.');
                    }
                    $newBid = max(0, (int)$ls['current_bid'] + $inc);
                    if ($teamId > 0) {
                        $bSt = $pdo->prepare('SELECT remaining_purse FROM auction_budgets WHERE tournament_id = :tid AND team_id = :team LIMIT 1');
                        $bSt->execute([':tid' => $postTid, ':team' => $teamId]);
                        $rem = $bSt->fetchColumn();
                        if ($rem !== false && (int)$rem < $newBid) {
                            throw new RuntimeException('Leading team does not have enough remaining purse!');
                        }
                    }
                    $endsAt = date('Y-m-d H:i:s', time() + 30);
                    $pdo->prepare('UPDATE auction_live_state SET current_bid = :bid, leading_team_id = :team, timer_ends_at = :ends WHERE tournament_id = :tid')
                        ->execute([':bid' => $newBid, ':team' => $teamId > 0 ? $teamId : $ls['leading_team_id'], ':ends' => $endsAt, ':tid' => $postTid]);
                    $msg = 'Bid updated to ' . number_format($newBid) . ' — synced live to TV!';
                } elseif ($act === 'mark_sold') {
                    $lotId = (int)($_POST['lot_id'] ?? 0);
                    $teamId = (int)($_POST['sold_team_id'] ?? 0);
                    $price = max(0, (int)($_POST['sold_price'] ?? 0));
                    $pdo->beginTransaction();
                    $lotSt = $pdo->prepare('SELECT * FROM auction_lots WHERE id = :id AND tournament_id = :tid LIMIT 1');
                    $lotSt->execute([':id' => $lotId, ':tid' => $postTid]);
                    $lot = $lotSt->fetch();
                    $bSt = $pdo->prepare('SELECT * FROM auction_budgets WHERE tournament_id = :tid AND team_id = :team LIMIT 1');
                    $bSt->execute([':tid' => $postTid, ':team' => $teamId]);
                    $budget = $bSt->fetch();
                    if (!$lot || !$budget) {
                        throw new RuntimeException('Lot or team budget missing.');
                    }
                    if ((int)$budget['remaining_purse'] < $price) {
                        throw new RuntimeException('Insufficient team purse!');
                    }
                    $pdo->prepare('UPDATE auction_lots SET status = \'sold\', sold_team_id = :team, sold_price = :price WHERE id = :id')
                        ->execute([':team' => $teamId, ':price' => $price, ':id' => $lotId]);
                    $pdo->prepare('UPDATE auction_budgets SET remaining_purse = remaining_purse - :price WHERE id = :id')
                        ->execute([':price' => $price, ':id' => (int)$budget['id']]);
                    $pdo->prepare('INSERT IGNORE INTO tournament_squads (tournament_id, team_id, player_id, role) VALUES (:tid, :team, :pid, \'All-rounder\')')
                        ->execute([':tid' => $postTid, ':team' => $teamId, ':pid' => (int)$lot['player_id']]);
                    $pdo->prepare('UPDATE auction_live_state SET active_lot_id = NULL, current_bid = 0, leading_team_id = NULL, timer_ends_at = NULL WHERE tournament_id = :tid AND active_lot_id = :lid')
                        ->execute([':tid' => $postTid, ':lid' => $lotId]);
                    $pdo->commit();
                    $msg = 'Player SOLD and automatically added to tournament squad!';
                } elseif ($act === 'mark_unsold') {
                    $lotId = (int)($_POST['lot_id'] ?? 0);
                    $pdo->prepare('UPDATE auction_lots SET status = \'unsold\', sold_team_id = NULL, sold_price = NULL WHERE id = :id AND tournament_id = :tid')
                        ->execute([':id' => $lotId, ':tid' => $postTid]);
                    $pdo->prepare('UPDATE auction_live_state SET active_lot_id = NULL, current_bid = 0, leading_team_id = NULL, timer_ends_at = NULL WHERE tournament_id = :tid AND active_lot_id = :lid')
                        ->execute([':tid' => $postTid, ':lid' => $lotId]);
                    $msg = 'Marked as UNSOLD.';
                }
                $tid = $postTid;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $err = $e->getMessage();
            }
        }
    }
}

$budgets = [];
$lots = [];
$liveState = null;
if ($tid > 0) {
    try {
        $st = $pdo->prepare('SELECT ab.*, t.team_name FROM auction_budgets ab JOIN teams t ON t.id = ab.team_id WHERE ab.tournament_id = :tid ORDER BY t.team_name ASC');
        $st->execute([':tid' => $tid]);
        $budgets = $st->fetchAll() ?: [];

        $stL = $pdo->prepare('SELECT al.*, p.full_name, t.team_name AS sold_team_name FROM auction_lots al JOIN players p ON p.id = al.player_id LEFT JOIN teams t ON t.id = al.sold_team_id WHERE al.tournament_id = :tid ORDER BY FIELD(al.status, \'pending\', \'sold\', \'unsold\'), al.id ASC');
        $stL->execute([':tid' => $tid]);
        $lots = $stL->fetchAll() ?: [];

        $stLs = $pdo->prepare('
            SELECT als.*, p.full_name AS active_player_name, t.team_name AS leading_team_name
            FROM auction_live_state als
            LEFT JOIN auction_lots al ON al.id = als.active_lot_id
            LEFT JOIN players p ON p.id = al.player_id
            LEFT JOIN teams t ON t.id = als.leading_team_id
            WHERE als.tournament_id = :tid LIMIT 1
        ');
        $stLs->execute([':tid' => $tid]);
        $liveState = $stLs->fetch() ?: null;
    } catch (Throwable $e) {
        $err = 'Run run_migration.php to enable Auction Room tables.';
    }
}

$cpPageTitle = 'Player Auction Room — ' . APP_NAME;
require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-broadcast-tower me-1"></i> SSE-Synced Auction Console</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-gavel text-warning me-2"></i>Player Auction Room</h2>
    <div class="cp-muted">Put lots on the block, fire quick bids, reset the shot clock &amp; broadcast live to the TV Board.</div>
  </div>
  <div class="d-flex gap-2 align-items-center">
    <form method="get">
      <select name="tournament_id" class="form-select" onchange="this.form.submit()">
        <?php foreach ($tournaments as $t): ?>
          <option value="<?= (int)$t['id'] ?>" <?= $tid === (int)$t['id'] ? 'selected' : '' ?>><?= h((string)$t['tournament_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <?php if ($tid > 0): ?>
      <a class="btn btn-outline-warning" href="auction_tv.php?tournament_id=<?= $tid ?>" target="_blank"><i class="fas fa-tv me-1"></i>TV Board</a>
    <?php endif; ?>
  </div>
</div>

<?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>

<?php if ($liveState && !empty($liveState['active_lot_id'])): ?>
  <div class="cp-card p-4 mb-4 border border-warning border-opacity-50" style="background:linear-gradient(135deg, rgba(250,204,21,0.08), rgba(11,19,24,0.96));">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
      <div>
        <span class="badge bg-danger mb-2"><span class="cp-live-dot"></span>ON THE BLOCK NOW</span>
        <h3 class="fw-bold mb-0"><?= h((string)($liveState['active_player_name'] ?? 'Active Lot')) ?></h3>
        <div class="cp-muted small">
          Leading Team: <strong class="text-success"><?= h((string)($liveState['leading_team_name'] ?? 'No bids yet')) ?></strong>
        </div>
      </div>
      <div class="text-end">
        <div class="small cp-muted">Current Bid</div>
        <div class="display-6 fw-bold text-warning"><?= number_format((int)$liveState['current_bid']) ?></div>
      </div>
    </div>
    <hr class="border-secondary my-3">
    <form method="post" class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
      <?= csrf_field() ?>
      <input type="hidden" name="tournament_id" value="<?= $tid ?>">
      <input type="hidden" name="action" value="place_bid">
      <div class="d-flex flex-wrap gap-2 align-items-center">
        <select name="leading_team_id" class="form-select form-select-sm" style="width:190px;" required>
          <?php foreach ($budgets as $b): ?>
            <option value="<?= (int)$b['team_id'] ?>" <?= (int)($liveState['leading_team_id'] ?? 0) === (int)$b['team_id'] ? 'selected' : '' ?>>
              <?= h((string)$b['team_name']) ?> (<?= number_format((int)$b['remaining_purse']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
        <button type="submit" name="increment" value="100" class="btn btn-sm btn-outline-warning">+100</button>
        <button type="submit" name="increment" value="500" class="btn btn-sm btn-outline-warning">+500</button>
        <button type="submit" name="increment" value="1000" class="btn btn-sm btn-warning text-dark">+1,000</button>
        <button type="submit" name="increment" value="0" class="btn btn-sm btn-outline-info"><i class="fas fa-redo me-1"></i>Reset Clock</button>
      </div>
      <div class="d-flex gap-2">
        <?php if (!empty($liveState['leading_team_id'])): ?>
          <button type="submit" name="action" value="mark_sold" formnovalidate onclick="this.form.insertAdjacentHTML('beforeend','<input type=hidden name=lot_id value=<?= (int)$liveState['active_lot_id'] ?>><input type=hidden name=sold_team_id value=<?= (int)$liveState['leading_team_id'] ?>><input type=hidden name=sold_price value=<?= (int)$liveState['current_bid'] ?>>');" class="btn btn-sm btn-cp px-3"><i class="fas fa-gavel me-1"></i>HAMMER SOLD!</button>
        <?php endif; ?>
      </div>
    </form>
  </div>
<?php endif; ?>

<div class="row g-3 mb-4">
  <div class="col-lg-6">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3">Team Purse Budgets</h5>
      <form method="post" class="row g-2 mb-3 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="set_purse">
        <input type="hidden" name="tournament_id" value="<?= $tid ?>">
        <div class="col-5">
          <select name="team_id" class="form-select form-select-sm" required>
            <?php foreach ($teams as $tm): ?><option value="<?= (int)$tm['id'] ?>"><?= h((string)$tm['team_name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="col-3"><input type="number" name="starting_purse" class="form-control form-control-sm" value="10000" placeholder="Purse"></div>
        <div class="col-2"><input type="number" name="max_players" class="form-control form-control-sm" value="15" placeholder="Max"></div>
        <div class="col-2 d-grid"><button type="submit" class="btn btn-sm btn-cp">Set</button></div>
      </form>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>Team</th><th class="text-end">Start</th><th class="text-end">Remaining</th></tr></thead>
          <tbody>
            <?php foreach ($budgets as $b): ?>
              <tr>
                <td class="fw-semibold"><?= h((string)$b['team_name']) ?></td>
                <td class="text-end cp-muted"><?= number_format((int)$b['starting_purse']) ?></td>
                <td class="text-end fw-bold text-success"><?= number_format((int)$b['remaining_purse']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3">Add Player to Auction Pool</h5>
      <form method="post" class="row g-2 align-items-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_lot">
        <input type="hidden" name="tournament_id" value="<?= $tid ?>">
        <div class="col-6">
          <label class="form-label small cp-muted">Player</label>
          <select name="player_id" class="form-select form-select-sm" required>
            <?php foreach ($players as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h((string)$p['full_name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="col-3">
          <label class="form-label small cp-muted">Base Price</label>
          <input type="number" name="base_price" class="form-control form-control-sm" value="500" min="0">
        </div>
        <div class="col-3 d-grid"><button type="submit" class="btn btn-sm btn-cp">Add Lot</button></div>
      </form>
    </div>
  </div>
</div>

<div class="cp-card p-4">
  <h5 class="fw-bold mb-3">Auction Lots</h5>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead><tr><th>Player</th><th>Base</th><th>Status</th><th>Winning Team / Bid</th><th class="text-end">TV Control</th></tr></thead>
      <tbody>
        <?php if (!$lots): ?><tr><td colspan="5" class="cp-muted py-4 text-center">No players in the auction pool yet.</td></tr><?php endif; ?>
        <?php foreach ($lots as $l): ?>
          <tr>
            <td class="fw-bold"><?= h((string)$l['full_name']) ?></td>
            <td><?= number_format((int)$l['base_price']) ?></td>
            <td>
              <span class="badge bg-<?= $l['status'] === 'sold' ? 'success' : ($l['status'] === 'unsold' ? 'danger' : 'warning text-dark') ?> text-uppercase">
                <?= h((string)$l['status']) ?>
              </span>
            </td>
            <td>
              <?php if ($l['status'] === 'sold'): ?>
                <strong class="text-success"><?= h((string)$l['sold_team_name']) ?></strong> · <?= number_format((int)$l['sold_price']) ?>
              <?php else: ?>
                <form method="post" class="d-flex gap-1 align-items-center">
                  <?= csrf_field() ?>
                  <input type="hidden" name="tournament_id" value="<?= $tid ?>">
                  <input type="hidden" name="lot_id" value="<?= (int)$l['id'] ?>">
                  <select name="sold_team_id" class="form-select form-select-sm" style="width:145px;">
                    <?php foreach ($budgets as $b): ?><option value="<?= (int)$b['team_id'] ?>"><?= h((string)$b['team_name']) ?></option><?php endforeach; ?>
                  </select>
                  <input type="number" name="sold_price" class="form-control form-control-sm" style="width:90px;" value="<?= (int)$l['base_price'] ?>" min="0">
                  <button type="submit" name="action" value="mark_sold" class="btn btn-sm btn-success">SOLD</button>
                  <button type="submit" name="action" value="mark_unsold" class="btn btn-sm btn-outline-danger">Pass</button>
                </form>
              <?php endif; ?>
            </td>
            <td class="text-end">
              <?php if ($l['status'] !== 'sold'): ?>
                <form method="post" class="d-inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="tournament_id" value="<?= $tid ?>">
                  <input type="hidden" name="lot_id" value="<?= (int)$l['id'] ?>">
                  <button type="submit" name="action" value="put_on_block" class="btn btn-sm btn-outline-warning text-nowrap">
                    <i class="fas fa-tv me-1"></i>On Block
                  </button>
                </form>
              <?php else: ?>
                <span class="cp-muted small">#<?= (int)$l['id'] ?></span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
