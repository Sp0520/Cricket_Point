<?php
declare(strict_types=1);

require_once __DIR__ . '/points_rules.php';

function calc_points(array $s, ?int $tournamentId = null): int
{
    $rulesCfg = cp_get_scoring_rules($tournamentId);
    $bd = cp_calculate_points_breakdown($s, $rulesCfg['rules']);
    return (int)$bd['total_pts'];
}

function clamp_nonneg_int($v): int
{
    $n = (int)$v;
    return $n < 0 ? 0 : $n;
}

/**
 * Sync live_score_board gully_state player stats into player_match_stats
 * and update matches.man_of_match_player_id / man_of_match_points.
 */
function sync_gully_state_to_stats(PDO $pdo, int $matchId, array $state): ?array
{
    if ($matchId <= 0 || empty($state['started'])) {
        return null;
    }

    $inningsDatasets = [];
    $currentInnings = (int)($state['innings'] ?? 1);

    if ($currentInnings === 2) {
        $inn1 = is_array($state['innings1_summary'] ?? null) ? $state['innings1_summary'] : [];
        if (is_array($inn1['player_stats'] ?? null) && !empty($inn1['player_stats'])) {
            $inningsDatasets[1] = [
                'stats' => $inn1['player_stats'],
                'out_ids' => is_array($inn1['out_player_ids'] ?? null) ? $inn1['out_player_ids'] : [],
            ];
        }
        if (is_array($state['player_stats'] ?? null) && !empty($state['player_stats'])) {
            $inningsDatasets[2] = [
                'stats' => $state['player_stats'],
                'out_ids' => is_array($state['out_player_ids'] ?? null) ? $state['out_player_ids'] : [],
            ];
        }
    } else {
        if (is_array($state['player_stats'] ?? null) && !empty($state['player_stats'])) {
            $inningsDatasets[1] = [
                'stats' => $state['player_stats'],
                'out_ids' => is_array($state['out_player_ids'] ?? null) ? $state['out_player_ids'] : [],
            ];
        }
    }

    if ($inningsDatasets !== []) {
        $upsertSt = $pdo->prepare("
            INSERT INTO player_match_stats (
                match_id, player_id, innings_number,
                runs, fours, sixes, wickets,
                catches, runouts, stumpings, maiden_overs,
                balls_faced, strike_rate, economy,
                balls_bowled, runs_conceded, is_out,
                fantasy_points, points
            ) VALUES (
                :mid, :pid, :inn,
                :runs, :fours, :sixes, :wkts,
                :catches, :runouts, :stumpings, 0,
                :bf, :sr, :econ,
                :bb, :rc, :is_out,
                :fp, :pts
            )
            ON DUPLICATE KEY UPDATE
                runs = VALUES(runs),
                fours = VALUES(fours),
                sixes = VALUES(sixes),
                wickets = VALUES(wickets),
                catches = VALUES(catches),
                runouts = VALUES(runouts),
                stumpings = VALUES(stumpings),
                balls_faced = VALUES(balls_faced),
                strike_rate = VALUES(strike_rate),
                economy = VALUES(economy),
                balls_bowled = VALUES(balls_bowled),
                runs_conceded = VALUES(runs_conceded),
                is_out = VALUES(is_out),
                fantasy_points = VALUES(fantasy_points),
                points = VALUES(points)
        ");

        foreach ($inningsDatasets as $innNum => $dataset) {
            $outIds = array_map('intval', $dataset['out_ids']);
            foreach ($dataset['stats'] as $pidKey => $ps) {
                $playerId = (int)$pidKey;
                if ($playerId <= 0 || !is_array($ps)) {
                    continue;
                }

                $runs = max(0, (int)($ps['runs'] ?? 0));
                $ballsFaced = max(0, (int)($ps['balls'] ?? 0));
                $fours = max(0, (int)($ps['fours'] ?? 0));
                $sixes = max(0, (int)($ps['sixes'] ?? 0));
                $wickets = max(0, (int)($ps['wickets'] ?? 0));
                $catches = max(0, (int)($ps['catches'] ?? 0));
                $runouts = max(0, (int)($ps['runouts'] ?? 0));
                $stumpings = max(0, (int)($ps['stumpings'] ?? 0));
                $ballsBowled = max(0, (int)($ps['bowled_balls'] ?? 0));
                $runsConceded = max(0, (int)($ps['runs_conceded'] ?? 0));
                $isOut = in_array($playerId, $outIds, true) ? 1 : 0;

                if (
                    $runs === 0 && $ballsFaced === 0 && $fours === 0 &&
                    $sixes === 0 && $wickets === 0 && $catches === 0 &&
                    $runouts === 0 && $stumpings === 0 && $ballsBowled === 0 &&
                    $runsConceded === 0 && $isOut === 0
                ) {
                    continue;
                }

                $strikeRate = $ballsFaced > 0 ? round(($runs / $ballsFaced) * 100, 2) : 0.00;
                $economy = $ballsBowled > 0 ? round($runsConceded / ($ballsBowled / 6), 2) : 0.00;
                $points = calc_points([
                    'runs' => $runs,
                    'fours' => $fours,
                    'sixes' => $sixes,
                    'wickets' => $wickets,
                    'catches' => $catches,
                    'runouts' => $runouts,
                    'stumpings' => $stumpings,
                    'balls_faced' => $ballsFaced,
                    'balls_bowled' => $ballsBowled,
                    'runs_conceded' => $runsConceded,
                    'is_out' => $isOut === 1,
                ]);

                $upsertSt->execute([
                    ':mid' => $matchId,
                    ':pid' => $playerId,
                    ':inn' => (int)$innNum,
                    ':runs' => $runs,
                    ':fours' => $fours,
                    ':sixes' => $sixes,
                    ':wkts' => $wickets,
                    ':catches' => $catches,
                    ':runouts' => $runouts,
                    ':stumpings' => $stumpings,
                    ':bf' => $ballsFaced,
                    ':sr' => $strikeRate,
                    ':econ' => $economy,
                    ':bb' => $ballsBowled,
                    ':rc' => $runsConceded,
                    ':is_out' => $isOut,
                    ':fp' => $points,
                    ':pts' => $points,
                ]);
            }
        }
    }

    $momSt = $pdo->prepare("
        SELECT s.player_id, p.full_name, SUM(s.points) AS total_pts
        FROM player_match_stats s
        JOIN players p ON p.id = s.player_id
        WHERE s.match_id = :mid
        GROUP BY s.player_id, p.full_name
        ORDER BY total_pts DESC, SUM(s.runs) DESC, SUM(s.wickets) DESC, s.player_id ASC
        LIMIT 1
    ");
    $momSt->execute([':mid' => $matchId]);
    $mom = $momSt->fetch();

    if ($mom) {
        $momPlayerId = (int)$mom['player_id'];
        $momPoints = (int)$mom['total_pts'];
        $upd = $pdo->prepare("
            UPDATE matches
            SET man_of_match_player_id = :pid,
                man_of_match_points = :pts
            WHERE id = :mid
        ");
        $upd->execute([
            ':pid' => $momPlayerId,
            ':pts' => $momPoints,
            ':mid' => $matchId,
        ]);

        return [
            'player_id' => $momPlayerId,
            'player_name' => (string)$mom['full_name'],
            'points' => $momPoints,
        ];
    }

    return null;
}

