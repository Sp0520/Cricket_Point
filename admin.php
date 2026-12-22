<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/repo.php';

require_admin();

$pdo = db();
$counts = [
    'players' => (int)$pdo->query('SELECT COUNT(*) c FROM players')->fetch()['c'],
    'teams' => (int)$pdo->query('SELECT COUNT(*) c FROM teams')->fetch()['c'],
    'tournaments' => (int)$pdo->query('SELECT COUNT(*) c FROM tournaments')->fetch()['c'],
    'matches' => (int)$pdo->query('SELECT COUNT(*) c FROM matches')->fetch()['c'],
    'stats' => (int)$pdo->query('SELECT COUNT(*) c FROM player_match_stats')->fetch()['c'],
    'pending_regs' => 0,
];
try {
    $counts['pending_regs'] = (int)$pdo->query("SELECT COUNT(*) c FROM tournament_registrations WHERE status = 'pending'")->fetch()['c'];
} catch (Throwable $e) {}

require_once __DIR__ . '/header.php';
?>

<div class="admin-shell">
  <?php require_once __DIR__ . '/admin_sidebar.php'; ?>

  <div class="flex-grow-1">
    <div class="cp-card p-4 p-md-5 mb-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
          <div class="cp-section-label"><i class="fas fa-shield-alt me-1"></i> Platform Administration</div>
          <h2 class="fw-bold mb-1">Admin Command Center</h2>
          <div class="cp-muted">Manage players, teams, tournaments, live scoring, auctions, fantasy &amp; rules.</div>
        </div>
        <a href="api/health.php" target="_blank" class="btn btn-sm btn-outline-success"><i class="fas fa-heartbeat me-1"></i> System Health</a>
      </div>
      <hr class="border-secondary my-4">
      <div class="row g-3">
        <div class="col-6 col-lg-2"><div class="cp-kpi text-center"><div class="cp-muted small">Players</div><div class="cp-kpi-val"><?= $counts['players'] ?></div><a class="small text-success" href="admin_players.php">Manage</a></div></div>
        <div class="col-6 col-lg-2"><div class="cp-kpi text-center"><div class="cp-muted small">Teams</div><div class="cp-kpi-val"><?= $counts['teams'] ?></div><a class="small text-success" href="admin_teams.php">Manage</a></div></div>
        <div class="col-6 col-lg-2"><div class="cp-kpi text-center"><div class="cp-muted small">Tournaments</div><div class="cp-kpi-val"><?= $counts['tournaments'] ?></div><a class="small text-success" href="admin_tournaments.php">Manage</a></div></div>
        <div class="col-6 col-lg-2"><div class="cp-kpi text-center"><div class="cp-muted small">Matches</div><div class="cp-kpi-val"><?= $counts['matches'] ?></div><a class="small text-success" href="admin_matches.php">Manage</a></div></div>
        <div class="col-6 col-lg-2"><div class="cp-kpi text-center"><div class="cp-muted small">Pending Regs</div><div class="cp-kpi-val text-warning"><?= $counts['pending_regs'] ?></div><a class="small text-warning" href="admin_tournament_registrations.php">Review</a></div></div>
        <div class="col-6 col-lg-2"><div class="cp-kpi text-center"><div class="cp-muted small">Stat Rows</div><div class="cp-kpi-val text-info"><?= $counts['stats'] ?></div><a class="small text-info" href="records.php">Records</a></div></div>
      </div>

      <hr class="border-secondary my-4">

      <h5 class="fw-bold mb-3">Quick Launch Tools</h5>
      <div class="row g-3">
        <div class="col-md-4">
          <div class="cp-card p-3 border border-secondary h-100">
            <div class="fw-bold mb-1"><i class="fas fa-broadcast-tower text-success me-2"></i>Live Scoring Setup</div>
            <p class="small cp-muted mb-3">Set batting/bowling teams, record ball-by-ball with Wagon Wheel pad.</p>
            <div class="d-flex gap-2 flex-wrap">
              <a class="btn btn-sm btn-cp" href="admin/scoring/setup.php">New Match Setup</a>
              <a class="btn btn-sm btn-outline-light" href="live_score_board.php">Gully Board</a>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="cp-card p-3 border border-secondary h-100">
            <div class="fw-bold mb-1"><i class="fas fa-calendar-alt text-info me-2"></i>Fixtures &amp; Squads</div>
            <p class="small cp-muted mb-3">Auto-generate Round-Robin or Knockout schedules and per-tournament squads.</p>
            <div class="d-flex gap-2 flex-wrap">
              <a class="btn btn-sm btn-outline-info" href="fixture_generator.php">Fixture Gen</a>
              <a class="btn btn-sm btn-outline-success" href="tournament_squads.php">Squads</a>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="cp-card p-3 border border-secondary h-100">
            <div class="fw-bold mb-1"><i class="fas fa-gavel text-warning me-2"></i>Auction &amp; Rules</div>
            <p class="small cp-muted mb-3">Run live purse-based player auctions and tune scoring rules + recalculate points.</p>
            <div class="d-flex gap-2 flex-wrap">
              <a class="btn btn-sm btn-outline-warning" href="auction_room.php">Auction Room</a>
              <a class="btn btn-sm btn-outline-light" href="points_system.php">Points Rules</a>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="cp-card p-3 border border-secondary h-100">
            <div class="fw-bold mb-1"><i class="fas fa-table text-success me-2"></i>Standings &amp; Hub</div>
            <p class="small cp-muted mb-3">Points table, NRR, knockout brackets, and shareable tournament hubs.</p>
            <div class="d-flex gap-2 flex-wrap">
              <a class="btn btn-sm btn-outline-success" href="points_table.php">Points Table</a>
              <a class="btn btn-sm btn-outline-info" href="tournament.php">Hub</a>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="cp-card p-3 border border-secondary h-100">
            <div class="fw-bold mb-1"><i class="fas fa-chart-line text-primary me-2"></i>Analytics &amp; Exports</div>
            <p class="small cp-muted mb-3">Compare players, check head-to-head matchups, records, and export CSVs.</p>
            <div class="d-flex gap-2 flex-wrap">
              <a class="btn btn-sm btn-outline-light" href="compare_players.php">Compare</a>
              <a class="btn btn-sm btn-outline-success" href="export.php?type=leaderboard">Export CSV</a>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="cp-card p-3 border border-secondary h-100">
            <div class="fw-bold mb-1"><i class="fas fa-database text-warning me-2"></i>Maintenance &amp; Demo</div>
            <p class="small cp-muted mb-3">Apply pending migrations or seed a realistic showcase tournament in 1 click.</p>
            <div class="d-flex gap-2 flex-wrap">
              <a class="btn btn-sm btn-outline-warning" href="run_migration.php">Migrations</a>
              <a class="btn btn-sm btn-outline-success" href="admin_seed_demo.php"><i class="fas fa-magic me-1"></i>Seed Demo</a>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
