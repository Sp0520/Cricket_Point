<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';

require_admin_or_organizer();

$pdo = db();
$u = current_user();
$isAdmin = is_admin_user();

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
                    // Also add straight into tournament_squads!
                    $pdo->prepare('INSERT IGNORE INTO tournament_squads (tournament_id, team_id, player_id, role) VALUES (:tid, :team, :pid, \'All-rounder\')')
                        ->execute([':tid' => $postTid, ':team' => $teamId, ':pid' => (int)$lot['player_id']]);
                    $pdo->commit();
                    $msg = 'Player SOLD and automatically added to tournament squad!';
                } elseif ($act === 'mark_unsold') {
                    $lotId = (int)($_POST['lot_id'] ?? 0);
                    $pdo->prepare('UPDATE auction_lots SET status = \'unsold\', sold_team_id = NULL, sold_price = NULL WHERE id = :id AND tournament_id = :tid')
                        ->execute([':id' => $lotId, ':tid' => $postTid]);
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
if ($tid > 0) {
    try {
        $st = $pdo->prepare('SELECT ab.*, t.team_name FROM auction_budgets ab JOIN teams t ON t.id = ab.team_id WHERE ab.tournament_id = :tid ORDER BY t.team_name ASC');
        $st->execute([':tid' => $tid]);
        $budgets = $st->fetchAll() ?: [];

        $stL = $pdo->prepare('SELECT al.*, p.full_name, t.team_name AS sold_team_name FROM auction_lots al JOIN players p ON p.id = al.player_id LEFT JOIN teams t ON t.id = al.sold_team_id WHERE al.tournament_id = :tid ORDER BY FIELD(al.status, \'pending\', \'sold\', \'unsold\'), al.id ASC');
        $stL->execute([':tid' => $tid]);
        $lots = $stL->fetchAll() ?: [];
    } catch (Throwable $e) {
        $err = 'Run run_migration.php to enable Auction Room tables.';
    }
}

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-broadcast-tower me-1"></i> SSE-Synced Auction Console</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-gavel text-warning me-2"></i>Player Auction Room</h2>
    <div class="cp-muted">Live team purse budgets, base prices, bidding, and auto-squad assignment. Changes stream instantaneously to the TV Board.</div>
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
      <thead><tr><th>Player</th><th>Base</th><th>Status</th><th>Winning Team / Bid</th><th class="text-end">Action</th></tr></thead>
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
                  <select name="sold_team_id" class="form-select form-select-sm" style="width:150px;">
                    <?php foreach ($budgets as $b): ?><option value="<?= (int)$b['team_id'] ?>"><?= h((string)$b['team_name']) ?></option><?php endforeach; ?>
                  </select>
                  <input type="number" name="sold_price" class="form-control form-control-sm" style="width:95px;" value="<?= (int)$l['base_price'] ?>" min="0">
                  <button type="submit" name="action" value="mark_sold" class="btn btn-sm btn-success">SOLD</button>
                  <button type="submit" name="action" value="mark_unsold" class="btn btn-sm btn-outline-danger">Pass</button>
                </form>
              <?php endif; ?>
            </td>
            <td class="text-end cp-muted small">#<?= (int)$l['id'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
