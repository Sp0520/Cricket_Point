<?php
declare(strict_types=1);

/**
 * Bridge & Migration Utility: Convert legacy `matches.gully_state` JSON
 * ball history into unified `ball_by_ball` rows (idempotent per match).
 * Accessible from CLI or by logged-in Admin.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/database/cricket_db.php';

if (PHP_SAPI !== 'cli') {
    require_admin();
    header('Content-Type: text/plain; charset=utf-8');
}

$pdo = db();
$matches = $pdo->query('SELECT id, match_name, gully_state FROM matches WHERE gully_state IS NOT NULL')->fetchAll() ?: [];
$converted = 0;
$skipped = 0;
$ballsInserted = 0;

foreach ($matches as $m) {
    $mid = (int)$m['id'];
    $chk = $pdo->prepare('SELECT COUNT(*) FROM ball_by_ball WHERE match_id = :mid');
    $chk->execute([':mid' => $mid]);
    if ((int)$chk->fetchColumn() > 0) {
        $skipped++;
        continue;
    }

    $gs = json_decode((string)$m['gully_state'], true);
    if (!is_array($gs) || empty($gs['recent_balls']) || !is_array($gs['recent_balls'])) {
        $skipped++;
        continue;
    }

    $strikerId = (int)($gs['striker_id'] ?? 0) ?: null;
    $nonStrikerId = (int)($gs['non_striker_id'] ?? 0) ?: null;
    $bowlerId = (int)($gs['bowler_id'] ?? 0) ?: null;
    $inn = max(1, (int)($gs['innings'] ?? 1));
    $legalBall = 0;
    $insCount = 0;

    $ins = $pdo->prepare('
        INSERT INTO ball_by_ball (
            match_id, innings, over_number, ball_number,
            bowler_id, striker_id, non_striker_id,
            runs_off_bat, extras, extra_type,
            is_wicket, wicket_type, total_runs, is_legal
        ) VALUES (
            :mid, :inn, :ov, :bl,
            :bw, :st, :ns,
            :rob, :ex, :et,
            :iw, :wt, :tot, :leg
        )
    ');

    foreach ($gs['recent_balls'] as $item) {
        $label = strtoupper(trim((string)($item['label'] ?? '0')));
        $runsOffBat = 0;
        $extras = 0;
        $extraType = 'none';
        $isWkt = 0;
        $wktType = 'none';
        $isLegal = 1;

        if ($label === 'W') {
            $isWkt = 1;
            $wktType = 'bowled';
        } elseif (strpos($label, 'WD') === 0) {
            $extraType = 'wide';
            $extras = 1;
            $isLegal = 0;
        } elseif (strpos($label, 'NB') === 0) {
            $extraType = 'no_ball';
            $extras = 1;
            $isLegal = 0;
        } elseif (is_numeric($label)) {
            $runsOffBat = (int)$label;
        }

        $ov = intdiv($legalBall, 6);
        $bl = ($legalBall % 6) + 1;

        $ins->execute([
            ':mid' => $mid, ':inn' => $inn, ':ov' => $ov, ':bl' => $bl,
            ':bw' => $bowlerId, ':st' => $strikerId, ':ns' => $nonStrikerId,
            ':rob' => $runsOffBat, ':ex' => $extras, ':et' => $extraType,
            ':iw' => $isWkt, ':wt' => $wktType, ':tot' => $runsOffBat + $extras, ':leg' => $isLegal,
        ]);
        if ($isLegal) $legalBall++;
        $insCount++;
        $ballsInserted++;
    }

    if ($insCount > 0) {
        $converted++;
        echo "Converted match #{$mid} ({$m['match_name']}): {$insCount} deliveries.\n";
    }
}

echo "Done. Matches converted: {$converted}, skipped: {$skipped}, total balls inserted: {$ballsInserted}.\n";
