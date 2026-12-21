<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/repo.php';

$u = current_user();
$isPlayer = $u && ($u['role'] ?? '') === 'player' && ($u['player_id'] ?? null) !== null;

$player = [];
$rank = null;
$myTeam = null;
if ($isPlayer) {
    $pid = (int)$u['player_id'];
    $player = fetch_player_totals($pid);
    $rank = fetch_player_rank($pid);
    $myTeam = fetch_player_team($pid);
}

$liveMatches = fetch_live_matches(6);
$upcomingMatches = fetch_upcoming_matches(6);

require_once __DIR__ . '/header.php';
?>

<div class="cp-card cp-hero p-4 p-md-5 mb-4">
  <div class="row align-items-center g-4">
    <div class="col-lg-7">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <span class="badge cp-badge rounded-pill px-3 py-2"><span class="cp-live-dot"></span>Live 3D Broadcast Scoring</span>
        <span class="badge bg-dark bg-opacity-75 border border-secondary rounded-pill px-3 py-2 text-light">Tournaments · Auctions · NRR</span>
      </div>
      <h1 class="display-5 fw-bold mb-3 lh-sm">Score Every Ball. Watch It Live in <span style="color:var(--cp-green);">3D</span>.</h1>
      <p class="cp-muted mb-4 fs-6" style="max-width:560px;">
        Real-time ball-by-ball scoring, checkered 3D stadium replays, automatic fantasy leaderboards, NRR points tables, player auctions, and broadcast-ready OBS overlays.
      </p>
      <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-cp px-4 py-2" href="match_scoreboard.php?demo=1"><i class="fas fa-vr-cardboard me-1"></i> Launch 3D Stadium</a>
        <?php if ($isPlayer): ?>
          <a class="btn btn-outline-light px-4 py-2" href="player_dashboard.php"><i class="fas fa-gauge-high me-1"></i> My Dashboard</a>
        <?php else: ?>
          <a class="btn btn-outline-light px-4 py-2" href="register.php"><i class="fas fa-user-plus me-1"></i> Join as Player</a>
        <?php endif; ?>
        <a class="btn btn-outline-success px-4 py-2" href="points_table.php"><i class="fas fa-table me-1"></i> Points Table</a>
        <a class="btn btn-outline-info px-4 py-2" href="leaderboard.php"><i class="fas fa-crown me-1"></i> Caps &amp; MVP</a>
      </div>
    </div>
    <div class="col-lg-5">
      <div class="cp-card p-3 p-md-4" style="background:rgba(7,13,17,.68);backdrop-filter:blur(8px);">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <div class="fw-bold"><i class="fas fa-bolt text-warning me-2"></i>Classic Points Rules</div>
          <a href="points_system.php" class="small text-success text-decoration-none">Customize →</a>
        </div>
        <div class="row g-2">
          <div class="col-6"><div class="cp-rule-chip"><span class="cp-muted">1 Run</span><span class="badge bg-success bg-opacity-25 text-success">+1</span></div></div>
          <div class="col-6"><div class="cp-rule-chip"><span class="cp-muted">Four</span><span class="badge bg-primary bg-opacity-25 text-info">+4</span></div></div>
          <div class="col-6"><div class="cp-rule-chip"><span class="cp-muted">Six</span><span class="badge bg-success bg-opacity-25 text-success">+8</span></div></div>
          <div class="col-6"><div class="cp-rule-chip"><span class="cp-muted">Wicket</span><span class="badge bg-danger bg-opacity-25 text-danger">+10</span></div></div>
          <div class="col-6"><div class="cp-rule-chip"><span class="cp-muted">Catch</span><span class="badge bg-warning bg-opacity-25 text-warning">+6</span></div></div>
          <div class="col-6"><div class="cp-rule-chip"><span class="cp-muted">Runout</span><span class="badge bg-warning bg-opacity-25 text-warning">+6</span></div></div>
          <div class="col-6"><div class="cp-rule-chip"><span class="cp-muted">Stumping</span><span class="badge bg-info bg-opacity-25 text-info">+8</span></div></div>
          <div class="col-6"><div class="cp-rule-chip"><span class="cp-muted">Maiden</span><span class="badge bg-light bg-opacity-10 text-white">+12</span></div></div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php if ($isPlayer && $player): ?>
  <div class="cp-card p-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
      <div class="d-flex align-items-center gap-3">
        <?php if (!empty($player['photo_path'])): ?>
          <img class="player-photo" style="width:64px;height:64px;border-radius:16px;" src="<?= h($player['photo_path']) ?>" alt="">
        <?php else: ?>
          <div class="d-flex align-items-center justify-content-center cp-muted border border-secondary rounded-3" style="width:64px;height:64px;">—</div>
        <?php endif; ?>
        <div>
          <div class="fw-bold fs-5"><?= h($player['full_name'] ?? '') ?></div>
          <div class="small cp-muted">Team: <?= $myTeam ? h($myTeam['team_name']) : 'Not set yet' ?></div>
        </div>
      </div>
      <div class="d-flex flex-wrap gap-3 align-items-center">
        <div class="text-center px-3">
          <div class="cp-muted small">Points</div>
          <div class="fw-bold fs-5"><?= (int)($player['total_points'] ?? 0) ?></div>
        </div>
        <div class="text-center px-3">
          <div class="cp-muted small">Rank</div>
          <div class="fw-bold fs-5"><?= $rank ? ('#' . (int)$rank) : '—' ?></div>
        </div>
        <a class="btn btn-cp" href="player_dashboard.php">Open full dashboard</a>
      </div>
    </div>
  </div>
