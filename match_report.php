<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/lib/cricket_math.php';

$matchId = (int)($_GET['match_id'] ?? ($_GET['id'] ?? 0));
if ($matchId <= 0) {
    http_response_code(404);
    exit('Match not found.');
}

$match = fetch_match_with_tournament($matchId);
if (!$match) {
    http_response_code(404);
    exit('Match not found.');
}

$scorecard = fetch_match_scorecard($matchId);
$pdo = db();
$dismissalMap = [];
$gullyFallbackScore = null;
if (!empty($match['gully_state'])) {
    $gs = json_decode((string)$match['gully_state'], true);
    if (is_array($gs) && !empty($gs['started'])) {
        $gBalls = (int)($gs['balls'] ?? 0);
        $gullyFallbackScore = [
            'innings' => (int)($gs['innings'] ?? 1),
            'runs' => (int)($gs['runs'] ?? 0),
            'wkts' => (int)($gs['wickets'] ?? 0),
            'last_ov' => intdiv($gBalls, 6) . '.' . ($gBalls % 6),
        ];
        if (is_array($gs['innings1_summary']['dismissals'] ?? null)) {
            foreach ($gs['innings1_summary']['dismissals'] as $k => $v) $dismissalMap[(int)$k] = (string)$v;
        }
        if (is_array($gs['dismissals'] ?? null)) {
            foreach ($gs['dismissals'] as $k => $v) $dismissalMap[(int)$k] = (string)$v;
        }
    }
}

