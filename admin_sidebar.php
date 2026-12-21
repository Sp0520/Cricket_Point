<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_admin();
$cpPage = basename((string)($_SERVER['PHP_SELF'] ?? ''));
$cpLink = static fn(string $href, string $icon, string $label): string =>
    '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"'
    . ($cpPage === basename(parse_url($href, PHP_URL_PATH) ?: '') ? ' class="active"' : '')
    . '><i class="fas ' . $icon . ' me-2" style="width:16px;text-align:center;"></i>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
?>

<aside class="admin-sidebar">
  <div class="mb-2 px-2 fw-bold text-success small text-uppercase" style="letter-spacing:.08em;">Admin Panel</div>
  <?= $cpLink('admin.php', 'fa-gauge-high', 'Overview') ?>
  <?= $cpLink('admin_tournaments.php', 'fa-trophy', 'Tournaments') ?>
  <?= $cpLink('admin_tournament_registrations.php', 'fa-clipboard-list', 'Registrations') ?>
  <?= $cpLink('admin_teams.php', 'fa-shield-halved', 'Teams') ?>
  <?= $cpLink('admin_players.php', 'fa-user-group', 'Players') ?>
  <?= $cpLink('admin_matches.php', 'fa-baseball-bat-ball', 'Matches') ?>
  <?= $cpLink('live_score_board.php', 'fa-broadcast-tower', 'Live Scoreboard') ?>
  <?= $cpLink('admin_leaderboard.php', 'fa-ranking-star', 'Leaderboard') ?>
  <hr class="border-secondary my-2">
  <div class="mb-2 px-2 fw-bold cp-muted small text-uppercase" style="letter-spacing:.08em;">Pro Tools</div>
  <?= $cpLink('fixture_generator.php', 'fa-calendar-days', 'Fixture Generator') ?>
  <?= $cpLink('tournament_squads.php', 'fa-users', 'Tournament Squads') ?>
  <?= $cpLink('auction_room.php', 'fa-gavel', 'Auction Room') ?>
  <?= $cpLink('points_system.php', 'fa-sliders', 'Points Rules') ?>
  <?= $cpLink('points_table.php', 'fa-table', 'Points Table / NRR') ?>
  <?= $cpLink('records.php', 'fa-medal', 'Records') ?>
  <?= $cpLink('run_migration.php', 'fa-database', 'Migrations') ?>
</aside>
