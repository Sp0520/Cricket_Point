<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';

$pdo = db();
$tournaments = $pdo->query('SELECT * FROM tournaments ORDER BY start_date DESC, id DESC')->fetchAll() ?: [];
$tid = isset($_GET['id']) ? (int)$_GET['id'] : (count($tournaments) ? (int)$tournaments[0]['id'] : 0);

$tournament = null;
foreach ($tournaments as $t) {
    if ((int)$t['id'] === $tid) {
        $tournament = $t;
        break;
    }
}

$matches = [];
$caps = ['mvp' => null, 'orange' => null, 'purple' => null, 'fielding' => null];
if ($tournament) {
    $st = $pdo->prepare('
        SELECT m.*, p.full_name AS mom_name
        FROM matches m
        LEFT JOIN players p ON p.id = m.man_of_match_player_id
        WHERE m.tournament_id = :tid
        ORDER BY m.match_date ASC, m.id ASC
    ');
    $st->execute([':tid' => $tid]);
    $matches = $st->fetchAll() ?: [];

    $qCap = static function (string $order) use ($pdo, $tid): ?array {
        $st = $pdo->prepare("
            SELECT p.id, p.full_name, p.photo_path,
                   COALESCE(SUM(s.points),0) AS pts,
                   COALESCE(SUM(s.runs),0) AS runs,
                   COALESCE(SUM(s.wickets),0) AS wkts,
                   COALESCE(SUM(s.catches + s.runouts + s.stumpings),0) AS dism
            FROM player_match_stats s
            JOIN matches m ON m.id = s.match_id
            JOIN players p ON p.id = s.player_id
            WHERE m.tournament_id = :tid
            GROUP BY p.id, p.full_name, p.photo_path
            ORDER BY {$order}
            LIMIT 1
        ");
        $st->execute([':tid' => $tid]);
        return $st->fetch() ?: null;
    };
    $caps['mvp'] = $qCap('pts DESC, runs DESC');
    $caps['orange'] = $qCap('runs DESC, pts DESC');
    $caps['purple'] = $qCap('wkts DESC, pts DESC');
    $caps['fielding'] = $qCap('dism DESC, pts DESC');
}

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-sitemap me-1"></i> Tournament Hub</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-trophy text-warning me-2"></i><?= $tournament ? h((string)$tournament['tournament_name']) : 'Tournament Hub' ?></h2>
    <div class="cp-muted">
      <?php if ($tournament): ?>
        <?= h((string)$tournament['start_date']) ?>
        <?= !empty($tournament['end_date']) ? ' → ' . h((string)$tournament['end_date']) : '' ?>
        <?= !empty($tournament['venue']) ? ' • ' . h((string)$tournament['venue']) : '' ?>
        • <?= (int)$tournament['overs_per_match'] ?> Overs
      <?php else: ?>
        Select a tournament to view schedule, caps, standings, and records.
      <?php endif; ?>
    </div>
  </div>
  <form method="get" class="d-flex gap-2">
    <select name="id" class="form-select" onchange="this.form.submit()" style="min-width:220px;">
      <?php foreach ($tournaments as $t): ?>
        <option value="<?= (int)$t['id'] ?>" <?= $tid === (int)$t['id'] ? 'selected' : '' ?>><?= h((string)$t['tournament_name']) ?></option>
      <?php endforeach; ?>
    </select>
  </form>
</div>

<?php if (!$tournament): ?>
  <div class="cp-card p-5 text-center cp-muted">No tournaments found yet.</div>
<?php else: ?>
  <!-- Quick Action Bar -->
  <div class="cp-action-bar mb-4">
    <a class="btn btn-sm btn-cp" href="points_table.php?tournament_id=<?= $tid ?>"><i class="fas fa-table me-1"></i>Points Table &amp; NRR</a>
    <a class="btn btn-sm btn-outline-warning" href="leaderboard.php?tournament_id=<?= $tid ?>"><i class="fas fa-crown me-1"></i>Leaderboard &amp; Caps</a>
    <a class="btn btn-sm btn-outline-info" href="records.php?tournament_id=<?= $tid ?>"><i class="fas fa-trophy me-1"></i>Records</a>
    <a class="btn btn-sm btn-outline-light" href="auction_tv.php?tournament_id=<?= $tid ?>" target="_blank"><i class="fas fa-tv me-1"></i>Auction Live TV</a>
    <a class="btn btn-sm btn-outline-warning" href="fantasy.php"><i class="fas fa-gamepad me-1"></i>Fantasy Contests</a>
    <a class="btn btn-sm btn-outline-success" href="export.php?type=leaderboard&tournament_id=<?= $tid ?>"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
  </div>

  <!-- Caps Spotlight -->
  <div class="row g-3 mb-4">
    <?php foreach ([['mvp','MVP Leader','warning','pts','pts'],['orange','Orange Cap','danger','runs','runs'],['purple','Purple Cap','info','wkts','wkts'],['fielding','Golden Gloves','success','dism','dism']] as [$k,$lbl,$col,$field,$unit]): ?>
      <div class="col-6 col-lg-3">
        <div class="cp-card p-3 p-md-4 border border-<?= $col ?> border-opacity-50 h-100">
          <div class="small text-<?= $col ?> fw-bold text-uppercase mb-1"><?= h($lbl) ?></div>
          <?php if ($caps[$k]): ?>
            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
              <a href="player.php?id=<?= (int)$caps[$k]['id'] ?>" class="h6 fw-bold text-white text-decoration-none mb-0"><?= h((string)$caps[$k]['full_name']) ?></a>
              <span class="badge bg-<?= $col ?> text-dark"><?= (int)$caps[$k][$field] ?> <?= h($unit) ?></span>
            </div>
          <?php else: ?>
            <div class="cp-muted small">Waiting for match stats</div>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <!-- Schedule & Results -->
  <div class="cp-card p-4">
    <h5 class="fw-bold mb-3">Fixtures &amp; Results (<?= count($matches) ?>)</h5>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead><tr><th>Date</th><th>Match</th><th>Status</th><th>Man of Match</th><th class="text-end">View</th></tr></thead>
        <tbody>
          <?php if (!$matches): ?><tr><td colspan="5" class="cp-muted py-4 text-center">No matches scheduled yet.</td></tr><?php endif; ?>
          <?php foreach ($matches as $m): ?>
            <tr>
              <td class="cp-muted"><?= h((string)$m['match_date']) ?></td>
              <td class="fw-semibold"><?= h((string)$m['match_name']) ?></td>
              <td><span class="badge bg-dark border border-secondary text-uppercase"><?= h((string)($m['status'] ?? 'scheduled')) ?></span></td>
              <td class="small"><?= !empty($m['mom_name']) ? h((string)$m['mom_name']) . ' (' . (int)$m['man_of_match_points'] . ' pts)' : '—' ?></td>
              <td class="text-end text-nowrap">
                <a class="btn btn-sm btn-cp" href="match_scoreboard.php?match_id=<?= (int)$m['id'] ?>">3D Live</a>
                <a class="btn btn-sm btn-outline-success" href="match.php?id=<?= (int)$m['id'] ?>">Scorecard</a>
                <a class="btn btn-sm btn-outline-warning" href="match_report.php?match_id=<?= (int)$m['id'] ?>" target="_blank">PDF</a>
                <a class="btn btn-sm btn-outline-info" href="share_card.php?match_id=<?= (int)$m['id'] ?>">Card</a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