// Fetch innings summary & Fall of Wickets from ball_by_ball
$inningsSummary = [];
$fowByInnings = [1 => [], 2 => []];
try {
    $stB = $pdo->prepare('
        SELECT b.innings, b.over_number, b.ball_number, b.total_runs, b.is_wicket, b.wicket_type,
               p.full_name AS striker_name
        FROM ball_by_ball b
        LEFT JOIN players p ON p.id = b.striker_id
        WHERE b.match_id = :mid
        ORDER BY b.innings ASC, b.id ASC
    ');
    $stB->execute([':mid' => $matchId]);
    $balls = $stB->fetchAll() ?: [];

    foreach ($balls as $b) {
        $inn = (int)($b['innings'] ?? 1);
        if (!isset($inningsSummary[$inn])) {
            $inningsSummary[$inn] = ['runs' => 0, 'wkts' => 0, 'last_ov' => '0.0'];
        }
        $inningsSummary[$inn]['runs'] += (int)($b['total_runs'] ?? 0);
        $inningsSummary[$inn]['last_ov'] = ((int)$b['over_number']) . '.' . ((int)$b['ball_number']);
        if (!empty($b['is_wicket'])) {
            $inningsSummary[$inn]['wkts']++;
            $fowByInnings[$inn][] = [
                'wkt' => $inningsSummary[$inn]['wkts'],
                'score' => $inningsSummary[$inn]['runs'],
                'over' => $inningsSummary[$inn]['last_ov'],
                'player' => (string)($b['striker_name'] ?? 'Batsman'),
                'type' => str_replace('_', ' ', (string)($b['wicket_type'] ?? 'out')),
            ];
        }
    }
} catch (Throwable $e) {}
if (empty($inningsSummary) && $gullyFallbackScore !== null) {
    $inningsSummary[$gullyFallbackScore['innings']] = [
        'runs' => $gullyFallbackScore['runs'],
        'wkts' => $gullyFallbackScore['wkts'],
        'last_ov' => $gullyFallbackScore['last_ov'],
    ];
}

// Separate batters and bowlers for readability
$batters = array_filter($scorecard, static fn($r) => (int)($r['runs'] ?? 0) > 0 || (int)($r['balls_faced'] ?? 0) > 0 || (int)($r['fours'] ?? 0) > 0 || (int)($r['sixes'] ?? 0) > 0);
$bowlers = array_filter($scorecard, static fn($r) => (int)($r['wickets'] ?? 0) > 0 || (int)($r['balls_bowled'] ?? 0) > 0 || (int)($r['maiden_overs'] ?? 0) > 0);
usort($batters, static fn($a, $b) => (int)$b['runs'] <=> (int)$a['runs']);
usort($bowlers, static fn($a, $b) => (int)$b['wickets'] <=> (int)$a['wickets']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Match Report — <?= h((string)$match['match_name']) ?></title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
  <style>
    body { background: #eef2f5; color: #111827; font-family: 'Segoe UI', system-ui, sans-serif; }
    .report-sheet {
      max-width: 900px;
      margin: 24px auto;
      background: #ffffff;
      border-radius: 14px;
      padding: 36px 40px;
      box-shadow: 0 12px 38px rgba(0,0,0,0.08);
    }
    .report-header {
      border-bottom: 3px solid #0ea960;
      padding-bottom: 18px;
      margin-bottom: 24px;
    }
    .kpi-box {
      background: #f3f7f5;
      border: 1px solid #d1e7dc;
      border-radius: 10px;
      padding: 12px 16px;
    }
    .table th { font-size: .78rem; text-transform: uppercase; letter-spacing: .05em; color: #4b5563; background: #f9fafb; }
    @media print {
      body { background: #ffffff; }
      .report-sheet { box-shadow: none; margin: 0; max-width: 100%; padding: 14px 18px; border-radius: 0; }
      .no-print { display: none !important; }
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="no-print d-flex flex-wrap justify-content-between align-items-center gap-2 mx-auto mt-3" style="max-width:900px;">
      <a href="match.php?id=<?= $matchId ?>" class="btn btn-outline-dark btn-sm"><i class="fas fa-arrow-left me-1"></i> Back to Match</a>
      <div class="d-flex gap-2">
        <button type="button" id="copyWaBtn" onclick="copyWhatsAppSummary()" class="btn btn-outline-success btn-sm px-3"><i class="fab fa-whatsapp me-1"></i> Copy WhatsApp Summary</button>
        <button type="button" onclick="window.print()" class="btn btn-success btn-sm px-4"><i class="fas fa-print me-1"></i> Print / Save as PDF</button>
      </div>
    </div>

    <div class="report-sheet">
      <div class="report-header d-flex justify-content-between align-items-start flex-wrap gap-3">
        <div>
          <div class="text-success fw-bold small text-uppercase mb-1"><?= h(APP_NAME) ?> • Official Match Report</div>
          <h2 class="fw-bold mb-1"><?= h((string)$match['match_name']) ?></h2>
          <div class="text-muted small">
            <?= h((string)($match['tournament_name'] ?? 'Friendly Match')) ?>
            <?= !empty($match['venue']) ? ' • ' . h((string)$match['venue']) : '' ?>
            • <?= h((string)$match['match_date']) ?>
          </div>
          <?php if (!empty($match['result_summary'])): ?>
            <div class="mt-2 fw-semibold text-success"><i class="fas fa-trophy me-1"></i><?= h((string)$match['result_summary']) ?></div>
          <?php endif; ?>
        </div>
        <div class="text-end">
          <div class="kpi-box">
            <div class="small text-muted">Man of the Match</div>
            <div class="fw-bold fs-6"><?= h((string)($match['mom_name'] ?? 'Not decided')) ?></div>
            <div class="small text-success fw-semibold"><?= (int)($match['man_of_match_points'] ?? 0) ?> Fantasy Pts</div>
          </div>
        </div>
      </div>

      <?php if ($inningsSummary): ?>
        <div class="row g-3 mb-4">
          <?php foreach ($inningsSummary as $inn => $sum): ?>
            <div class="col-6">
              <div class="kpi-box d-flex justify-content-between align-items-center">
                <div class="fw-semibold">Innings <?= (int)$inn ?></div>
                <div class="fs-4 fw-bold"><?= (int)$sum['runs'] ?>/<?= (int)$sum['wkts'] ?> <span class="fs-6 text-muted fw-normal">(<?= h($sum['last_ov']) ?> ov)</span></div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <h5 class="fw-bold mb-2">Batting Highlights</h5>
      <div class="table-responsive mb-4">
        <table class="table table-sm table-bordered align-middle">
          <thead><tr><th>Batter</th><th class="text-end">Runs</th><th class="text-end">Balls</th><th class="text-end">4s</th><th class="text-end">6s</th><th class="text-end">SR</th></tr></thead>
          <tbody>
            <?php if (!$batters): ?><tr><td colspan="6" class="text-muted text-center">No batting data recorded.</td></tr><?php endif; ?>
            <?php foreach ($batters as $b): ?>
              <?php
                $bf = (int)($b['balls_faced'] ?? 0);
                $sr = $bf > 0 ? round(((int)$b['runs'] / $bf) * 100, 1) : 0.0;
              ?>
              <tr>
                <td class="fw-semibold">
                  <?= h((string)$b['full_name']) ?>
                  <?php $dText = $dismissalMap[(int)$b['player_id']] ?? ''; ?>
                  <?php if ($dText !== ''): ?>
                    <div class="small text-danger fw-normal"><?= h($dText) ?></div>
                  <?php elseif (!empty($b['is_out'])): ?>
                    <div class="small text-muted fw-normal">out</div>
                  <?php endif; ?>
                </td>
                <td class="text-end fw-bold"><?= (int)$b['runs'] ?></td>
                <td class="text-end"><?= $bf ?: '—' ?></td>
                <td class="text-end"><?= (int)$b['fours'] ?></td>
                <td class="text-end"><?= (int)$b['sixes'] ?></td>
                <td class="text-end"><?= $bf > 0 ? number_format($sr, 1) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <h5 class="fw-bold mb-2">Bowling Highlights</h5>
      <div class="table-responsive mb-4">
        <table class="table table-sm table-bordered align-middle">
          <thead><tr><th>Bowler</th><th class="text-end">Overs</th><th class="text-end">Runs</th><th class="text-end">Wkts</th><th class="text-end">Maidens</th><th class="text-end">Econ</th></tr></thead>
          <tbody>
            <?php if (!$bowlers): ?><tr><td colspan="6" class="text-muted text-center">No bowling data recorded.</td></tr><?php endif; ?>
            <?php foreach ($bowlers as $bw): ?>
              <?php
                $bb = (int)($bw['balls_bowled'] ?? 0);
                $rc = (int)($bw['runs_conceded'] ?? 0);
                $econ = $bb > 0 ? round($rc / ($bb / 6), 2) : 0.0;
              ?>
              <tr>
                <td class="fw-semibold"><?= h((string)$bw['full_name']) ?></td>
                <td class="text-end"><?= $bb > 0 ? cp_balls_to_overs_display($bb) : '—' ?></td>
                <td class="text-end"><?= $rc ?: '—' ?></td>
                <td class="text-end fw-bold"><?= (int)$bw['wickets'] ?></td>
                <td class="text-end"><?= (int)$bw['maiden_overs'] ?></td>
                <td class="text-end"><?= $bb > 0 ? number_format($econ, 2) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if (!empty($fowByInnings[1]) || !empty($fowByInnings[2])): ?>
        <h5 class="fw-bold mb-2">Fall of Wickets</h5>
        <div class="row g-3 mb-4">
          <?php foreach ([1, 2] as $inn): if (empty($fowByInnings[$inn])) continue; ?>
            <div class="col-12">
              <div class="small fw-bold text-muted mb-1">Innings <?= $inn ?></div>
              <div class="d-flex flex-wrap gap-2 small">
                <?php foreach ($fowByInnings[$inn] as $w): ?>
                  <span class="badge bg-light text-dark border">
                    <?= (int)$w['wkt'] ?>-<?= (int)$w['score'] ?> (<?= h($w['player']) ?>, <?= h($w['over']) ?>)
                  </span>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <h5 class="fw-bold mb-2">Full Fantasy Points &amp; Fielding Summary</h5>
      <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle">
          <thead><tr><th>Player</th><th class="text-end">Runs</th><th class="text-end">Wkts</th><th class="text-end">Catches</th><th class="text-end">Runouts</th><th class="text-end">Stump</th><th class="text-end">Total Pts</th></tr></thead>
          <tbody>
            <?php if (!$scorecard): ?><tr><td colspan="7" class="text-muted text-center">No stats available.</td></tr><?php endif; ?>
            <?php foreach ($scorecard as $s): ?>
              <tr>
                <td class="fw-semibold"><?= h((string)$s['full_name']) ?></td>
                <td class="text-end"><?= (int)$s['runs'] ?></td>
                <td class="text-end"><?= (int)$s['wickets'] ?></td>
                <td class="text-end"><?= (int)$s['catches'] ?></td>
                <td class="text-end"><?= (int)$s['runouts'] ?></td>
                <td class="text-end"><?= (int)$s['stumpings'] ?></td>
                <td class="text-end fw-bold text-success"><?= (int)$s['points'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="mt-4 pt-3 border-top d-flex justify-content-between small text-muted">
        <span>Generated by <?= h(APP_NAME) ?></span>
        <span>Printed on <?= date('Y-m-d H:i') ?></span>
      </div>
    </div>
  </div>
  <script>
  function copyWhatsAppSummary() {
    const lines = [
      <?= json_encode('MATCH REPORT: ' . (string)$match['match_name']) ?>,
      <?php if (!empty($match['result_summary'])): ?>
      <?= json_encode('Result: ' . (string)$match['result_summary']) ?>,
      <?php endif; ?>
      <?php foreach ($inningsSummary as $inn => $sum): ?>
      <?= json_encode("Innings {$inn}: {$sum['runs']}/{$sum['wkts']} ({$sum['last_ov']} ov)") ?>,
      <?php endforeach; ?>
      <?= json_encode('Man of the Match: ' . (string)($match['mom_name'] ?? 'TBD') . ' (' . (int)($match['man_of_match_points'] ?? 0) . ' pts)') ?>,
      <?php $topBatR = $batters ? reset($batters) : null; if ($topBatR): ?>
      <?= json_encode('Top Batter: ' . (string)$topBatR['full_name'] . ' - ' . (int)$topBatR['runs'] . ' runs') ?>,
      <?php endif; ?>
      <?php $topBowlR = $bowlers ? reset($bowlers) : null; if ($topBowlR): ?>
      <?= json_encode('Top Bowler: ' . (string)$topBowlR['full_name'] . ' - ' . (int)$topBowlR['wickets'] . ' wkts') ?>,
      <?php endif; ?>
      'Live Report: ' + window.location.href
    ];
    const text = lines.join('\n');
    const btn = document.getElementById('copyWaBtn');
    const done = () => { if (btn) { btn.innerHTML = '<i class="fas fa-check me-1"></i> Copied!'; setTimeout(() => { btn.innerHTML = '<i class="fab fa-whatsapp me-1"></i> Copy WhatsApp Summary'; }, 2000); } };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done).catch(() => {});
    } else {
      const ta = document.createElement('textarea');
      ta.value = text; document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); done(); } catch (e) {}
      document.body.removeChild(ta);
    }
  }
  </script>
</body>
</html>
