<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';

require_admin_or_organizer();

$pdo = db();
$u = current_user();
$isAdmin = is_admin_user();

if ($isAdmin) {
    $tournaments = $pdo->query('SELECT id, tournament_name, start_date, venue, overs_per_match, wickets_per_team FROM tournaments ORDER BY start_date DESC, id DESC')->fetchAll() ?: [];
} else {
    $st = $pdo->prepare('SELECT id, tournament_name, start_date, venue, overs_per_match, wickets_per_team FROM tournaments WHERE owner_user_id = :oid ORDER BY start_date DESC, id DESC');
    $st->execute([':oid' => (int)($u['id'] ?? 0)]);
    $tournaments = $st->fetchAll() ?: [];
}

$teams = $pdo->query('SELECT id, team_name FROM teams ORDER BY team_name ASC')->fetchAll() ?: [];
$msg = '';
$err = '';
$created = [];

function generate_round_robin_pairs(array $teamIds): array
{
    $list = array_values($teamIds);
    if (count($list) % 2 === 1) {
        $list[] = 0; // BYE
    }
    $n = count($list);
    $rounds = $n - 1;
    $half = intdiv($n, 2);
    $matches = [];

    for ($r = 0; $r < $rounds; $r++) {
        for ($i = 0; $i < $half; $i++) {
            $a = $list[$i];
            $b = $list[$n - 1 - $i];
            if ($a > 0 && $b > 0) {
                $matches[] = ['round' => 'League R' . ($r + 1), 'a' => $a, 'b' => $b];
            }
        }
        $pivot = array_shift($list);
        $last = array_pop($list);
        array_unshift($list, $last);
        array_unshift($list, $pivot);
    }
    return $matches;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        $err = 'Invalid CSRF token. Please refresh and try again.';
    } else {
        $tid = (int)($_POST['tournament_id'] ?? 0);
        $selectedTeams = array_values(array_unique(array_filter(array_map('intval', $_POST['team_ids'] ?? []), static fn($v) => $v > 0)));
        $format = (string)($_POST['format'] ?? 'round_robin');
        $startDate = trim((string)($_POST['start_date'] ?? date('Y-m-d')));
        $venue = trim((string)($_POST['venue'] ?? ''));
        $overs = max(1, min(50, (int)($_POST['overs'] ?? 20)));
        $wickets = max(1, min(10, (int)($_POST['wickets'] ?? 10)));
        $matchesPerDay = max(1, min(8, (int)($_POST['matches_per_day'] ?? 2)));
        $doubleRR = !empty($_POST['double_round_robin']);

        $allowedTids = array_map(static fn($t) => (int)$t['id'], $tournaments);
        if ($tid <= 0 || !in_array($tid, $allowedTids, true)) {
            $err = 'Please select a valid tournament you own.';
        } elseif (count($selectedTeams) < 2) {
            $err = 'Select at least 2 teams to generate fixtures.';
        } else {
            $teamNames = [];
            foreach ($teams as $tm) {
                $teamNames[(int)$tm['id']] = (string)$tm['team_name'];
            }

            $fixtures = [];
            if ($format === 'knockout') {
                shuffle($selectedTeams);
                for ($i = 0; $i + 1 < count($selectedTeams); $i += 2) {
                    $fixtures[] = [
                        'round' => 'Knockout #' . (intdiv($i, 2) + 1),
                        'a' => $selectedTeams[$i],
                        'b' => $selectedTeams[$i + 1],
                    ];
                }
            } else {
                $fixtures = generate_round_robin_pairs($selectedTeams);
                if ($doubleRR) {
                    $leg2 = array_map(static fn($f) => [
                        'round' => 'Leg 2 ' . $f['round'],
                        'a' => $f['b'],
                        'b' => $f['a'],
                    ], $fixtures);
                    $fixtures = array_merge($fixtures, $leg2);
                }
            }

            $ownerId = $isAdmin ? null : (int)($u['id'] ?? 0);
            $ins = $pdo->prepare('
                INSERT INTO matches (
                    match_name, match_date, venue, overs_limit, wickets_limit, total_overs,
                    tournament_id, owner_user_id, team_a_id, team_b_id, status
                ) VALUES (
                    :name, :date, :venue, :overs, :wkts, :tovers,
                    :tid, :oid, :ta, :tb, \'scheduled\'
                )
            ');

            try {
                $pdo->beginTransaction();
                $baseTs = strtotime($startDate) ?: time();
                foreach ($fixtures as $idx => $fx) {
                    $dayOffset = intdiv($idx, $matchesPerDay);
                    $mDate = date('Y-m-d', strtotime("+{$dayOffset} days", $baseTs));
                    $aName = $teamNames[$fx['a']] ?? ('Team ' . $fx['a']);
                    $bName = $teamNames[$fx['b']] ?? ('Team ' . $fx['b']);
                    $mName = "{$aName} vs {$bName} ({$fx['round']})";
                    $ins->execute([
                        ':name' => $mName,
                        ':date' => $mDate,
                        ':venue' => $venue !== '' ? $venue : null,
                        ':overs' => $overs,
                        ':wkts' => $wickets,
                        ':tovers' => $overs,
                        ':tid' => $tid,
                        ':oid' => $ownerId,
                        ':ta' => $fx['a'],
                        ':tb' => $fx['b'],
                    ]);
                    $created[] = ['id' => (int)$pdo->lastInsertId(), 'name' => $mName, 'date' => $mDate];
                }
                $pdo->commit();
                $msg = 'Generated ' . count($created) . ' fixture(s) successfully!';
            } catch (Throwable $e) {
                $pdo->rollBack();
                $err = 'Failed to generate fixtures: ' . $e->getMessage();
            }
        }
    }
}

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-wand-magic-sparkles me-1"></i> Tournament Scheduling</div>
  <h2 class="fw-bold mb-1"><i class="fas fa-calendar-alt text-success me-2"></i>Auto Fixture Generator</h2>
    <div class="cp-muted">Create Round-Robin league schedules or Knockout ties in one click.</div>
  </div>
  <a href="admin_matches.php" class="btn btn-outline-secondary">Manage Matches</a>
