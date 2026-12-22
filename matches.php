<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/header.php';

$matches = fetch_matches();

?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-calendar-check me-1"></i> Match Center</div>
    <h2 class="fw-bold mb-1">Matches &amp; Results</h2>
    <div class="cp-muted">Scorecards, 3D live broadcasts, PDF reports, fantasy contests &amp; Man of the Match.</div>
  </div>
  <a class="btn btn-sm btn-outline-warning" href="fantasy.php"><i class="fas fa-gamepad me-1"></i>Fantasy Contests</a>
</div>

<div class="row g-3">
  <?php if (!$matches): ?>
    <div class="col-12">
      <div class="cp-empty-state">
        <div class="mb-3">No matches yet.</div>
        <a class="btn btn-sm btn-cp px-3" href="match_scoreboard.php?demo=1">
          <i class="fas fa-vr-cardboard me-1"></i> Preview 3D Stadium Showcase
        </a>
      </div>
    </div>
  <?php endif; ?>
  <?php foreach ($matches as $m): ?>
    <div class="col-md-6">
      <div class="cp-card p-4 h-100">
        <div class="d-flex justify-content-between align-items-start gap-2">
          <div>
            <div class="fw-bold fs-5"><?= h($m['match_name']) ?></div>
            <div class="cp-muted small"><?= h($m['match_date']) ?><?= $m['venue'] ? ' • ' . h($m['venue']) : '' ?></div>
          </div>
          <span class="badge cp-badge rounded-pill">Match #<?= (int)$m['id'] ?></span>
        </div>
        <hr class="border-secondary my-3">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <div>
            <div class="cp-muted small">Man of the Match</div>
            <div class="fw-semibold"><?= h($m['mom_name'] ?? 'Not decided') ?></div>
          </div>
          <div class="text-end">
            <div class="cp-muted small">Points</div>
            <div class="fw-bold"><?= (int)($m['man_of_match_points'] ?? 0) ?></div>
          </div>
        </div>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
          <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-sm btn-outline-light px-3" href="match.php?id=<?= (int)$m['id'] ?>"><i class="fas fa-chart-bar me-1"></i> Stats</a>
            <a class="btn btn-sm btn-outline-info px-2" href="match_report.php?match_id=<?= (int)$m['id'] ?>" target="_blank" title="Printable PDF Report"><i class="fas fa-file-pdf"></i></a>
            <a class="btn btn-sm btn-outline-warning px-2" href="fantasy.php?match_id=<?= (int)$m['id'] ?>" title="Fantasy XI"><i class="fas fa-gamepad"></i></a>
          </div>
          <a class="btn btn-sm btn-cp px-3" href="match_scoreboard.php?match_id=<?= (int)$m['id'] ?>"><i class="fas fa-satellite-dish me-1"></i> Live 3D</a>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>

