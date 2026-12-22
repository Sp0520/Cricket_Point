<?php
declare(strict_types=1);

/**
 * API: Get Match State
 * Returns current match scoreboard data for live updates
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../database/cricket_db.php';

header('Content-Type: application/json');

try {
    $pdo = db();
    $match_id = (int)($_GET['match_id'] ?? 0);
    $innings = (int)($_GET['innings'] ?? 1);

    if ($match_id <= 0) {
        throw new Exception('Invalid match ID');
    }

    $match = get_match_details($match_id);
    if (!$match) {
        throw new Exception('Match not found');
    }

    $score = get_match_score($match_id, $innings);
    $lastSixBalls = get_last_6_balls($match_id, $innings);
    $battingTeamId = (int)$match['batting_team_id'];
    $bowlingTeamId = (int)$match['bowling_team_id'];

    // Get all balls history for graphs and last ball details (include spatial coords if migrated)
    $hasSpatialCols = has_table_column($pdo, 'ball_by_ball', 'shot_angle');
    $spatialSelect = $hasSpatialCols
        ? ', shot_angle, shot_distance, pitch_x, pitch_y, commentary'
        : '';
    $stHistory = $pdo->prepare("
        SELECT id, over_number, ball_number, bowler_id, striker_id, non_striker_id,
               runs_off_bat, extras, extra_type, total_runs, is_wicket, wicket_type{$spatialSelect}
        FROM ball_by_ball
        WHERE match_id = :match_id AND innings = :innings
        ORDER BY id ASC
    ");
    $stHistory->execute([':match_id' => $match_id, ':innings' => $innings]);
    $historyBalls = $stHistory->fetchAll() ?: [];

    // Prefer gully_state as the live source of truth when live_score_board.php is actively scoring
    // (keeps Wides, No Balls, Free Hits, Run Outs, Caught Out & Undos 100% synced even after the
    // best-effort bridge inserts rows into ball_by_ball).
    $gullyState = !empty($match['gully_state'])
        ? json_decode((string)$match['gully_state'], true)
        : null;
    $gullyActive = is_array($gullyState) && !empty($gullyState['started']) && (int)($gullyState['innings'] ?? 1) === $innings;
    $gullyHasScore = $gullyActive && (
        ((int)($gullyState['balls'] ?? 0) > 0) ||
        ((int)($gullyState['wickets'] ?? 0) > 0) ||
        ((int)($gullyState['runs'] ?? 0) > 0)
    );
    $useGullyState = (count($historyBalls) === 0) || $gullyHasScore;

    if ($useGullyState) {

        $gBatTeamId = is_array($gullyState) ? (int)($gullyState['batting_team_id'] ?? 0) : 0;
        $gBowlTeamId = is_array($gullyState) ? (int)($gullyState['bowling_team_id'] ?? 0) : 0;
        $gStrikerId = is_array($gullyState) ? (int)($gullyState['striker_id'] ?? 0) : 0;
        $gNonStrikerId = is_array($gullyState) ? (int)($gullyState['non_striker_id'] ?? 0) : 0;
        $gBowlerId = is_array($gullyState) ? (int)($gullyState['bowler_id'] ?? 0) : 0;
        $gHasPlay = is_array($gullyState) && (((int)($gullyState['balls'] ?? 0) > 0) || ((int)($gullyState['wickets'] ?? 0) > 0));

        $hasGullyPlayers = is_array($gullyState)
            && !empty($gullyState['started'])
            && $gBatTeamId > 0
            && $gBowlTeamId > 0
            && ($gHasPlay || ($gStrikerId > 0 && $gNonStrikerId > 0 && $gBowlerId > 0 && $gStrikerId !== $gNonStrikerId));

        if (!$hasGullyPlayers) {
            echo json_encode([
                'setup_complete' => false,
                'match_id' => $match_id,
                'match_name' => $match['match_name'],
                'status' => $match['status'] ?? 'setup',
                'message' => 'Match setup incomplete: toss, batsmen, and bowler must be selected before match score can load.',
            ]);
            exit;
        }

        $playerIds = array_values(array_unique(array_filter([$gStrikerId, $gNonStrikerId, $gBowlerId], static fn(int $id): bool => $id > 0)));
        $playerNames = [];
        if ($playerIds !== []) {
            $ph = implode(',', array_fill(0, count($playerIds), '?'));
            $stPlayers = $pdo->prepare("SELECT id, full_name FROM players WHERE id IN ($ph)");
            $stPlayers->execute($playerIds);
            foreach ($stPlayers->fetchAll() as $row) {
                $playerNames[(int)$row['id']] = (string)$row['full_name'];
            }
        }

        $teamIds = array_values(array_unique([$gBatTeamId, $gBowlTeamId]));
        $tph = implode(',', array_fill(0, count($teamIds), '?'));
        $stTeams = $pdo->prepare("SELECT id, team_name FROM teams WHERE id IN ($tph)");
        $stTeams->execute($teamIds);
        $teamNames = [];
        foreach ($stTeams->fetchAll() as $row) {
            $teamNames[(int)$row['id']] = (string)$row['team_name'];
        }

        $gRuns = (int)($gullyState['runs'] ?? 0);
        $gWickets = (int)($gullyState['wickets'] ?? 0);
        $gBalls = (int)($gullyState['balls'] ?? 0);
        $gInnings = (int)($gullyState['innings'] ?? $innings);
        $gTarget = (isset($gullyState['target']) && $gullyState['target'] !== null) ? (int)$gullyState['target'] : null;
        $gOversInt = intdiv($gBalls, 6);
        $gBallsRem = $gBalls % 6;
        $gOversDisp = "{$gOversInt}.{$gBallsRem}";
        $gRunRate = $gBalls > 0 ? round($gRuns / ($gBalls / 6), 2) : 0;

        $gOversLimit = max(1, (int)($match['overs_limit'] ?? $match['total_overs'] ?? 20));
        $gRunsNeeded = $gTarget !== null ? ($gTarget - $gRuns) : null;
        $gRrr = 0.00;
        if ($gInnings === 2 && $gTarget !== null) {
            $gBallsRemaining = max(0, ($gOversLimit * 6) - $gBalls);
            if ($gBallsRemaining > 0) {
                $gRrr = round(($gRunsNeeded / $gBallsRemaining) * 6, 2);
            } else {
                $gRrr = $gRunsNeeded > 0 ? 99.99 : 0.00;
            }
        }

        $gRecentBalls = is_array($gullyState['recent_balls'] ?? null) ? array_slice($gullyState['recent_balls'], -6) : [];
        $gLastSix = array_map(static function ($item) use ($playerNames, $gStrikerId, $gBowlerId): array {
            $label = (string)($item['label'] ?? '0');
            $type = (string)($item['type'] ?? 'dot');
            return [
                'display' => $label,
                'runs' => (int)$label,
                'is_wicket' => ($type === 'wicket'),
                'strike' => $playerNames[$gStrikerId] ?? '',
                'bowler' => $playerNames[$gBowlerId] ?? '',
            ];
        }, $gRecentBalls);

        $pStats = is_array($gullyState['player_stats'] ?? null) ? $gullyState['player_stats'] : [];
        $sStat = $pStats[(string)$gStrikerId] ?? [];
        $nsStat = $pStats[(string)$gNonStrikerId] ?? [];
        $bStat = $pStats[(string)$gBowlerId] ?? [];
        $bBalls = (int)($bStat['bowled_balls'] ?? 0);
        $bOvers = intdiv($bBalls, 6) . '.' . ($bBalls % 6);

        echo json_encode([
            'setup_complete' => true,
            'match_id' => $match_id,
            'match_name' => $match['match_name'],
            'status' => $match['status'] ?? 'live',
            'innings' => $gInnings,
            'is_free_hit' => !empty($gullyState['is_free_hit']),
            'field_setup' => $match['field_setup'] ?? 'normal',
            'last_ball_details' => is_array($gullyState['last_ball_details'] ?? null) ? $gullyState['last_ball_details'] : null,
            'graph_worm' => [],
            'graph_run_rate' => ['labels' => [], 'runs' => []],
            'batting_team' => [
                'id' => $gBatTeamId,
                'name' => $teamNames[$gBatTeamId] ?? ($match['batting_team_name'] ?? 'Batting Team')
            ],
            'bowling_team' => [
                'id' => $gBowlTeamId,
                'name' => $teamNames[$gBowlTeamId] ?? ($match['bowling_team_name'] ?? 'Bowling Team')
            ],
            'score' => [
                'total_runs' => $gRuns,
                'wickets' => $gWickets,
                'overs' => $gOversDisp,
                'run_rate' => $gRunRate,
                'target' => $gTarget,
                'runs_needed' => $gRunsNeeded,
                'required_run_rate' => $gRrr
            ],
            'batting_lineup' => get_batting_lineup($gBatTeamId, $match_id, $gInnings),
            'bowling_lineup' => get_bowling_lineup($gBowlTeamId, $match_id, $gInnings),
            'last_six_balls' => $gLastSix,
            'next_striker' => [
                'id' => $gStrikerId,
                'name' => $playerNames[$gStrikerId] ?? 'Striker',
                'runs' => (int)($sStat['runs'] ?? 0),
                'balls' => (int)($sStat['balls'] ?? 0)
            ],
            'non_striker' => [
                'id' => $gNonStrikerId,
                'name' => $playerNames[$gNonStrikerId] ?? 'Non-Striker',
                'runs' => (int)($nsStat['runs'] ?? 0),
                'balls' => (int)($nsStat['balls'] ?? 0)
            ],
            'bowler' => [
                'id' => $gBowlerId,
                'name' => $playerNames[$gBowlerId] ?? 'Bowler',
                'overs' => $bOvers,
                'wickets' => (int)($bStat['wickets'] ?? 0)
            ]
        ]);
        exit;
    }

    // Get batting lineup
    $battingLineup = get_batting_lineup($battingTeamId, $match_id, $innings);
    $bowlingLineup = get_bowling_lineup($bowlingTeamId, $match_id, $innings);

    // Format score
    $overs = (int)$score['overs_completed'];
    $balls = (int)$score['balls_in_over'];
    $oversDisplay = $balls > 0 ? "{$overs}.{$balls}" : "{$overs}.0";
    $runRate = 0;
    if ($score['overs_completed'] > 0 || ($score['overs_completed'] === 0 && $balls > 0)) {
        $totalOvers = $score['overs_completed'] + ($balls / 6);
        $runRate = $totalOvers > 0 ? round((int)$score['total_runs'] / $totalOvers, 2) : 0;
    }

    $lastBall = count($historyBalls) > 0 ? $historyBalls[count($historyBalls) - 1] : null;
    $lastBallDetails = null;
    if ($lastBall) {
        $lastBallDetails = [
            'id' => (int)$lastBall['id'],
            'over' => (int)$lastBall['over_number'],
            'ball' => (int)$lastBall['ball_number'],
            'runs' => (int)$lastBall['runs_off_bat'],
            'extras' => (int)$lastBall['extras'],
            'extra_type' => $lastBall['extra_type'],
            'total_runs' => (int)$lastBall['total_runs'],
            'is_wicket' => (bool)$lastBall['is_wicket'],
            'wicket_type' => $lastBall['wicket_type']
        ];
    }

    $cumulativeRuns = 0;
    $cumulativeWickets = 0;
    $graphData = [];
    foreach ($historyBalls as $b) {
        $cumulativeRuns += (int)$b['total_runs'];
        if ($b['is_wicket']) {
            $cumulativeWickets++;
        }
        $graphData[] = [
            'ball_display' => "{$b['over_number']}.{$b['ball_number']}",
            'cumulative_runs' => $cumulativeRuns,
            'wickets' => $cumulativeWickets,
            'runs_off_this_ball' => (int)$b['total_runs']
        ];
    }

    $runsPerOver = [];
    $overLabels = [];
    $overRunsTemp = 0;
    $currentOverNum = 0;
    foreach ($historyBalls as $b) {
        if ($b['over_number'] !== $currentOverNum) {
            $runsPerOver[] = $overRunsTemp;
            $overLabels[] = "Over " . ($currentOverNum + 1);
            $overRunsTemp = 0;
            $currentOverNum = $b['over_number'];
        }
        $overRunsTemp += (int)$b['total_runs'];
    }
    if (count($historyBalls) > 0) {
        $runsPerOver[] = $overRunsTemp;
        $overLabels[] = "Over " . ($currentOverNum + 1);
    }

    // Target & Required Run Rate calculations for second innings
    $target = null;
    $runsNeeded = null;
    $rrr = 0.00;
    if ($innings === 2) {
        $scoreInn1 = get_match_score($match_id, 1);
        $target = (int)$scoreInn1['total_runs'] + 1;
        $runsNeeded = $target - (int)$score['total_runs'];
        
        $stLimit = $pdo->prepare("SELECT total_overs FROM matches WHERE id = :id");
        $stLimit->execute([':id' => $match_id]);
        $matchLimit = $stLimit->fetch();
        $totalOversLimit = (int)($matchLimit['total_overs'] ?? 20);
        
        $ballsCompleted = ($overs * 6) + $balls;
        $totalBallsLimit = $totalOversLimit * 6;
        $ballsRemaining = max(0, $totalBallsLimit - $ballsCompleted);
        
        if ($ballsRemaining > 0) {
            $rrr = round(($runsNeeded / $ballsRemaining) * 6, 2);
        } else {
            $rrr = $runsNeeded > 0 ? 99.99 : 0.00;
        }
    }

    $activeStrikerId = (int)($lastBall['striker_id'] ?? $match['striker_id'] ?? 0);
    $activeNonStrikerId = (int)($lastBall['non_striker_id'] ?? $match['non_striker_id'] ?? 0);
    $activeBowlerId = (int)($lastBall['bowler_id'] ?? $match['bowler_id'] ?? 0);

    // Fall of Wickets timeline, Phase Breakdown (Powerplay / Middle / Death), and live Win Probability
    $fallOfWickets = [];
    $phases = [
        'powerplay' => ['label' => 'Powerplay', 'runs' => 0, 'wickets' => 0, 'balls' => 0],
        'middle' => ['label' => 'Middle', 'runs' => 0, 'wickets' => 0, 'balls' => 0],
        'death' => ['label' => 'Death', 'runs' => 0, 'wickets' => 0, 'balls' => 0],
    ];
    $totalOversMatch = max(1, (int)($match['overs_limit'] ?? $match['total_overs'] ?? 20));
    $ppEnd = max(1, (int)floor($totalOversMatch * 0.3));
    $midEnd = max($ppEnd + 1, (int)floor($totalOversMatch * 0.75));
    $runCum = 0;
    $wktCum = 0;
    foreach ($historyBalls as $b) {
        $ovNum = (int)($b['over_number'] ?? 0);
        $bRuns = (int)($b['total_runs'] ?? 0);
        $runCum += $bRuns;
        $isLegalB = !in_array((string)($b['extra_type'] ?? 'none'), ['wide', 'no_ball'], true);
        $phaseKey = $ovNum < $ppEnd ? 'powerplay' : ($ovNum < $midEnd ? 'middle' : 'death');
        $phases[$phaseKey]['runs'] += $bRuns;
        if ($isLegalB) $phases[$phaseKey]['balls']++;
        if (!empty($b['is_wicket'])) {
            $wktCum++;
            $phases[$phaseKey]['wickets']++;
            $fallOfWickets[] = [
                'wicket_no' => $wktCum,
                'score' => $runCum,
                'over' => ((int)$b['over_number']) . '.' . ((int)$b['ball_number']),
            ];
        }
    }
    foreach ($phases as &$ph) {
        $ph['overs'] = intdiv($ph['balls'], 6) . '.' . ($ph['balls'] % 6);
        $ph['run_rate'] = $ph['balls'] > 0 ? round($ph['runs'] / ($ph['balls'] / 6), 2) : 0.0;
    }
    unset($ph);

    // Simple heuristic Win Probability for batting team (0..100)
    $wicketsLost = (int)($score['wickets'] ?? 0);
    $wicketsLimit = max(1, (int)($match['wickets_limit'] ?? 10));
    if ($innings === 2 && $target !== null) {
        if ($runsNeeded !== null && $runsNeeded <= 0) {
            $winProbBat = 100;
        } elseif ($wicketsLost >= $wicketsLimit || (($overs * 6) + $balls) >= ($totalOversMatch * 6)) {
            $winProbBat = ($runsNeeded === 1) ? 50 : 0;
        } else {
            $wktsInHandRatio = ($wicketsLimit - $wicketsLost) / $wicketsLimit;
            $rateRatio = $rrr > 0 ? ($runRate / $rrr) : 2.0;
            $winProbBat = (int)round(min(97, max(3, (50 * min(1.8, $rateRatio) * (0.45 + 0.55 * $wktsInHandRatio)))));
        }
    } else {
        $parNow = max(1, (($overs * 6) + $balls) * (7.5 / 6));
        $scoringFactor = ((int)$score['total_runs']) / $parNow;
        $wktsInHand = ($wicketsLimit - $wicketsLost) / $wicketsLimit;
        $winProbBat = (int)round(min(90, max(10, 35 + ($scoringFactor * 22) + ($wktsInHand * 18) - 18)));
    }

    $response = [
        'setup_complete' => true,
        'match_id' => $match_id,
        'match_name' => $match['match_name'],
        'status' => $match['status'] ?? 'scheduled',
        'innings' => $innings,
        'field_setup' => $match['field_setup'] ?? 'normal',
        'last_ball_details' => $lastBallDetails,
        'fall_of_wickets' => $fallOfWickets,
        'phases' => array_values($phases),
        'win_probability' => [
            'batting_pct' => $winProbBat,
            'bowling_pct' => 100 - $winProbBat,
        ],
        'graph_worm' => $graphData,
        'graph_run_rate' => [
            'labels' => $overLabels,
            'runs' => $runsPerOver
        ],
        'batting_team' => [
            'id' => $battingTeamId,
            'name' => $match['batting_team_name']
        ],
        'bowling_team' => [
            'id' => $bowlingTeamId,
            'name' => $match['bowling_team_name']
        ],
        'score' => [
            'total_runs' => (int)$score['total_runs'],
            'wickets' => (int)$score['wickets'],
            'overs' => $oversDisplay,
            'run_rate' => $runRate,
            'target' => $target,
            'runs_needed' => $runsNeeded,
            'required_run_rate' => $rrr
        ],
        'batting_lineup' => $battingLineup,
        'bowling_lineup' => $bowlingLineup,
        'last_six_balls' => array_map(function ($ball) {
            return format_ball_display($ball);
        }, $lastSixBalls),
        'next_striker' => [
            'id' => $activeStrikerId ?: null,
            'name' => $match['striker_name'] ?? null,
            'runs' => (int)(get_batsman_stats((int)$match['id'], $activeStrikerId, $innings)['runs'] ?? 0),
            'balls' => (int)(get_batsman_stats((int)$match['id'], $activeStrikerId, $innings)['balls_faced'] ?? 0)
        ],
        'non_striker' => [
            'id' => $activeNonStrikerId ?: null,
            'name' => $match['non_striker_name'] ?? null,
            'runs' => (int)(get_batsman_stats((int)$match['id'], $activeNonStrikerId, $innings)['runs'] ?? 0),
            'balls' => (int)(get_batsman_stats((int)$match['id'], $activeNonStrikerId, $innings)['balls_faced'] ?? 0)
        ],
        'bowler' => [
            'id' => $activeBowlerId ?: null,
            'name' => $match['bowler_name'] ?? null,
            'overs' => get_bowler_overs_display((int)$match['id'], $activeBowlerId, $innings),
            'wickets' => (int)(get_bowler_stats((int)$match['id'], $activeBowlerId, $innings)['wickets'] ?? 0)
        ]
    ];

    echo json_encode($response);

} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

/**
 * Format ball display for timeline
 */
