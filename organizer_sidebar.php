<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';
require_organizer();
$cpPage = basename((string)($_SERVER['PHP_SELF'] ?? ''));
$cpLink = static fn(string $href, string $icon, string $label): string =>
    '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"'
    . ($cpPage === basename(parse_url($href, PHP_URL_PATH) ?: '') ? ' class="active"' : '')
    . '><i class="fas ' . $icon . ' me-2" style="width:16px;text-align:center;"></i>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
?>

<aside class="admin-sidebar">
  <div class="mb-2 px-2 fw-bold text-success small text-uppercase" style="letter-spacing:.08em;">Organizer</div>
  <?= $cpLink('organizer_dashboard.php', 'fa-gauge-high', 'Overview') ?>
  <?= $cpLink('admin_tournaments.php', 'fa-trophy', 'My Tournaments') ?>
  <?= $cpLink('admin_tournament_registrations.php', 'fa-clipboard-list', 'Registrations') ?>
  <?= $cpLink('admin_matches.php', 'fa-baseball-bat-ball', 'My Matches') ?>
  <?= $cpLink('live_score_board.php', 'fa-broadcast-tower', 'Live Score Board') ?>
  <hr class="border-secondary my-2">
  <div class="mb-2 px-2 fw-bold cp-muted small text-uppercase" style="letter-spacing:.08em;">Tools</div>
  <?= $cpLink('fixture_generator.php', 'fa-calendar-days', 'Fixture Generator') ?>
  <?= $cpLink('tournament_squads.php', 'fa-users', 'Tournament Squads') ?>
  <?= $cpLink('auction_room.php', 'fa-gavel', 'Auction Room') ?>
  <?= $cpLink('points_system.php', 'fa-sliders', 'Points Rules') ?>
  <?= $cpLink('points_table.php', 'fa-table', 'Points Table / NRR') ?>
</aside>