<?php endif; ?>

<div class="row g-3 mb-4">
  <div class="col-12">
    <h2 class="h4 fw-bold mb-3">Match centre</h2>
  </div>
  <div class="col-lg-7">
    <div class="cp-card p-3 p-md-4 h-100">
      <div class="d-flex justify-content-between align-items-end mb-2">
        <div>
          <div class="fw-bold">Live match scores</div>
          <div class="cp-muted small">Today’s matches with score data entered.</div>
        </div>
      </div>
      <?php if (!$liveMatches): ?>
        <div class="cp-muted py-4 text-center">
          <div class="mb-2">No live matches right now.</div>
          <a class="btn btn-sm btn-cp px-3" href="match_scoreboard.php?demo=1">
            <i class="fas fa-vr-cardboard me-1"></i> Launch 3D Stadium Showcase
          </a>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0">
            <thead>
              <tr>
                <th>Match</th>
                <th>Date</th>
                <th>MoM</th>
                <th class="text-end">Players</th>
                <th class="text-end"></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($liveMatches as $m): ?>
                <tr>
                  <td>
                    <div class="fw-semibold"><?= h($m['match_name']) ?></div>
                    <div class="small cp-muted">
                      <?= h($m['tournament_name'] ?? '—') ?><?= !empty($m['venue']) ? ' • ' . h($m['venue']) : '' ?>
                    </div>
                  </td>
                  <td class="cp-muted"><?= h($m['match_date']) ?></td>
                  <td>
                    <div class="fw-semibold"><?= h($m['mom_name'] ?? '') ?: 'Not decided' ?></div>
                    <div class="small cp-muted">Points: <?= (int)($m['man_of_match_points'] ?? 0) ?></div>
                  </td>
                  <td class="text-end cp-muted"><?= (int)($m['stats_players'] ?? 0) ?></td>
                  <td class="text-end">
                    <a class="btn btn-sm btn-cp px-3" href="match_scoreboard.php?match_id=<?= (int)$m['id'] ?>"><i class="fas fa-satellite-dish me-1"></i> Live Scoreboard</a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="cp-card p-3 p-md-4 h-100">
      <div class="mb-2">
        <div class="fw-bold">Upcoming matches</div>
        <div class="cp-muted small">Scheduled after today.</div>
      </div>
      <?php if (!$upcomingMatches): ?>
        <div class="cp-muted py-4 text-center">No upcoming matches yet.</div>
      <?php else: ?>
        <div class="vstack gap-3">
          <?php foreach ($upcomingMatches as $m): ?>
            <div class="cp-card p-3 border border-secondary-subtle">
              <div class="d-flex justify-content-between align-items-start gap-2">
                <div>
                  <div class="fw-semibold"><?= h($m['match_name']) ?></div>
                  <div class="small cp-muted">
                    <?= h($m['tournament_name'] ?? '—') ?><?= !empty($m['venue']) ? ' • ' . h($m['venue']) : '' ?>
                  </div>
                </div>
                <span class="badge cp-badge rounded-pill">#<?= (int)$m['id'] ?></span>
              </div>
              <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top border-secondary">
                <div class="small"><span class="cp-muted">Date</span> <span class="fw-semibold ms-1"><?= h($m['match_date']) ?></span></div>
                <a class="btn btn-sm btn-outline-success" href="match.php?id=<?= (int)$m['id'] ?>">Scorecard</a>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="row g-3 mb-4">
  <div class="col-12">
    <h2 class="h4 fw-bold mb-2">Explore CricketPoints</h2>
  </div>
  <div class="col-6 col-md-4 col-lg-2">
    <a href="tournament.php" class="text-decoration-none">
      <div class="cp-card p-3 text-center h-100 border border-secondary-subtle">
        <i class="fas fa-sitemap fs-4 text-success mb-2"></i>
        <div class="fw-semibold text-white small">Tournament Hub</div>
      </div>
    </a>
  </div>
  <div class="col-6 col-md-4 col-lg-2">
    <a href="points_table.php" class="text-decoration-none">
      <div class="cp-card p-3 text-center h-100 border border-secondary-subtle">
        <i class="fas fa-table fs-4 text-info mb-2"></i>
        <div class="fw-semibold text-white small">Points &amp; NRR</div>
      </div>
    </a>
  </div>
  <div class="col-6 col-md-4 col-lg-2">
    <a href="records.php" class="text-decoration-none">
      <div class="cp-card p-3 text-center h-100 border border-secondary-subtle">
        <i class="fas fa-trophy fs-4 text-warning mb-2"></i>
        <div class="fw-semibold text-white small">Records</div>
      </div>
    </a>
  </div>
  <div class="col-6 col-md-4 col-lg-2">
    <a href="compare_players.php" class="text-decoration-none">
      <div class="cp-card p-3 text-center h-100 border border-secondary-subtle">
        <i class="fas fa-balance-scale fs-4 text-primary mb-2"></i>
        <div class="fw-semibold text-white small">Compare Players</div>
      </div>
    </a>
  </div>
  <div class="col-6 col-md-4 col-lg-2">
    <a href="head_to_head.php" class="text-decoration-none">
      <div class="cp-card p-3 text-center h-100 border border-secondary-subtle">
        <i class="fas fa-user-friends fs-4 text-danger mb-2"></i>
        <div class="fw-semibold text-white small">Head-to-Head</div>
      </div>
    </a>
  </div>
  <div class="col-6 col-md-4 col-lg-2">
    <a href="match_scoreboard.php?demo=1" class="text-decoration-none">
      <div class="cp-card p-3 text-center h-100 border border-success border-opacity-50">
        <i class="fas fa-vr-cardboard fs-4 text-success mb-2"></i>
        <div class="fw-semibold text-white small">3D Stadium Demo</div>
      </div>
    </a>
  </div>
</div>

<div class="row g-3">
  <div class="col-md-4">
    <div class="cp-card p-4 h-100">
      <div class="fw-bold mb-2">Players</div>
      <div class="cp-muted">Register, login, view your match-by-match performance, total points and rank.</div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="cp-card p-4 h-100">
      <div class="fw-bold mb-2">Admin</div>
      <div class="cp-muted">Add players, create matches, enter performance stats and upload player photos.</div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="cp-card p-4 h-100">
      <div class="fw-bold mb-2">Man of the Match</div>
      <div class="cp-muted">Automatically selected per match by highest points.</div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>

