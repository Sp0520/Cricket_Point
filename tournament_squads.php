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

$selectedTid = isset($_GET['tournament_id']) ? (int)$_GET['tournament_id'] : (count($tournaments) ? (int)$tournaments[0]['id'] : 0);
$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        $err = 'Invalid CSRF token.';
    } else {
        $tid = (int)($_POST['tournament_id'] ?? 0);
        $allowedTids = array_map(static fn($t) => (int)$t['id'], $tournaments);
        if (!in_array($tid, $allowedTids, true)) {
            $err = 'Access Denied for this tournament.';
        } else {
            $act = (string)($_POST['action'] ?? '');
            try {
                if ($act === 'add') {
                    $teamId = (int)($_POST['team_id'] ?? 0);
                    $playerId = (int)($_POST['player_id'] ?? 0);
                    $role = (string)($_POST['role'] ?? 'Batsman');
                    $jersey = $_POST['jersey_number'] !== '' ? (int)$_POST['jersey_number'] : null;
                    if (!in_array($role, ['Batsman','Bowler','All-rounder','Wicketkeeper'], true)) $role = 'Batsman';
                    $st = $pdo->prepare('
                        INSERT INTO tournament_squads (tournament_id, team_id, player_id, role, jersey_number)
                        VALUES (:tid, :team, :pid, :role, :j)
                        ON DUPLICATE KEY UPDATE role = VALUES(role), jersey_number = VALUES(jersey_number)
                    ');
                    $st->execute([':tid' => $tid, ':team' => $teamId, ':pid' => $playerId, ':role' => $role, ':j' => $jersey]);
                    $msg = 'Player assigned to tournament squad!';
                } elseif ($act === 'remove') {
                    $teamId = (int)($_POST['team_id'] ?? 0);
                    $playerId = (int)($_POST['player_id'] ?? 0);
                    $pdo->prepare('DELETE FROM tournament_squads WHERE tournament_id = :tid AND team_id = :team AND player_id = :pid')
                        ->execute([':tid' => $tid, ':team' => $teamId, ':pid' => $playerId]);
                    $msg = 'Player removed from squad.';
                }
                $selectedTid = $tid;
            } catch (Throwable $e) {
                $err = 'Squad update failed (ensure latest DB migration ran): ' . $e->getMessage();
            }
        }
    }
}

$squadRows = [];
if ($selectedTid > 0) {
    try {
        $st = $pdo->prepare('
            SELECT ts.*, tm.team_name, p.full_name
            FROM tournament_squads ts
            JOIN teams tm ON tm.id = ts.team_id
            JOIN players p ON p.id = ts.player_id
            WHERE ts.tournament_id = :tid
            ORDER BY tm.team_name ASC, p.full_name ASC
        ');
        $st->execute([':tid' => $selectedTid]);
        $squadRows = $st->fetchAll() ?: [];
    } catch (Throwable $e) {
        $err = 'Run run_migration.php to create tournament_squads table.';
    }
}

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-people-group me-1"></i> Roster Management</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-users text-success me-2"></i>Tournament Squads</h2>
    <div class="cp-muted">Assign players to different teams per tournament without global lock-in.</div>
  </div>
  <div class="d-flex gap-2">
    <form method="get">
      <select name="tournament_id" class="form-select" onchange="this.form.submit()">
        <?php foreach ($tournaments as $t): ?>
          <option value="<?= (int)$t['id'] ?>" <?= $selectedTid === (int)$t['id'] ? 'selected' : '' ?>><?= h((string)$t['tournament_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <?php if ($selectedTid > 0): ?>
      <a href="export.php?type=squads&tournament_id=<?= $selectedTid ?>" class="btn btn-outline-light"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
    <?php endif; ?>
  </div>
</div>

<?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>

<div class="cp-card p-4 mb-4">
  <form method="post" class="row g-2 align-items-end">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <input type="hidden" name="tournament_id" value="<?= $selectedTid ?>">
    <div class="col-md-3">
      <label class="form-label small cp-muted">Team</label>
      <select name="team_id" class="form-select form-select-sm" required>
        <?php foreach ($teams as $tm): ?>
          <option value="<?= (int)$tm['id'] ?>"><?= h((string)$tm['team_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <label class="form-label small cp-muted">Player</label>
      <select name="player_id" class="form-select form-select-sm" required>
        <?php foreach ($players as $p): ?>
          <option value="<?= (int)$p['id'] ?>"><?= h((string)$p['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-2">
      <label class="form-label small cp-muted">Role</label>
      <select name="role" class="form-select form-select-sm">
        <option>Batsman</option><option>Bowler</option><option>All-rounder</option><option>Wicketkeeper</option>
      </select>
    </div>
    <div class="col-md-2">
      <label class="form-label small cp-muted">Jersey #</label>
      <input type="number" name="jersey_number" class="form-control form-control-sm" min="0" max="999">
    </div>
    <div class="col-md-2 d-grid">
      <button type="submit" class="btn btn-sm btn-cp">Add to Squad</button>
    </div>
  </form>
</div>

<div class="cp-card p-4">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead><tr><th>Team</th><th>Player</th><th>Role</th><th>Jersey</th><th class="text-end">Action</th></tr></thead>
      <tbody>
        <?php if (!$squadRows): ?>
          <tr><td colspan="5" class="cp-muted py-4 text-center">No players assigned for this tournament yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($squadRows as $sr): ?>
          <tr>
            <td class="fw-semibold text-success"><?= h((string)$sr['team_name']) ?></td>
            <td class="fw-bold"><?= h((string)$sr['full_name']) ?></td>
            <td><?= h((string)$sr['role']) ?></td>
            <td><?= $sr['jersey_number'] !== null ? ('#' . (int)$sr['jersey_number']) : '—' ?></td>
            <td class="text-end">
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="tournament_id" value="<?= $selectedTid ?>">
                <input type="hidden" name="team_id" value="<?= (int)$sr['team_id'] ?>">
                <input type="hidden" name="player_id" value="<?= (int)$sr['player_id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