</div>

<?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>

<div class="cp-card p-4 mb-4">
  <form method="post" class="row g-3">
    <?= csrf_field() ?>
    <div class="col-md-6">
      <label class="form-label">Tournament *</label>
      <select name="tournament_id" class="form-select" required>
        <option value="">-- Select Tournament --</option>
        <?php foreach ($tournaments as $t): ?>
          <option value="<?= (int)$t['id'] ?>"><?= h((string)$t['tournament_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <label class="form-label">Format</label>
      <select name="format" class="form-select">
        <option value="round_robin">Round-Robin League</option>
        <option value="knockout">Random Knockout Round</option>
      </select>
    </div>
    <div class="col-md-3">
      <label class="form-label">Start Date</label>
      <input type="date" name="start_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
    </div>
    <div class="col-md-4">
      <label class="form-label">Venue / Ground</label>
      <input type="text" name="venue" class="form-control" placeholder="e.g., Central Turf Ground">
    </div>
    <div class="col-6 col-md-2">
      <label class="form-label">Overs</label>
      <input type="number" name="overs" class="form-control" value="20" min="1" max="50">
    </div>
    <div class="col-6 col-md-2">
      <label class="form-label">Wickets</label>
      <input type="number" name="wickets" class="form-control" value="10" min="1" max="10">
    </div>
    <div class="col-md-2">
      <label class="form-label">Matches / Day</label>
      <input type="number" name="matches_per_day" class="form-control" value="2" min="1" max="8">
    </div>
    <div class="col-md-2 d-flex align-items-end">
      <div class="form-check mb-2">
        <input class="form-check-input" type="checkbox" name="double_round_robin" id="doubleRR" value="1">
        <label class="form-check-label small" for="doubleRR">Double RR</label>
      </div>
    </div>

    <div class="col-12">
      <label class="form-label fw-semibold">Select Participating Teams (min 2)</label>
      <div class="row g-2">
        <?php foreach ($teams as $tm): ?>
          <div class="col-6 col-md-4 col-lg-3">
            <label class="d-flex align-items-center gap-2 p-2 rounded border border-secondary bg-dark bg-opacity-50 small" style="cursor:pointer;">
              <input class="form-check-input mt-0" type="checkbox" name="team_ids[]" value="<?= (int)$tm['id'] ?>">
              <span><?= h((string)$tm['team_name']) ?></span>
            </label>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="col-12 mt-3">
      <button type="submit" class="btn btn-cp px-4"><i class="fas fa-magic me-1"></i> Generate Fixtures</button>
    </div>
  </form>
</div>

<?php if ($created): ?>
  <div class="cp-card p-4">
    <h5 class="fw-bold mb-3">Created Fixtures</h5>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead><tr><th>ID</th><th>Match</th><th>Date</th><th class="text-end">Action</th></tr></thead>
        <tbody>
          <?php foreach ($created as $cm): ?>
            <tr>
              <td>#<?= (int)$cm['id'] ?></td>
              <td class="fw-semibold"><?= h($cm['name']) ?></td>
              <td class="cp-muted"><?= h($cm['date']) ?></td>
              <td class="text-end"><a class="btn btn-sm btn-outline-success" href="admin/scoring/setup.php?match_id=<?= (int)$cm['id'] ?>">Setup Scoring</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
