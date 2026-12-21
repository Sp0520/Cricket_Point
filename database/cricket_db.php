<?php
declare(strict_types=1);

if (!function_exists('db')) {
    require_once dirname(__DIR__) . '/config.php';
}

/**
 * Cricket Database Utility Functions
 * Handles all cricket-specific database operations
 */

function get_team_players(int $team_id): array
{
    $st = db()->prepare("
        SELECT p.id, p.full_name
        FROM players p
        JOIN team_players tp ON tp.player_id = p.id
        WHERE tp.team_id = :team_id
        ORDER BY p.full_name
    ");
    $st->execute([':team_id' => $team_id]);
    return $st->fetchAll();
}

function get_match_details(int $match_id): ?array
{
    $st = db()->prepare("
        SELECT m.*, 
               bt.team_name as batting_team_name,
               bwt.team_name as bowling_team_name
        FROM matches m
        LEFT JOIN teams bt ON bt.id = m.batting_team_id
        LEFT JOIN teams bwt ON bwt.id = m.bowling_team_id
        WHERE m.id = :match_id
    ");
    $st->execute([':match_id' => $match_id]);
    $match = $st->fetch();
    if (!$match) {
        return null;
    }

    $match['striker_name'] = null;
    $match['non_striker_name'] = null;
    $match['bowler_name'] = null;

    // Separate queries avoid subqueries inside JOIN ON clauses (unsupported in TiDB).
    $batSt = db()->prepare("
        SELECT striker.full_name as striker_name,
               non_striker.full_name as non_striker_name
        FROM ball_by_ball b
        LEFT JOIN players striker ON striker.id = b.striker_id
        LEFT JOIN players non_striker ON non_striker.id = b.non_striker_id
        WHERE b.match_id = :match_id
        ORDER BY b.over_number DESC, b.ball_number DESC
        LIMIT 1
    ");
    $batSt->execute([':match_id' => $match_id]);
    $latestBatsmen = $batSt->fetch();
    if ($latestBatsmen) {
        $match['striker_name'] = $latestBatsmen['striker_name'];
        $match['non_striker_name'] = $latestBatsmen['non_striker_name'];
    }

    $bowlSt = db()->prepare("
        SELECT bowler.full_name as bowler_name
        FROM ball_by_ball b
        LEFT JOIN players bowler ON bowler.id = b.bowler_id
        WHERE b.match_id = :match_id
        ORDER BY b.id DESC
        LIMIT 1
    ");
    $bowlSt->execute([':match_id' => $match_id]);
    $latestBowler = $bowlSt->fetch();
    if ($latestBowler) {
        $match['bowler_name'] = $latestBowler['bowler_name'];
    }

    return $match;
}

function get_match_score(int $match_id, int $innings = 1): array
{
    $st = db()->prepare("
        SELECT 
            SUM(total_runs) as total_runs,
            COUNT(CASE WHEN is_wicket = 1 THEN 1 END) as wickets,
            MAX(over_number) as overs_completed,
            MAX(ball_number) as balls_in_over
        FROM ball_by_ball
        WHERE match_id = :match_id AND innings = :innings
    ");
    $st->execute([':match_id' => $match_id, ':innings' => $innings]);
    $result = $st->fetch() ?: [
        'total_runs' => 0,
        'wickets' => 0,
        'overs_completed' => 0,
        'balls_in_over' => 0
    ];
    return $result;
}

function get_batsman_stats(int $match_id, int $player_id, int $innings = 1): array
{
    $st = db()->prepare("
        SELECT pms.*
        FROM player_match_stats pms
        WHERE pms.match_id = :match_id 
            AND pms.player_id = :player_id
            AND pms.innings_number = :innings
    ");
    $st->execute([
        ':match_id' => $match_id,
        ':player_id' => $player_id,
        ':innings' => $innings
    ]);
    return $st->fetch() ?: [
        'runs' => 0,
        'balls_faced' => 0,
        'fours' => 0,
        'sixes' => 0,
        'strike_rate' => 0,
        'is_out' => 0
    ];
}

function get_bowler_stats(int $match_id, int $player_id, int $innings = 1): array
{
    $st = db()->prepare("
        SELECT pms.*
        FROM player_match_stats pms
        WHERE pms.match_id = :match_id 
            AND pms.player_id = :player_id
            AND pms.innings_number = :innings
    ");
    $st->execute([
        ':match_id' => $match_id,
        ':player_id' => $player_id,
        ':innings' => $innings
    ]);
    return $st->fetch() ?: [
        'balls_bowled' => 0,
        'runs_conceded' => 0,
        'wickets' => 0,
        'economy' => 0,
        'maiden_overs' => 0
    ];
}

function get_last_6_balls(int $match_id, int $innings = 1): array
{
    $st = db()->prepare("
        SELECT bbb.*, 
               striker.full_name as striker_name,
               bowler.full_name as bowler_name
        FROM ball_by_ball bbb
        LEFT JOIN players striker ON striker.id = bbb.striker_id
        LEFT JOIN players bowler ON bowler.id = bbb.bowler_id
        WHERE bbb.match_id = :match_id AND bbb.innings = :innings
        ORDER BY bbb.id DESC
        LIMIT 6
    ");
    $st->execute([':match_id' => $match_id, ':innings' => $innings]);
    return array_reverse($st->fetchAll() ?: []);
}

function get_batting_lineup(int $team_id, int $match_id, int $innings = 1): array
{
    $st = db()->prepare("
        SELECT 
            p.id, p.full_name,
            pms.runs, pms.balls_faced, pms.fours, pms.sixes,
            pms.is_out,
            COALESCE(pms.strike_rate, 0) as strike_rate
        FROM players p
        JOIN team_players tp ON tp.player_id = p.id
        LEFT JOIN player_match_stats pms ON (
            pms.match_id = :match_id 
            AND pms.player_id = p.id
            AND pms.innings_number = :innings
        )
        WHERE tp.team_id = :team_id
        ORDER BY CASE WHEN pms.runs IS NOT NULL THEN 0 ELSE 1 END,
                 pms.runs DESC
    ");
    $st->execute([
        ':team_id' => $team_id,
        ':match_id' => $match_id,
        ':innings' => $innings
    ]);
    return $st->fetchAll() ?: [];
}

function get_bowling_lineup(int $team_id, int $match_id, int $innings = 1): array
{
    $st = db()->prepare("
        SELECT 
            p.id, p.full_name,
            COALESCE(pms.balls_bowled, 0) as balls_bowled,
            COALESCE(pms.runs_conceded, 0) as runs_conceded,
            COALESCE(pms.wickets, 0) as wickets,
            COALESCE(pms.economy, 0) as economy,
            COALESCE(pms.maiden_overs, 0) as maiden_overs
        FROM players p
        JOIN team_players tp ON tp.player_id = p.id
        LEFT JOIN player_match_stats pms ON (
            pms.match_id = :match_id 
            AND pms.player_id = p.id
            AND pms.innings_number = :innings
        )
        WHERE tp.team_id = :team_id
        ORDER BY COALESCE(pms.balls_bowled, 0) DESC
    ");
    $st->execute([
        ':team_id' => $team_id,
        ':match_id' => $match_id,
        ':innings' => $innings
    ]);
    return $st->fetchAll() ?: [];
}

function record_ball(
    int $match_id,
    int $innings,
    int $over_number,
    int $ball_number,
    int $bowler_id,
    int $striker_id,
    int $non_striker_id,
    int $runs_off_bat,
    string $extra_type = 'none',
    int $extra_runs = 0,
    bool $is_wicket = false,
    string $wicket_type = 'none',
    ?int $fielder_id = null,
    ?float $shot_angle = null,
    ?float $shot_distance = null,
    ?float $pitch_x = null,
    ?float $pitch_y = null,
    ?string $commentary = null
): ?int
{
    $is_legal = 1;
    $total_runs = $runs_off_bat + $extra_runs;

    if ($extra_type !== 'none') {
        $is_legal = ($extra_type === 'bye' || $extra_type === 'leg_bye') ? 1 : 0;
    }

    $pdo = db();
    $hasSpatial = has_table_column($pdo, 'ball_by_ball', 'shot_angle');

    if ($hasSpatial) {
        $st = $pdo->prepare("
            INSERT INTO ball_by_ball (
                match_id, innings, over_number, ball_number,
                bowler_id, striker_id, non_striker_id,
                runs_off_bat, extras, extra_type,
                is_wicket, wicket_type, fielder_id,
                total_runs, is_legal,
                shot_angle, shot_distance, pitch_x, pitch_y, commentary
            ) VALUES (
                :match_id, :innings, :over_number, :ball_number,
                :bowler_id, :striker_id, :non_striker_id,
                :runs_off_bat, :extra_runs, :extra_type,
                :is_wicket, :wicket_type, :fielder_id,
                :total_runs, :is_legal,
                :shot_angle, :shot_distance, :pitch_x, :pitch_y, :commentary
            )
        ");
        $st->execute([
            ':match_id' => $match_id,
            ':innings' => $innings,
            ':over_number' => $over_number,
            ':ball_number' => $ball_number,
            ':bowler_id' => $bowler_id,
            ':striker_id' => $striker_id,
            ':non_striker_id' => $non_striker_id,
            ':runs_off_bat' => $runs_off_bat,
            ':extra_runs' => $extra_runs,
            ':extra_type' => $extra_type,
            ':is_wicket' => $is_wicket ? 1 : 0,
            ':wicket_type' => $wicket_type,
            ':fielder_id' => $fielder_id,
            ':total_runs' => $total_runs,
            ':is_legal' => $is_legal,
            ':shot_angle' => $shot_angle,
            ':shot_distance' => $shot_distance,
            ':pitch_x' => $pitch_x,
            ':pitch_y' => $pitch_y,
            ':commentary' => $commentary,
        ]);
    } else {
        $st = $pdo->prepare("
            INSERT INTO ball_by_ball (
                match_id, innings, over_number, ball_number,
                bowler_id, striker_id, non_striker_id,
                runs_off_bat, extras, extra_type,
                is_wicket, wicket_type, fielder_id,
                total_runs, is_legal
            ) VALUES (
                :match_id, :innings, :over_number, :ball_number,
                :bowler_id, :striker_id, :non_striker_id,
                :runs_off_bat, :extra_runs, :extra_type,
                :is_wicket, :wicket_type, :fielder_id,
                :total_runs, :is_legal
            )
        ");
        $st->execute([
            ':match_id' => $match_id,
            ':innings' => $innings,
            ':over_number' => $over_number,
            ':ball_number' => $ball_number,
            ':bowler_id' => $bowler_id,
            ':striker_id' => $striker_id,
            ':non_striker_id' => $non_striker_id,
            ':runs_off_bat' => $runs_off_bat,
            ':extra_runs' => $extra_runs,
            ':extra_type' => $extra_type,
            ':is_wicket' => $is_wicket ? 1 : 0,
            ':wicket_type' => $wicket_type,
            ':fielder_id' => $fielder_id,
            ':total_runs' => $total_runs,
            ':is_legal' => $is_legal,
        ]);
    }

    return $pdo->lastInsertId() ? (int)$pdo->lastInsertId() : null;
}

function has_table_column(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $st = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
        $cache[$key] = ($st && $st->rowCount() > 0);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function get_next_ball_position(int $match_id, int $innings): array
{
    // Count only legal deliveries to avoid nested MAX() SQL error in MySQL.
    $st = db()->prepare("
        SELECT COUNT(*) AS legal_balls
        FROM ball_by_ball
        WHERE match_id = :match_id AND innings = :innings AND is_legal = 1
    ");
    $st->execute([':match_id' => $match_id, ':innings' => $innings]);
    $legalBalls = (int)($st->fetchColumn() ?: 0);

    return [
        'over_number' => intdiv($legalBalls, 6),
        'ball_number' => ($legalBalls % 6) + 1,
    ];
}
