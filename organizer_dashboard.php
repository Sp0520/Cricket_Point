<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';

require_organizer();

$uid = organizer_owner_user_id();
$pdo = db();

$tc = 0;
$mc = 0;
$pendingRegs = 0;

try {
    // Scoped to THIS organizer only (fixes global count leak)
    $st = $pdo->prepare('SELECT COUNT(*) AS c FROM tournaments WHERE owner_user_id = :oid');
    $st->execute([':oid' => $uid]);
    $tc = (int)($st->fetchColumn() ?: 0);

    $st = $pdo->prepare('SELECT COUNT(*) AS c FROM matches WHERE owner_user_id = :oid');
    $st->execute([':oid' => $uid]);
    $mc = (int)($st->fetchColumn() ?: 0);

    $st = $pdo->prepare("SELECT COUNT(*) AS c FROM tournament_registrations r JOIN tournaments t ON t.id = r.tournament_id WHERE t.owner_user_id = :oid AND r.status = 'pending'");
    $st->execute([':oid' => $uid]);
    $pendingRegs = (int)($st->fetchColumn() ?: 0);
} catch (Throwable $e) {
    // Non-fatal fallback
}

require_once __DIR__ . '/header.php';
$isPaid = is_organizer_paid();
?>

<div class="admin-shell">
  <?php require_once __DIR__ . '/organizer_sidebar.php'; ?>

  <div class="flex-grow-1">
    <?php if (!$isPaid): ?>
      <div class="cp-card p-4 border border-warning border-opacity-50 mb-3 bg-warning bg-opacity-10">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
          <div>
            <h4 class="fw-bold mb-1 text-warning">Organizer Account Inactive</h4>
            <p class="cp-muted mb-0 small">Activate your premium tournament organization membership in INR to unlock creating and scoring matches and tournaments.</p>
          </div>
          <a href="organizer_payment.php" class="btn btn-warning fw-bold text-dark px-4 py-2">Activate Now (₹999)</a>
        </div>
      </div>
    <?php endif; ?>

    <div class="cp-card p-4 p-md-5 mb-3">
      <div class="cp-section-label"><i class="fas fa-briefcase me-1"></i> Organizer Hub</div>
      <h2 class="fw-bold mb-1">Organizer Command Center</h2>
      <div class="cp-muted">Manage your tournaments, fixtures, auctions, squads, and live scoring.</div>
      <hr class="border-secondary my-4">

      <div class="row g-3 mb-4">
        <div class="col-md-4">
          <div class="cp-card p-4 border-0">
            <div class="cp-muted small">Your Tournaments</div>
            <div class="fw-bold fs-3"><?= $tc ?></div>
            <a class="btn btn-sm btn-outline-success mt-2" href="admin_tournaments.php">Open</a>
          </div>
        </div>
        <div class="col-md-4">
          <div class="cp-card p-4 border-0">
            <div class="cp-muted small">Your Matches</div>
            <div class="fw-bold fs-3"><?= $mc ?></div>
            <a class="btn btn-sm btn-outline-success mt-2" href="admin_matches.php">Open</a>
          </div>
        </div>
        <div class="col-md-4">
          <div class="cp-card p-4 border-0">
            <div class="cp-muted small">Pending Registrations</div>
            <div class="fw-bold fs-3 text-warning"><?= $pendingRegs ?></div>
            <a class="btn btn-sm btn-outline-warning mt-2" href="admin_tournament_registrations.php">Review</a>
          </div>
        </div>
      </div>

      <h5 class="fw-bold mb-3">Organizer Tools</h5>
      <div class="row g-3">
        <div class="col-md-4"><a class="btn btn-outline-info w-100 py-3" href="fixture_generator.php"><i class="fas fa-calendar-alt me-2"></i>Fixture Generator</a></div>
        <div class="col-md-4"><a class="btn btn-outline-success w-100 py-3" href="tournament_squads.php"><i class="fas fa-users me-2"></i>Tournament Squads</a></div>
        <div class="col-md-4"><a class="btn btn-outline-warning w-100 py-3" href="auction_room.php"><i class="fas fa-gavel me-2"></i>Player Auction Room</a></div>
        <div class="col-md-4"><a class="btn btn-outline-light w-100 py-3" href="points_system.php"><i class="fas fa-sliders-h me-2"></i>Points Rules</a></div>
        <div class="col-md-4"><a class="btn btn-outline-success w-100 py-3" href="points_table.php"><i class="fas fa-table me-2"></i>Points Table / NRR</a></div>
        <div class="col-md-4"><a class="btn btn-cp w-100 py-3" href="admin/scoring/setup.php"><i class="fas fa-broadcast-tower me-2"></i>Live Scoring Setup</a></div>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
