<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/repo.php';

$matchId = (int)($_GET['id'] ?? 0);
if ($matchId <= 0) {
    http_response_code(404);
    echo 'Match not found';
    exit;
}

$match = fetch_match_with_tournament($matchId);
if (!$match) {
    http_response_code(404);
    echo 'Match not found';
    exit;
}

$scorecard = fetch_match_scorecard($matchId);
$dismissalMap = [];
if (!empty($match['gully_state'])) {
    $gs = json_decode((string)$match['gully_state'], true);
    if (is_array($gs)) {
        if (is_array($gs['innings1_summary']['dismissals'] ?? null)) {
            foreach ($gs['innings1_summary']['dismissals'] as $k => $v) $dismissalMap[(int)$k] = (string)$v;
        }
        if (is_array($gs['dismissals'] ?? null)) {
            foreach ($gs['dismissals'] as $k => $v) $dismissalMap[(int)$k] = (string)$v;
        }
    }
}

$activePlayerId = null;
if (is_logged_in()) {
    $u = current_user();
    if (($u['role'] ?? '') === 'player' && !empty($u['player_id'])) {
        $activePlayerId = (int)$u['player_id'];
    }
}

require_once __DIR__ . '/header.php';
?>

<div class="cp-card p-4 p-md-5 mb-4">
  <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
    <div>
      <div class="cp-section-label"><i class="fas fa-clipboard-list me-1"></i> Match Scorecard</div>
      <h2 class="fw-bold mb-1"><?= h($match['match_name']) ?></h2>
      <div class="cp-muted small">
        <?= h($match['tournament_name'] ?? '—') ?><?= !empty($match['venue']) ? ' • ' . h($match['venue']) : '' ?>
      </div>
      <div class="cp-muted small">Date: <?= h($match['match_date']) ?></div>
      <?php if (!empty($match['result_summary'])): ?>
        <div class="mt-2"><span class="badge bg-success bg-opacity-25 text-success border border-success border-opacity-50 px-3 py-1"><i class="fas fa-trophy me-1"></i><?= h((string)$match['result_summary']) ?></span></div>
      <?php endif; ?>
    </div>
    <div class="text-end">
      <div class="cp-muted small mb-1">Man of the Match</div>
      <div class="fw-semibold"><?= h($match['mom_name'] ?? '') ?: 'Not decided' ?></div>
      <div class="cp-muted small">MoM Points: <?= (int)($match['man_of_match_points'] ?? 0) ?></div>
    </div>
  </div>
  <hr class="border-secondary my-4">

  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div class="cp-muted small">
      <?= count($scorecard) ? ('Scorecard available for ' . count($scorecard) . ' players.') : 'No score data entered yet.' ?>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-sm btn-cp" href="match_scoreboard.php?match_id=<?= (int)$matchId ?>"><i class="fas fa-vr-cardboard me-1"></i>3D Live Scoreboard</a>
      <a class="btn btn-sm btn-outline-warning" href="fantasy.php?match_id=<?= (int)$matchId ?>"><i class="fas fa-gamepad me-1"></i>Fantasy XI</a>
      <a class="btn btn-sm btn-outline-warning" href="wagon_wheel.php?match_id=<?= (int)$matchId ?>"><i class="fas fa-crosshairs me-1"></i>Wagon Wheel</a>
      <a class="btn btn-sm btn-outline-info" href="share_card.php?match_id=<?= (int)$matchId ?>"><i class="fas fa-share-alt me-1"></i>Share Card PNG</a>
      <a class="btn btn-sm btn-outline-success" href="match_report.php?match_id=<?= (int)$matchId ?>" target="_blank"><i class="fas fa-file-pdf me-1"></i>PDF Report</a>
      <a class="btn btn-sm btn-outline-light" href="export.php?type=scorecard&match_id=<?= (int)$matchId ?>"><i class="fas fa-file-csv me-1"></i>CSV</a>
    </div>
  </div>
</div>

<div class="cp-card p-3 p-md-4">
  <?php if (!$scorecard): ?>
    <div class="cp-muted py-4 text-center">No player stats on file for this match yet.</div>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr>
            <th>Player</th>
            <th class="text-end">Runs</th>
            <th class="text-end">4s</th>
            <th class="text-end">6s</th>
            <th class="text-end">Wkts</th>
            <th class="text-end">Catches</th>
            <th class="text-end">Runouts</th>
            <th class="text-end">Stump</th>
            <th class="text-end">Maidens</th>
            <th class="text-end">Points</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($scorecard as $s): ?>
            <?php $isMe = $activePlayerId !== null && (int)$s['player_id'] === $activePlayerId; ?>
            <tr<?= $isMe ? ' style="background: rgba(21,209,122,.10);"' : '' ?>>
              <td>
                <div class="d-flex align-items-center gap-3">
                  <?php if (!empty($s['photo_path'])): ?>
                    <img class="player-photo" style="width:44px;height:44px;border-radius:12px;" src="<?= h(url_for((string)$s['photo_path'])) ?>" alt="photo">
                  <?php else: ?>
                    <div class="player-photo d-flex align-items-center justify-content-center cp-muted" style="width:44px;height:44px;border-radius:12px;">N/A</div>
                  <?php endif; ?>
                  <div>
                    <div class="fw-semibold"><?= h($s['full_name']) ?></div>
                    <?php $dText = $dismissalMap[(int)$s['player_id']] ?? ''; ?>
                    <?php if ($dText !== ''): ?>
                      <div class="small text-danger"><?= h($dText) ?></div>
                    <?php elseif (!empty($s['is_out'])): ?>
                      <div class="small cp-muted">out</div>
                    <?php endif; ?>
                    <?php if ($isMe): ?><div class="small cp-muted">You</div><?php endif; ?>
                  </div>
                </div>
              </td>
              <td class="text-end"><?= (int)$s['runs'] ?></td>
              <td class="text-end"><?= (int)$s['fours'] ?></td>
              <td class="text-end"><?= (int)$s['sixes'] ?></td>
              <td class="text-end"><?= (int)$s['wickets'] ?></td>
              <td class="text-end"><?= (int)$s['catches'] ?></td>
              <td class="text-end"><?= (int)$s['runouts'] ?></td>
              <td class="text-end"><?= (int)$s['stumpings'] ?></td>
              <td class="text-end"><?= (int)$s['maiden_overs'] ?></td>
              <td class="text-end fw-bold"><?= (int)$s['points'] ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>

