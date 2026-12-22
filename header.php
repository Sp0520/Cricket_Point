<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$u = current_user();
$isAdmin = $u && ($u['role'] ?? '') === 'admin';
$isOrganizer = $u && ($u['role'] ?? '') === 'organizer';
$metaTitle = isset($cpPageTitle) && trim((string)$cpPageTitle) !== '' ? (string)$cpPageTitle : APP_NAME . ' — Live 3D Cricket Scoring & Fantasy';
$metaDesc = isset($cpPageDescription) && trim((string)$cpPageDescription) !== ''
    ? (string)$cpPageDescription
    : 'Broadcast-style live 3D cricket scoring, fantasy XI contests, real-time auctions, wagon wheels, pitch heatmaps, points tables, and PDF match reports.';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = (string)($_SERVER['HTTP_HOST'] ?? '');
$ogImage = ($host !== '' ? ($scheme . '://' . $host . '/') : '') . ltrim(url_for('uploads/logo_512.png'), '/');
$ogUrl = ($host !== '' ? ($scheme . '://' . $host) : '') . (string)($_SERVER['REQUEST_URI'] ?? '/');
?>
<!doctype html>
<html lang="en">
  <head>
    <title><?= h($metaTitle) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="<?= h($metaDesc) ?>">
    <meta name="csrf-token" content="<?= h(csrf_token()) ?>">

    <!-- OpenGraph / WhatsApp / LinkedIn / Twitter Preview Tags -->
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= h(APP_NAME) ?>">
    <meta property="og:title" content="<?= h($metaTitle) ?>">
    <meta property="og:description" content="<?= h($metaDesc) ?>">
    <meta property="og:image" content="<?= h($ogImage) ?>">
    <meta property="og:url" content="<?= h($ogUrl) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= h($metaTitle) ?>">
    <meta name="twitter:description" content="<?= h($metaDesc) ?>">
    <meta name="twitter:image" content="<?= h($ogImage) ?>">
    
    <!-- PWA Manifest & Meta Tags -->
    <link rel="manifest" href="<?= h(url_for('manifest.json')) ?>">
    <meta name="theme-color" content="#0b1114">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?= h(url_for('uploads/logo_512.png')) ?>">

    <!-- Google Fonts: Outfit (headings/scores) + Inter (clean UI) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Outfit:wght@600;700;800&display=swap" rel="stylesheet">

    <!-- Bootstrap & FontAwesome -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- Custom Broadcast Design System -->
    <link rel="stylesheet" href="<?= h(url_for('style.css')) ?>?v=<?= @filemtime(__DIR__ . '/style.css') ?: '2' ?>">
    
    <!-- Register Service Worker & expose CSRF token -->
    <script>
      window.CP_CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;
      if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
          navigator.serviceWorker.register('<?= h(url_for('sw.js')) ?>')
            .then(reg => console.log('Service Worker registered successfully.', reg))
            .catch(err => console.log('Service Worker registration failed.', err));
        });
      }
    </script>
  </head>
  <body class="<?= ($isAdmin || $isOrganizer) ? 'cp-admin-body' : 'cp-user-body' ?>">
    <?php $navPage = basename((string)($_SERVER['PHP_SELF'] ?? 'index.php')); ?>
    <nav class="navbar navbar-expand-lg navbar-dark sticky-top cp-navbar">
      <div class="container cp-container">
        <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="<?= h(url_for('index.php')) ?>">
          <img src="<?= h(url_for('uploads/logo_nav.png')) ?>" alt="" class="cp-brand-logo" width="30" height="30">
          <span><?= h(APP_NAME) ?></span>
        </a>
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#cpNav" aria-controls="cpNav" aria-expanded="false" aria-label="Toggle navigation">
          <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="cpNav">
          <ul class="navbar-nav me-auto mb-2 mb-lg-0 gap-lg-1">
            <li class="nav-item"><a class="nav-link cp-nav-pill <?= $navPage === 'match_scoreboard.php' ? 'active' : '' ?>" href="<?= h(url_for('match_scoreboard.php')) ?>"><i class="fas fa-vr-cardboard me-1 text-info"></i>3D Live</a></li>
            <li class="nav-item"><a class="nav-link cp-nav-pill <?= $navPage === 'leaderboard.php' ? 'active' : '' ?>" href="<?= h(url_for('leaderboard.php')) ?>">Leaderboard</a></li>
            <li class="nav-item"><a class="nav-link cp-nav-pill <?= $navPage === 'points_table.php' ? 'active' : '' ?>" href="<?= h(url_for('points_table.php')) ?>">Points Table</a></li>
            <li class="nav-item"><a class="nav-link cp-nav-pill <?= $navPage === 'matches.php' ? 'active' : '' ?>" href="<?= h(url_for('matches.php')) ?>">Matches</a></li>
            <li class="nav-item"><a class="nav-link cp-nav-pill <?= $navPage === 'fantasy.php' ? 'active' : '' ?>" href="<?= h(url_for('fantasy.php')) ?>"><i class="fas fa-gamepad me-1 text-warning"></i>Fantasy</a></li>
            <li class="nav-item dropdown">
              <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">Stats & Tools</a>
              <ul class="dropdown-menu dropdown-menu-dark">
                <li><a class="dropdown-item" href="<?= h(url_for('tournament.php')) ?>"><i class="fas fa-sitemap text-success me-2"></i>Tournament Hub</a></li>
                <li><a class="dropdown-item" href="<?= h(url_for('fantasy.php')) ?>"><i class="fas fa-gamepad text-warning me-2"></i>Fantasy XI Contests</a></li>
                <li><a class="dropdown-item" href="<?= h(url_for('records.php')) ?>"><i class="fas fa-trophy text-warning me-2"></i>Records & Hall of Fame</a></li>
                <li><a class="dropdown-item" href="<?= h(url_for('head_to_head.php')) ?>"><i class="fas fa-user-friends text-info me-2"></i>Head-to-Head Matchups</a></li>
                <li><a class="dropdown-item" href="<?= h(url_for('compare_players.php')) ?>"><i class="fas fa-balance-scale text-primary me-2"></i>Compare Players</a></li>
                <li><a class="dropdown-item" href="<?= h(url_for('mom.php')) ?>"><i class="fas fa-medal text-success me-2"></i>Man of the Match</a></li>
                <li><a class="dropdown-item" href="<?= h(url_for('points_system.php')) ?>"><i class="fas fa-sliders-h text-light me-2"></i>Points Rules</a></li>
                <li><a class="dropdown-item" href="<?= h(url_for('export.php?type=leaderboard')) ?>"><i class="fas fa-file-csv text-success me-2"></i>Export Leaderboard CSV</a></li>
                <?php if ($isAdmin || $isOrganizer): ?>
                  <li><hr class="dropdown-divider"></li>
                  <li><a class="dropdown-item" href="<?= h(url_for('fixture_generator.php')) ?>"><i class="fas fa-calendar-alt text-info me-2"></i>Fixture Generator</a></li>
                  <li><a class="dropdown-item" href="<?= h(url_for('tournament_squads.php')) ?>"><i class="fas fa-users text-success me-2"></i>Tournament Squads</a></li>
                  <li><a class="dropdown-item" href="<?= h(url_for('auction_room.php')) ?>"><i class="fas fa-gavel text-warning me-2"></i>Player Auction Room</a></li>
                <?php endif; ?>
              </ul>
            </li>
            <?php if ($isAdmin): ?>
              <li class="nav-item"><a class="nav-link" href="<?= h(url_for('admin.php')) ?>">Admin</a></li>
            <?php endif; ?>
            <?php if ($isOrganizer): ?>
              <li class="nav-item"><a class="nav-link" href="<?= h(url_for('organizer_dashboard.php')) ?>">Organizer</a></li>
            <?php endif; ?>
          </ul>
          <ul class="navbar-nav ms-auto">
            <?php if ($u): ?>
              <?php if (($u['role'] ?? '') === 'player' && ($u['player_id'] ?? null)): ?>
                <li class="nav-item"><a class="nav-link" href="player_dashboard.php">Dashboard</a></li>
                <li class="nav-item"><a class="nav-link" href="player_teams.php">My Team</a></li>
                <li class="nav-item"><a class="nav-link" href="player.php?id=<?= (int)$u['player_id'] ?>">My Profile</a></li>
              <?php endif; ?>
              <li class="nav-item"><span class="nav-link cp-muted">Hi, <?= h($u['name'] ?? '') ?></span></li>
              <li class="nav-item"><a class="nav-link" href="logout.php">Logout</a></li>
            <?php else: ?>
              <li class="nav-item"><a class="nav-link" href="organizer_register.php">Organizer</a></li>
              <li class="nav-item"><a class="nav-link" href="register.php">Register</a></li>
              <li class="nav-item ms-lg-2"><a class="btn btn-sm btn-cp rounded-pill px-3 mt-1 mt-lg-0" href="login.php">Login</a></li>
            <?php endif; ?>
          </ul>
        </div>
      </div>
    </nav>
    <main class="container cp-container py-4">

