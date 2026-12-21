<?php
declare(strict_types=1);

/**
 * API: Wagon Wheel & Pitch Map Coordinates
 * Returns ball-by-ball shot angles/distances & pitch impact coordinates for a match.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../database/cricket_db.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $matchId = (int)($_GET['match_id'] ?? 0);
    $innings = (int)($_GET['innings'] ?? 1);
    $batterId = (int)($_GET['batter_id'] ?? 0);
    $bowlerId = (int)($_GET['bowler_id'] ?? 0);

    if ($matchId <= 0) {
        throw new Exception('Invalid match ID');
    }

    $pdo = db();
    $hasSpatial = has_table_column($pdo, 'ball_by_ball', 'shot_angle');
    if (!$hasSpatial) {
        echo json_encode([
            'ok' => true,
            'spatial_enabled' => false,
            'balls' => [],
            'message' => 'Run upgrade_20261221_full_upgrade.sql migration to enable spatial shot & pitch tracking.'
        ]);
        exit;
    }

    $where = ['b.match_id = :mid', 'b.innings = :inn'];
    $params = [':mid' => $matchId, ':inn' => $innings];
    if ($batterId > 0) {
        $where[] = 'b.striker_id = :bat';
        $params[':bat'] = $batterId;
    }
    if ($bowlerId > 0) {
        $where[] = 'b.bowler_id = :bowl';
        $params[':bowl'] = $bowlerId;
    }

    $sql = '
        SELECT b.id, b.over_number, b.ball_number,
               b.runs_off_bat, b.total_runs, b.extra_type, b.is_wicket, b.wicket_type,
               b.shot_angle, b.shot_distance, b.pitch_x, b.pitch_y, b.commentary,
               s.full_name AS striker_name,
               bw.full_name AS bowler_name
        FROM ball_by_ball b
        LEFT JOIN players s ON s.id = b.striker_id
        LEFT JOIN players bw ON bw.id = b.bowler_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY b.id ASC
    ';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll() ?: [];

    echo json_encode([
        'ok' => true,
        'spatial_enabled' => true,
        'balls' => $rows,
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