function format_ball_display(array $ball): array
{
    $display = '';
    $runs = (int)$ball['total_runs'];

    if ($ball['is_wicket']) {
        $display = 'W';
    } elseif ($ball['extra_type'] === 'wide') {
        $display = 'Wd';
    } elseif ($ball['extra_type'] === 'no_ball') {
        $display = 'Nb';
    } elseif ($ball['extra_type'] === 'bye') {
        $display = 'B' . ($runs > 0 ? $runs : '');
    } elseif ($ball['extra_type'] === 'leg_bye') {
        $display = 'Lb' . ($runs > 0 ? $runs : '');
    } else {
        $display = (string)$runs;
    }

    return [
        'display' => $display,
        'runs' => $runs,
        'is_wicket' => (bool)$ball['is_wicket'],
        'strike' => $ball['striker_name'] ?? '',
        'bowler' => $ball['bowler_name'] ?? ''
    ];
}

/**
 * Get bowler's overs in display format
 */
function get_bowler_overs_display(int $match_id, int $bowler_id, int $innings): string
{
    if ($bowler_id <= 0) return '';

    $st = db()->prepare("
        SELECT COALESCE(balls_bowled, 0) as balls_bowled
        FROM player_match_stats
        WHERE match_id = :match_id 
            AND player_id = :bowler_id
            AND innings_number = :innings
    ");
    $st->execute([
        ':match_id' => $match_id,
        ':bowler_id' => $bowler_id,
        ':innings' => $innings
    ]);
    $result = $st->fetch();
    $ballsBowled = (int)($result['balls_bowled'] ?? 0);
    $overs = intdiv($ballsBowled, 6);
    $balls = $ballsBowled % 6;
    return $balls > 0 ? "{$overs}.{$balls}" : "{$overs}.0";
}
