<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/scoring.php';
require_once __DIR__ . '/database/cricket_db.php';

require_admin_or_organizer();

$pdo = db();

$isOrganizer = is_organizer_user();
$ownerId = organizer_owner_user_id();

/*
|--------------------------------------------------------------------------
| LOAD MATCHES
|--------------------------------------------------------------------------
*/
if ($isOrganizer && $ownerId !== null) {
    $st = $pdo->prepare("
        SELECT
            m.id,
            m.match_name,
            m.match_date,
            m.match_time,
            m.tournament_id,
            m.team_a_id,
            m.team_b_id,
            m.batting_team_id,
            m.bowling_team_id,
            m.overs_limit,
            m.wickets_limit,
            m.status,
            m.gully_state,
            m.man_of_match_player_id,
            m.man_of_match_points,
            ta.team_name AS team_a_name,
            tb.team_name AS team_b_name
        FROM matches m
        LEFT JOIN teams ta ON ta.id = m.team_a_id
        LEFT JOIN teams tb ON tb.id = m.team_b_id
        LEFT JOIN tournaments t ON t.id = m.tournament_id
        WHERE t.owner_user_id = :oid OR m.owner_user_id = :oid2
        ORDER BY m.match_date DESC, m.id DESC
    ");
    $st->execute([
        ':oid' => $ownerId,
        ':oid2' => $ownerId,
    ]);
    $matchList = $st->fetchAll();
} else {
    $matchList = $pdo->query("
        SELECT
            m.id,
            m.match_name,
            m.match_date,
            m.match_time,
            m.tournament_id,
            m.team_a_id,
            m.team_b_id,
            m.batting_team_id,
            m.bowling_team_id,
            m.overs_limit,
            m.wickets_limit,
            m.status,
            m.gully_state,
            m.man_of_match_player_id,
            m.man_of_match_points,
            ta.team_name AS team_a_name,
            tb.team_name AS team_b_name
        FROM matches m
        LEFT JOIN teams ta ON ta.id = m.team_a_id
        LEFT JOIN teams tb ON tb.id = m.team_b_id
        ORDER BY m.match_date DESC, m.id DESC
    ")->fetchAll();
}

function find_accessible_match(array $matchList, int $matchId): ?array
{
    foreach ($matchList as $row) {
        if ((int)$row['id'] === $matchId) {
            return $row;
        }
    }
    return null;
}

function load_team_players_grouped(PDO $pdo, int $teamAId, int $teamBId): array
{
    $teamIds = array_values(array_unique(array_filter([$teamAId, $teamBId], static fn(int $id): bool => $id > 0)));
    if ($teamIds === []) {
        return ['teams' => [], 'players' => [], 'by_team' => []];
    }

    $placeholders = implode(',', array_fill(0, count($teamIds), '?'));

    $stTeams = $pdo->prepare("
        SELECT id, team_name
        FROM teams
        WHERE id IN ($placeholders)
        ORDER BY team_name
    ");
    $stTeams->execute($teamIds);
    $teams = $stTeams->fetchAll() ?: [];

    $stPlayers = $pdo->prepare("
        SELECT p.id, p.full_name, tp.team_id
        FROM players p
        JOIN team_players tp ON tp.player_id = p.id
        WHERE tp.team_id IN ($placeholders)
        ORDER BY p.full_name
    ");
    $stPlayers->execute($teamIds);
    $players = $stPlayers->fetchAll() ?: [];

    $byTeam = [];
    foreach ($teamIds as $tid) {
        $byTeam[$tid] = [];
    }
    foreach ($players as $p) {
        $tid = (int)$p['team_id'];
        $byTeam[$tid][] = [
            'id' => (int)$p['id'],
            'full_name' => (string)$p['full_name'],
            'team_id' => $tid,
        ];
    }

    return ['teams' => $teams, 'players' => $players, 'by_team' => $byTeam];
}

function parse_gully_state(?string $raw): ?array
{
    if ($raw === null || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function is_match_ready_for_scoring(?array $state, array $match): bool
{
    if (!$state || empty($state['started'])) {
        return false;
    }

    $teamAId = (int)($match['team_a_id'] ?? 0);
    $teamBId = (int)($match['team_b_id'] ?? 0);
    if ($teamAId <= 0 || $teamBId <= 0 || $teamAId === $teamBId) {
        return false;
    }

    $tossWinnerId = (int)($state['toss_winner_id'] ?? 0);
    $tossDecision = (string)($state['toss_decision'] ?? '');
    if (!in_array($tossWinnerId, [$teamAId, $teamBId], true) || !in_array($tossDecision, ['bat', 'bowl'], true)) {
        return false;
    }

    $battingTeamId = (int)($state['batting_team_id'] ?? 0);
    $bowlingTeamId = (int)($state['bowling_team_id'] ?? 0);
    if (
        !in_array($battingTeamId, [$teamAId, $teamBId], true) ||
        !in_array($bowlingTeamId, [$teamAId, $teamBId], true) ||
        $battingTeamId === $bowlingTeamId
    ) {
        return false;
    }

    $strikerId = (int)($state['striker_id'] ?? 0);
    $nonStrikerId = (int)($state['non_striker_id'] ?? 0);
    $bowlerId = (int)($state['bowler_id'] ?? 0);
    $hasStartedPlay = ((int)($state['balls'] ?? 0) > 0) || ((int)($state['wickets'] ?? 0) > 0);

    if ($strikerId > 0 && $nonStrikerId > 0 && $strikerId === $nonStrikerId) {
        return false;
    }

    // Before first ball/wicket, all 3 active players must be chosen.
    // Once play is underway, allow saving while waiting for next batsman/bowler selection.
    if (!$hasStartedPlay) {
        return $strikerId > 0 && $nonStrikerId > 0 && $bowlerId > 0;
    }

    return true;
}

function player_belongs_to_list(int $playerId, array $teamPlayers): bool
{
    foreach ($teamPlayers as $player) {
        if ((int)$player['id'] === $playerId) {
            return true;
        }
    }
    return false;
}

/*
|--------------------------------------------------------------------------
| HANDLE POST ACTIONS
|--------------------------------------------------------------------------
*/
$setupError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token(($_POST['ajax'] ?? '') === '1');
    $action = (string)($_POST['action'] ?? '');
    $formMatchId = (int)($_POST['match_id'] ?? 0);
    $targetMatch = $formMatchId > 0 ? find_accessible_match($matchList, $formMatchId) : null;

    if (!$targetMatch) {
        if (($_POST['ajax'] ?? '') === '1') {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Match not found or access denied.']);
            exit;
        }
        $setupError = 'Match not found or access denied.';
    } elseif ($action === 'start_match') {
        $teamAId = (int)($targetMatch['team_a_id'] ?? 0);
        $teamBId = (int)($targetMatch['team_b_id'] ?? 0);
        $tossWinnerId = (int)($_POST['toss_winner_id'] ?? 0);
        $tossDecision = (string)($_POST['toss_decision'] ?? '');
        $strikerId = (int)($_POST['striker_id'] ?? 0);
        $nonStrikerId = (int)($_POST['non_striker_id'] ?? 0);
        $bowlerId = (int)($_POST['bowler_id'] ?? 0);

        if ($teamAId <= 0 || $teamBId <= 0 || $teamAId === $teamBId) {
            $setupError = 'Both teams must be assigned to this match before starting.';
        } elseif (!in_array($tossWinnerId, [$teamAId, $teamBId], true)) {
            $setupError = 'Please complete the toss and select the toss winner.';
        } elseif (!in_array($tossDecision, ['bat', 'bowl'], true)) {
            $setupError = 'Please select whether the toss winner chose Batting or Bowling.';
        } else {
            $otherTeamId = ($tossWinnerId === $teamAId) ? $teamBId : $teamAId;
            $battingTeamId = ($tossDecision === 'bat') ? $tossWinnerId : $otherTeamId;
            $bowlingTeamId = ($tossDecision === 'bat') ? $otherTeamId : $tossWinnerId;

            $grouped = load_team_players_grouped($pdo, $teamAId, $teamBId);
            $battingPlayers = $grouped['by_team'][$battingTeamId] ?? [];
            $bowlingPlayers = $grouped['by_team'][$bowlingTeamId] ?? [];

            if ($strikerId <= 0 || $nonStrikerId <= 0 || $bowlerId <= 0) {
                $setupError = 'Please select Striker, Non-Striker, and Bowler before starting the match.';
            } elseif ($strikerId === $nonStrikerId) {
                $setupError = 'Striker and Non-Striker must be different players.';
            } elseif (!player_belongs_to_list($strikerId, $battingPlayers) || !player_belongs_to_list($nonStrikerId, $battingPlayers)) {
                $setupError = 'Selected batsmen must belong to the batting team.';
            } elseif (!player_belongs_to_list($bowlerId, $bowlingPlayers)) {
                $setupError = 'Selected bowler must belong to the bowling team.';
            } else {
                $newState = [
                    'started' => true,
                    'innings' => 1,
                    'toss_winner_id' => $tossWinnerId,
                    'toss_decision' => $tossDecision,
                    'batting_team_id' => $battingTeamId,
                    'bowling_team_id' => $bowlingTeamId,
                    'striker_id' => $strikerId,
                    'non_striker_id' => $nonStrikerId,
                    'bowler_id' => $bowlerId,
                    'last_over_bowler_id' => 0,
                    'runs' => 0,
                    'wickets' => 0,
                    'balls' => 0,
                    'target' => null,
                    'innings1_summary' => null,
                    'out_player_ids' => [],
                    'recent_balls' => [],
                    'is_free_hit' => false,
                    'player_stats' => new stdClass(),
                ];

                $st = $pdo->prepare("
                    UPDATE matches
                    SET batting_team_id = :bat,
                        bowling_team_id = :bowl,
                        status = 'live',
                        gully_state = :g
                    WHERE id = :id
                ");
                $st->execute([
                    ':bat' => $battingTeamId,
                    ':bowl' => $bowlingTeamId,
                    ':g' => json_encode($newState),
                    ':id' => $formMatchId,
                ]);

                header("Location: live_score_board.php?match_id={$formMatchId}&started=1");
                exit;
            }
        }
    } elseif ($action === 'prepare_second_innings') {
        $postedState = parse_gully_state((string)($_POST['gully_json'] ?? ''));
        $baseState = $postedState ?: parse_gully_state($targetMatch['gully_state'] ?? null);

        if (!$baseState || empty($baseState['started'])) {
            $setupError = 'Cannot switch innings before the 1st innings has started.';
        } else {
            $oldBatId = (int)($baseState['batting_team_id'] ?? 0);
            $oldBowlId = (int)($baseState['bowling_team_id'] ?? 0);
            if ($oldBatId <= 0 || $oldBowlId <= 0 || $oldBatId === $oldBowlId) {
                $setupError = 'Invalid batting/bowling teams for 2nd innings.';
            } else {
                $inn1Runs = (int)($baseState['runs'] ?? 0);
                $inn1Wickets = (int)($baseState['wickets'] ?? 0);
                $inn1Balls = (int)($baseState['balls'] ?? 0);

                // Swap batting and bowling teams for 2nd innings
                $nextState = [
                    'started' => true,
                    'innings' => 2,
                    'toss_winner_id' => (int)($baseState['toss_winner_id'] ?? 0),
                    'toss_decision' => (string)($baseState['toss_decision'] ?? 'bat'),
                    'batting_team_id' => $oldBowlId,
                    'bowling_team_id' => $oldBatId,
                    'striker_id' => 0,
                    'non_striker_id' => 0,
                    'bowler_id' => 0,
                    'last_over_bowler_id' => 0,
                    'runs' => 0,
                    'wickets' => 0,
                    'balls' => 0,
                    'target' => $inn1Runs + 1,
                    'innings1_summary' => [
                        'batting_team_id' => $oldBatId,
                        'bowling_team_id' => $oldBowlId,
                        'runs' => $inn1Runs,
                        'wickets' => $inn1Wickets,
                        'balls' => $inn1Balls,
                        'out_player_ids' => is_array($baseState['out_player_ids'] ?? null) ? $baseState['out_player_ids'] : [],
                        'player_stats' => $baseState['player_stats'] ?? new stdClass(),
                    ],
                    'out_player_ids' => [],
                    'recent_balls' => [],
                    'is_free_hit' => false,
                    'player_stats' => new stdClass(),
                ];

                $st = $pdo->prepare("
                    UPDATE matches
                    SET batting_team_id = :bat,
                        bowling_team_id = :bowl,
                        status = 'innings_break',
                        gully_state = :g
                    WHERE id = :id
                ");
                $st->execute([
                    ':bat' => $oldBowlId,
                    ':bowl' => $oldBatId,
                    ':g' => json_encode($nextState),
                    ':id' => $formMatchId,
                ]);

                sync_gully_state_to_stats($pdo, $formMatchId, $baseState);

                header("Location: live_score_board.php?match_id={$formMatchId}&innings2_setup=1");
                exit;
            }
        }
    } elseif ($action === 'start_second_innings') {
        $baseState = parse_gully_state($targetMatch['gully_state'] ?? null);
        if (!$baseState || (int)($baseState['innings'] ?? 1) !== 2) {
            $setupError = 'Match is not ready for 2nd innings setup.';
        } else {
            $teamAId = (int)($targetMatch['team_a_id'] ?? 0);
            $teamBId = (int)($targetMatch['team_b_id'] ?? 0);
            $newBatId = (int)($baseState['batting_team_id'] ?? 0);
            $newBowlId = (int)($baseState['bowling_team_id'] ?? 0);
            $strikerId = (int)($_POST['striker_id'] ?? 0);
            $nonStrikerId = (int)($_POST['non_striker_id'] ?? 0);
            $bowlerId = (int)($_POST['bowler_id'] ?? 0);

            $grouped = load_team_players_grouped($pdo, $teamAId, $teamBId);
            $battingPlayers = $grouped['by_team'][$newBatId] ?? [];
            $bowlingPlayers = $grouped['by_team'][$newBowlId] ?? [];

            if ($strikerId <= 0 || $nonStrikerId <= 0 || $bowlerId <= 0) {
                $setupError = 'Please select Striker, Non-Striker, and Bowler for the 2nd innings.';
            } elseif ($strikerId === $nonStrikerId) {
                $setupError = 'Striker and Non-Striker must be different players.';
            } elseif (!player_belongs_to_list($strikerId, $battingPlayers) || !player_belongs_to_list($nonStrikerId, $battingPlayers)) {
                $setupError = 'Selected batsmen must belong to the 2nd innings batting team.';
            } elseif (!player_belongs_to_list($bowlerId, $bowlingPlayers)) {
                $setupError = 'Selected bowler must belong to the 2nd innings bowling team.';
            } else {
                $baseState['striker_id'] = $strikerId;
                $baseState['non_striker_id'] = $nonStrikerId;
                $baseState['bowler_id'] = $bowlerId;
                $baseState['last_over_bowler_id'] = 0;

                $st = $pdo->prepare("
                    UPDATE matches
                    SET batting_team_id = :bat,
                        bowling_team_id = :bowl,
                        status = 'live',
                        gully_state = :g
                    WHERE id = :id
                ");
                $st->execute([
                    ':bat' => $newBatId,
                    ':bowl' => $newBowlId,
                    ':g' => json_encode($baseState),
                    ':id' => $formMatchId,
                ]);

                header("Location: live_score_board.php?match_id={$formMatchId}&innings2_started=1");
                exit;
            }
        }
    } elseif ($action === 'reset_setup') {
        $st = $pdo->prepare("
            UPDATE matches
            SET batting_team_id = NULL,
                bowling_team_id = NULL,
                status = 'setup',
                gully_state = NULL
            WHERE id = :id
        ");
        $st->execute([':id' => $formMatchId]);

        header("Location: live_score_board.php?match_id={$formMatchId}&reset=1");
        exit;
    } elseif ($action === 'save_score') {
        $isAjax = (($_POST['ajax'] ?? '') === '1');
        $gullyJson = (string)($_POST['gully_json'] ?? '');
        $decoded = parse_gully_state($gullyJson);

        if (!is_match_ready_for_scoring($decoded, $targetMatch)) {
            $errMsg = 'Cannot save score until Toss, Striker, Non-Striker, and Bowler are selected.';
        } else {
            $outIds = array_map('intval', is_array($decoded['out_player_ids'] ?? null) ? $decoded['out_player_ids'] : []);
            $sId = (int)($decoded['striker_id'] ?? 0);
            $nsId = (int)($decoded['non_striker_id'] ?? 0);
            $bId = (int)($decoded['bowler_id'] ?? 0);
            $prevBowlerId = (int)($decoded['last_over_bowler_id'] ?? 0);

            $teamA = (int)($targetMatch['team_a_id'] ?? 0);
            $teamB = (int)($targetMatch['team_b_id'] ?? 0);
            $groupedSave = load_team_players_grouped($pdo, $teamA, $teamB);
            $bowlRosterCount = count($groupedSave['by_team'][(int)$decoded['bowling_team_id']] ?? []);

            if (($sId > 0 && in_array($sId, $outIds, true)) || ($nsId > 0 && in_array($nsId, $outIds, true))) {
                $errMsg = 'An out batsman cannot come back to bat again.';
            } elseif ($bId > 0 && $prevBowlerId > 0 && $bId === $prevBowlerId && $bowlRosterCount > 1) {
                $errMsg = 'The same bowler cannot bowl two overs in a row.';
            } else {
                $errMsg = '';
            }
        }

        if ($errMsg !== '') {
            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => $errMsg]);
                exit;
            }
            $setupError = $errMsg;
        } else {
            $oversLim = max(1, (int)($targetMatch['overs_limit'] ?? 20));
            $wicketsLim = max(1, (int)($targetMatch['wickets_limit'] ?? 10));
            $innNum = (int)($decoded['innings'] ?? 1);
            $targetVal = isset($decoded['target']) && $decoded['target'] !== null ? (int)$decoded['target'] : null;
            $isMatchCompleted = ($innNum === 2) && (
                ($targetVal !== null && (int)($decoded['runs'] ?? 0) >= $targetVal) ||
                ((int)($decoded['wickets'] ?? 0) >= $wicketsLim) ||
                ((int)($decoded['balls'] ?? 0) >= $oversLim * 6)
            );
            $newStatus = $isMatchCompleted ? 'completed' : 'live';
            $winnerTeamId = null;
            $resultSummary = null;
            if ($isMatchCompleted && $targetVal !== null) {
                $r2 = (int)($decoded['runs'] ?? 0);
                $w2 = (int)($decoded['wickets'] ?? 0);
                $batId = (int)$decoded['batting_team_id'];
                $bowlId = (int)$decoded['bowling_team_id'];
                $teamNamesLookup = [];
                foreach ($pdo->query('SELECT id, team_name FROM teams')->fetchAll() ?: [] as $tr) {
                    $teamNamesLookup[(int)$tr['id']] = (string)$tr['team_name'];
                }
                if ($r2 >= $targetVal) {
                    $winnerTeamId = $batId;
                    $wktsLeft = max(1, $wicketsLim - $w2);
                    $resultSummary = ($teamNamesLookup[$batId] ?? 'Team') . " won by {$wktsLeft} wicket(s)";
                } elseif ($r2 === $targetVal - 1) {
                    $winnerTeamId = null;
                    $resultSummary = "Match Tied ({$r2}-{$r2})";
                } else {
                    $winnerTeamId = $bowlId;
                    $margin = ($targetVal - 1) - $r2;
                    $resultSummary = ($teamNamesLookup[$bowlId] ?? 'Team') . " won by {$margin} run(s)";
                }
            }

            $hasWinnerCol = has_table_column($pdo, 'matches', 'winner_team_id');
            if ($hasWinnerCol && $isMatchCompleted) {
                $st = $pdo->prepare("
                    UPDATE matches
                    SET gully_state = :g,
                        batting_team_id = :bat,
                        bowling_team_id = :bowl,
                        status = :st,
                        winner_team_id = :wtid,
                        result_summary = :rsum
                    WHERE id = :id
                ");
                $st->execute([
                    ':g' => json_encode($decoded),
                    ':bat' => (int)$decoded['batting_team_id'],
                    ':bowl' => (int)$decoded['bowling_team_id'],
                    ':st' => $newStatus,
                    ':wtid' => $winnerTeamId,
                    ':rsum' => $resultSummary,
                    ':id' => $formMatchId,
                ]);
            } else {
                $st = $pdo->prepare("
                    UPDATE matches
                    SET gully_state = :g,
                        batting_team_id = :bat,
                        bowling_team_id = :bowl,
                        status = :st
                    WHERE id = :id
                ");
                $st->execute([
                    ':g' => json_encode($decoded),
                    ':bat' => (int)$decoded['batting_team_id'],
                    ':bowl' => (int)$decoded['bowling_team_id'],
                    ':st' => $newStatus,
                    ':id' => $formMatchId,
                ]);
            }

            $momInfo = sync_gully_state_to_stats($pdo, $formMatchId, $decoded);

            // Real-time bridge: handle Undo delete OR persist latest gully delivery into unified `ball_by_ball`
            try {
                if (($_POST['is_undo'] ?? '') === '1') {
                    $bInn = max(1, (int)($decoded['innings'] ?? 1));
                    $pdo->prepare('DELETE FROM ball_by_ball WHERE match_id = :mid AND innings = :inn ORDER BY id DESC LIMIT 1')
                        ->execute([':mid' => $formMatchId, ':inn' => $bInn]);
                } else {
                    $lb = is_array($decoded['last_ball_details'] ?? null) ? $decoded['last_ball_details'] : null;
                if ($lb !== null && !empty($decoded['started'])) {
                    $bInn = max(1, (int)($decoded['innings'] ?? 1));
                    $bTotalLegal = max(0, (int)($decoded['balls'] ?? 0));
                    $bOver = intdiv(max(0, $bTotalLegal - 1), 6);
                    $bBall = (max(0, $bTotalLegal - 1) % 6) + 1;
                    $bExtra = (string)($lb['extra_type'] ?? 'none');
                    if (!in_array($bExtra, ['none', 'wide', 'no_ball', 'bye', 'leg_bye'], true)) $bExtra = 'none';
                    $bIsLegal = in_array($bExtra, ['wide', 'no_ball'], true) ? 0 : 1;
                    $bRuns = max(0, (int)($lb['runs'] ?? 0));
                    $bExtras = in_array($bExtra, ['wide', 'no_ball'], true) ? 1 : 0;
                    $bIsWkt = !empty($lb['is_wicket']) ? 1 : 0;
                    $bWktType = $bIsWkt ? (string)($lb['wicket_type'] ?? 'bowled') : 'none';
                    if (!in_array($bWktType, ['none','bowled','caught','lbw','run_out','stumped','hit_wicket','other'], true)) $bWktType = 'other';
                    $bFielderId = ($bIsWkt && !empty($lb['fielder_id'])) ? (int)$lb['fielder_id'] : null;
                    $hasSpCols = has_table_column($pdo, 'ball_by_ball', 'shot_angle');
                    $bAngle = ($hasSpCols && isset($lb['shot_angle']) && $lb['shot_angle'] !== null && $lb['shot_angle'] !== '') ? (float)$lb['shot_angle'] : null;
                    $bDist = ($hasSpCols && isset($lb['shot_distance']) && $lb['shot_distance'] !== null && $lb['shot_distance'] !== '') ? (float)$lb['shot_distance'] : null;
                    $bPx = ($hasSpCols && isset($lb['pitch_x']) && $lb['pitch_x'] !== null && $lb['pitch_x'] !== '') ? (float)$lb['pitch_x'] : null;
                    $bPy = ($hasSpCols && isset($lb['pitch_y']) && $lb['pitch_y'] !== null && $lb['pitch_y'] !== '') ? (float)$lb['pitch_y'] : null;

                    $dupChk = $pdo->prepare('SELECT COUNT(*) FROM ball_by_ball WHERE match_id = :mid AND innings = :inn AND over_number = :ov AND ball_number = :bl AND runs_off_bat = :r AND is_wicket = :w');
                    $dupChk->execute([':mid' => $formMatchId, ':inn' => $bInn, ':ov' => $bOver, ':bl' => $bBall, ':r' => $bRuns, ':w' => $bIsWkt]);
                    if ((int)$dupChk->fetchColumn() === 0) {
                        if ($hasSpCols) {
                            $pdo->prepare('
                                INSERT INTO ball_by_ball (
                                    match_id, innings, over_number, ball_number,
                                    bowler_id, striker_id, non_striker_id,
                                    runs_off_bat, extras, extra_type,
                                    is_wicket, wicket_type, fielder_id, total_runs, is_legal,
                                    shot_angle, shot_distance, pitch_x, pitch_y
                                ) VALUES (
                                    :mid, :inn, :ov, :bl,
                                    :bw, :st, :ns,
                                    :rob, :ex, :et,
                                    :iw, :wt, :fid, :tot, :leg,
                                    :sa, :sd, :px, :py
                                )
                            ')->execute([
                                ':mid' => $formMatchId, ':inn' => $bInn, ':ov' => $bOver, ':bl' => $bBall,
                                ':bw' => ((int)($decoded['bowler_id'] ?? 0)) ?: null,
                                ':st' => ((int)($decoded['striker_id'] ?? 0)) ?: null,
                                ':ns' => ((int)($decoded['non_striker_id'] ?? 0)) ?: null,
                                ':rob' => $bRuns, ':ex' => $bExtras, ':et' => $bExtra,
                                ':iw' => $bIsWkt, ':wt' => $bWktType, ':fid' => $bFielderId ?: null,
                                ':tot' => $bRuns + $bExtras, ':leg' => $bIsLegal,
                                ':sa' => $bAngle, ':sd' => $bDist, ':px' => $bPx, ':py' => $bPy,
                            ]);
                        } else {
                            $pdo->prepare('
                                INSERT INTO ball_by_ball (
                                    match_id, innings, over_number, ball_number,
                                    bowler_id, striker_id, non_striker_id,
                                    runs_off_bat, extras, extra_type,
                                    is_wicket, wicket_type, fielder_id, total_runs, is_legal
                                ) VALUES (
                                    :mid, :inn, :ov, :bl,
                                    :bw, :st, :ns,
                                    :rob, :ex, :et,
                                    :iw, :wt, :fid, :tot, :leg
                                )
                            ')->execute([
                                ':mid' => $formMatchId, ':inn' => $bInn, ':ov' => $bOver, ':bl' => $bBall,
                                ':bw' => ((int)($decoded['bowler_id'] ?? 0)) ?: null,
                                ':st' => ((int)($decoded['striker_id'] ?? 0)) ?: null,
                                ':ns' => ((int)($decoded['non_striker_id'] ?? 0)) ?: null,
                                ':rob' => $bRuns, ':ex' => $bExtras, ':et' => $bExtra,
                                ':iw' => $bIsWkt, ':wt' => $bWktType, ':fid' => $bFielderId ?: null,
                                ':tot' => $bRuns + $bExtras, ':leg' => $bIsLegal,
                            ]);
                        }
                    }
                }
                }
            } catch (Throwable $e) {
                // Non-fatal: keep live gully save smooth even if FK/schema differs
            }

            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => true, 'mom' => $momInfo]);
                exit;
            }

            header("Location: live_score_board.php?match_id={$formMatchId}&saved=1");
            exit;
        }
    } elseif ($action === 'match_control') {
        $status = (string)($_POST['status'] ?? 'setup');
        $allowed = ['setup', 'live', 'paused', 'innings_break', 'completed'];

        if (in_array($status, $allowed, true)) {
            $st = $pdo->prepare("UPDATE matches SET status = :s WHERE id = :id");
            $st->execute([':s' => $status, ':id' => $formMatchId]);
        }

        header("Location: live_score_board.php?match_id={$formMatchId}&saved=1");
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| SELECTED MATCH & TEAM/PLAYER DATA
|--------------------------------------------------------------------------
*/
$matchId = (int)($_GET['match_id'] ?? ($_POST['match_id'] ?? 0));
$currentMatch = $matchId > 0 ? find_accessible_match($matchList, $matchId) : null;

$teamAId = (int)($currentMatch['team_a_id'] ?? 0);
$teamBId = (int)($currentMatch['team_b_id'] ?? 0);
$grouped = ($currentMatch && $teamAId > 0 && $teamBId > 0)
    ? load_team_players_grouped($pdo, $teamAId, $teamBId)
    : ['teams' => [], 'players' => [], 'by_team' => []];

$playersByTeam = $grouped['by_team'];
$parsedState = $currentMatch ? parse_gully_state($currentMatch['gully_state'] ?? null) : null;
$isMatchReady = $currentMatch ? is_match_ready_for_scoring($parsedState, $currentMatch) : false;

// Backfill player_match_stats & Man of the Match if match already has play data
$initialMomInfo = null;
if ($currentMatch && $parsedState && (((int)($parsedState['balls'] ?? 0) > 0) || ((int)($parsedState['wickets'] ?? 0) > 0))) {
    $initialMomInfo = sync_gully_state_to_stats($pdo, $matchId, $parsedState);
}
$isSecondInningsSetup = $currentMatch
    && !$isMatchReady
    && is_array($parsedState)
    && !empty($parsedState['started'])
    && (int)($parsedState['innings'] ?? 1) === 2
    && (int)($parsedState['batting_team_id'] ?? 0) > 0
    && (int)($parsedState['bowling_team_id'] ?? 0) > 0;

$teamNamesMap = [];
if ($currentMatch) {
    if ($teamAId > 0) {
        $teamNamesMap[$teamAId] = (string)($currentMatch['team_a_name'] ?? 'Team A');
    }
    if ($teamBId > 0) {
        $teamNamesMap[$teamBId] = (string)($currentMatch['team_b_name'] ?? 'Team B');
    }
}

$activeStateForTeams = ($isMatchReady || $isSecondInningsSetup) ? $parsedState : null;
$battingTeamId = $activeStateForTeams ? (int)$activeStateForTeams['batting_team_id'] : 0;
$bowlingTeamId = $activeStateForTeams ? (int)$activeStateForTeams['bowling_team_id'] : 0;
$tossWinnerId = $activeStateForTeams ? (int)$activeStateForTeams['toss_winner_id'] : 0;
$tossDecision = $activeStateForTeams ? (string)$activeStateForTeams['toss_decision'] : '';

$battingPlayers = $battingTeamId > 0 ? ($playersByTeam[$battingTeamId] ?? []) : [];
$bowlingPlayers = $bowlingTeamId > 0 ? ($playersByTeam[$bowlingTeamId] ?? []) : [];

require_once __DIR__ . '/header.php';
?>

<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;600;700;800;900&display=swap" rel="stylesheet">

<style>
.sb-shell {
    font-family: 'Outfit', sans-serif;
}
.sb-live-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #15d17a;
    box-shadow: 0 0 0 0 rgba(21, 209, 122, 0.7);
    animation: sbPulse 1.6s infinite;
}
@keyframes sbPulse {
    0% { box-shadow: 0 0 0 0 rgba(21, 209, 122, 0.7); }
    70% { box-shadow: 0 0 0 8px rgba(21, 209, 122, 0); }
    100% { box-shadow: 0 0 0 0 rgba(21, 209, 122, 0); }
}
.toss-coin-box {
    width: 88px;
    height: 88px;
    border-radius: 50%;
    margin: 0 auto;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 800;
    font-size: 0.9rem;
    letter-spacing: 0.5px;
    background: radial-gradient(circle at 30% 30%, #fde047, #ca8a04);
    color: #1c1917;
    border: 3px solid #fef08a;
    box-shadow: 0 0 28px rgba(250, 204, 21, 0.4);
    transition: transform 0.6s ease;
}
.toss-coin-box.flipping {
    animation: coinFlip 0.8s ease-in-out;
}
@keyframes coinFlip {
    0% { transform: rotateY(0deg) scale(1); }
    50% { transform: rotateY(720deg) scale(1.15); }
    100% { transform: rotateY(1440deg) scale(1); }
}
.team-pick-btn {
    border: 1px solid rgba(255, 255, 255, 0.16);
    background: linear-gradient(145deg, rgba(255, 255, 255, 0.05), rgba(255, 255, 255, 0.02));
    color: #eef8f3;
    border-radius: 14px;
    padding: 0.95rem 1rem;
    transition: all 0.2s ease;
    cursor: pointer;
    text-align: center;
}
.team-pick-btn:hover {
    border-color: rgba(21, 209, 122, 0.55);
    background: rgba(21, 209, 122, 0.09);
    transform: translateY(-2px);
}
.team-pick-btn.active {
    border-color: #15d17a;
    background: rgba(21, 209, 122, 0.18);
    box-shadow: 0 0 0 2px rgba(21, 209, 122, 0.28), 0 10px 24px rgba(21, 209, 122, 0.15);
}

/* Broadcast Player Cards */
.sb-player-card {
    background: linear-gradient(160deg, rgba(19, 32, 41, 0.95), rgba(10, 17, 23, 0.98));
    border: 1px solid rgba(255, 255, 255, 0.1);
    border-radius: 14px;
    padding: 0.8rem 0.9rem;
    height: 100%;
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
}
.sb-player-card.is-striker {
    border-color: rgba(21, 209, 122, 0.6);
    box-shadow: 0 0 18px rgba(21, 209, 122, 0.12);
}
.sb-player-card.is-bowler {
    border-color: rgba(56, 189, 248, 0.45);
    box-shadow: 0 0 18px rgba(56, 189, 248, 0.08);
}
.sb-player-stat-line {
    font-size: 0.78rem;
    color: #9bb8aa;
    margin-top: 0.35rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.sb-swap-btn {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    border: 1px solid rgba(56, 189, 248, 0.45);
    background: rgba(56, 189, 248, 0.12);
    color: #7dd3fc;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: all 0.2s ease;
}
.sb-swap-btn:hover {
    background: rgba(56, 189, 248, 0.25);
    color: #ffffff;
    transform: rotate(180deg);
}

/* Broadcast Scorebug Card */
.sb-scorebug {
    background:
        radial-gradient(600px 220px at 50% -20%, rgba(21, 209, 122, 0.2), transparent 70%),
        linear-gradient(180deg, #0e1a22 0%, #081016 100%);
    border: 1px solid rgba(21, 209, 122, 0.35);
    border-radius: 18px;
    padding: 1.25rem 1.35rem;
    box-shadow: 0 18px 42px rgba(0, 0, 0, 0.45), inset 0 1px 0 rgba(255, 255, 255, 0.06);
}
.sb-score-digits {
    font-size: clamp(2.4rem, 4.5vw, 3.5rem);
    font-weight: 900;
    line-height: 1;
    letter-spacing: -1px;
    background: linear-gradient(180deg, #ffffff 30%, #bbf7d0 100%);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
}
.sb-overs-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0.35rem 0.8rem;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.07);
    border: 1px solid rgba(255, 255, 255, 0.12);
    font-weight: 700;
    font-size: 0.95rem;
    color: #e2e8f0;
}
.sb-stat-box {
    background: rgba(255, 255, 255, 0.04);
    border: 1px solid rgba(255, 255, 255, 0.08);
    border-radius: 12px;
    padding: 0.55rem 0.75rem;
    text-align: center;
}
.sb-stat-label {
    font-size: 0.68rem;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    color: #94a3b8;
}
.sb-stat-val {
    font-size: 1.15rem;
    font-weight: 800;
    color: #4ade80;
}
.sb-stat-val.cyan { color: #38bdf8; }
.sb-stat-val.amber { color: #facc15; }

/* Recent Balls Strip */
.sb-ball-strip {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 8px;
}
.sb-ball-chip {
    min-width: 34px;
    height: 34px;
    padding: 0 8px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.8rem;
    font-weight: 800;
    border: 1px solid rgba(255, 255, 255, 0.16);
    background: rgba(255, 255, 255, 0.06);
    color: #e2e8f0;
    animation: chipPop 0.22s ease-out;
}
@keyframes chipPop {
    0% { transform: scale(0.7); opacity: 0.3; }
    100% { transform: scale(1); opacity: 1; }
}
.sb-ball-chip.dot { background: rgba(100, 116, 139, 0.25); color: #cbd5e1; }
.sb-ball-chip.run { background: rgba(21, 209, 122, 0.18); border-color: rgba(21, 209, 122, 0.45); color: #4ade80; }
.sb-ball-chip.four { background: rgba(37, 99, 235, 0.3); border-color: rgba(96, 165, 250, 0.7); color: #93c5fd; }
.sb-ball-chip.six { background: linear-gradient(135deg, rgba(168, 85, 247, 0.42), rgba(234, 179, 8, 0.35)); border-color: rgba(250, 204, 21, 0.75); color: #fef08a; }
.sb-ball-chip.extra { background: rgba(245, 158, 11, 0.22); border-color: rgba(251, 191, 36, 0.6); color: #fde68a; }
.sb-ball-chip.wicket { background: rgba(220, 38, 38, 0.35); border-color: rgba(248, 113, 113, 0.75); color: #fecaca; }

/* Tactile Broadcast Scoring Pad */
.sb-keypad-card {
    background: linear-gradient(180deg, rgba(15, 23, 30, 0.96), rgba(9, 14, 19, 0.98));
    border: 1px solid rgba(255, 255, 255, 0.1);
    border-radius: 18px;
    padding: 1.15rem;
}
.sb-runs-grid {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 10px;
}
@media (max-width: 576px) {
    .sb-runs-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}
.sb-key {
    border-radius: 14px;
    font-weight: 800;
    font-size: 1.05rem;
    padding: 0.75rem 0.5rem;
    border: 1px solid rgba(255, 255, 255, 0.14);
    transition: transform 0.12s ease, box-shadow 0.18s ease, filter 0.18s ease;
    display: inline-flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    line-height: 1.1;
}
.sb-key small {
    font-size: 0.62rem;
    font-weight: 700;
    letter-spacing: 0.6px;
    text-transform: uppercase;
    opacity: 0.85;
    margin-top: 3px;
}
.sb-key:not(:disabled):hover {
    transform: translateY(-2px);
    filter: brightness(1.1);
}
.sb-key:not(:disabled):active {
    transform: scale(0.95);
}
.sb-key:disabled {
    opacity: 0.42;
    cursor: not-allowed;
}
.sb-key-dot {
    background: linear-gradient(145deg, #1e293b, #0f172a);
    color: #e2e8f0;
}
.sb-key-run {
    background: linear-gradient(145deg, #15803d, #166534);
    border-color: rgba(74, 222, 128, 0.45);
    color: #ffffff;
    box-shadow: 0 6px 16px rgba(21, 128, 61, 0.25);
}
.sb-key-four {
    background: linear-gradient(145deg, #2563eb, #1d4ed8);
    border-color: rgba(147, 197, 253, 0.65);
    color: #ffffff;
    box-shadow: 0 6px 18px rgba(37, 99, 235, 0.35);
}
.sb-key-six {
    background: linear-gradient(145deg, #9333ea, #c026d3);
    border-color: rgba(250, 204, 21, 0.7);
    color: #fef08a;
    box-shadow: 0 6px 20px rgba(147, 51, 234, 0.35);
}
.sb-actions-row {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
}
@media (max-width: 576px) {
    .sb-actions-row {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
.sb-key-extra {
    background: linear-gradient(145deg, #f59e0b, #d97706);
    border-color: rgba(253, 224, 71, 0.6);
    color: #1c1917;
    box-shadow: 0 6px 16px rgba(245, 158, 11, 0.25);
}
.sb-key-wicket {
    background: linear-gradient(145deg, #ef4444, #b91c1c);
    border-color: rgba(254, 202, 202, 0.55);
    color: #ffffff;
    box-shadow: 0 6px 18px rgba(220, 38, 38, 0.35);
}
.sb-key-undo {
    background: linear-gradient(145deg, #27303f, #161c26);
    border-color: rgba(255, 255, 255, 0.18);
    color: #cbd5e1;
}
.sb-nb-drawer {
    background: linear-gradient(145deg, rgba(245, 158, 11, 0.14), rgba(180, 83, 9, 0.1));
    border: 1px solid rgba(251, 191, 36, 0.5);
    border-radius: 14px;
    padding: 0.9rem 1rem;
    box-shadow: 0 10px 26px rgba(245, 158, 11, 0.15);
}
.sb-freehit-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0.28rem 0.75rem;
    border-radius: 999px;
    font-size: 0.74rem;
    font-weight: 800;
    letter-spacing: 0.8px;
    background: linear-gradient(90deg, #dc2626, #f59e0b);
    color: #ffffff;
    box-shadow: 0 0 16px rgba(245, 158, 11, 0.5);
    animation: sbPulse 1.3s infinite;
}
</style>

<div class="admin-shell sb-shell">

<?php
if ($isOrganizer) {
    require_once __DIR__ . '/organizer_sidebar.php';
} else {
    require_once __DIR__ . '/admin_sidebar.php';
}
?>

<div class="flex-grow-1">
<div class="cp-card p-4">

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h2 class="fw-bold mb-0">Live Score Board</h2>
    <a class="btn btn-sm btn-cp px-3" href="match_scoreboard.php<?= $matchId > 0 ? '?match_id=' . (int)$matchId : '?demo=1' ?>">
        <i class="fas fa-vr-cardboard me-1"></i> Open Full 3D Broadcast
    </a>
</div>

<form method="get" class="mb-4">
    <div class="row g-2 align-items-center">
        <div class="col-md-9">
            <select name="match_id" class="form-select">
                <option value="">-- Select a Match --</option>
                <?php foreach ($matchList as $m): ?>
                    <option value="<?= (int)$m['id'] ?>" <?= $matchId === (int)$m['id'] ? 'selected' : '' ?>>
                        <?= h($m['match_name']) ?> - <?= h($m['match_date']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <button class="btn btn-success w-100">
                <i class="fas fa-play-circle me-1"></i> Load Match
            </button>
        </div>
    </div>
</form>

<?php if ($setupError !== ''): ?>
    <div class="alert alert-danger"><?= h($setupError) ?></div>
<?php elseif (isset($_GET['started'])): ?>
    <div class="alert alert-success">Toss & opening players saved. Match is now live!</div>
<?php elseif (isset($_GET['innings2_setup'])): ?>
    <div class="alert alert-info">1st Innings complete! Teams swapped &mdash; select opening players to start the 2nd Innings.</div>
<?php elseif (isset($_GET['innings2_started'])): ?>
    <div class="alert alert-success">2nd Innings is now live!</div>
<?php elseif (isset($_GET['saved'])): ?>
    <div class="alert alert-success">Scoreboard saved successfully.</div>
<?php elseif (isset($_GET['reset'])): ?>
    <div class="alert alert-info">Match setup cleared. Complete Toss and player selection to start scoring.</div>
<?php endif; ?>

<?php if (!$currentMatch): ?>

    <div class="alert alert-warning mb-0">
        <i class="fas fa-lock me-2"></i>
        <strong>Scoreboard Locked:</strong> Select a match above and click <strong>Load Match</strong>. You must complete the <strong>Toss</strong> and select the <strong>Striker</strong>, <strong>Non-Striker</strong>, and <strong>Bowler</strong> before the match score can load.
    </div>

<?php elseif ($teamAId <= 0 || $teamBId <= 0 || $teamAId === $teamBId): ?>

    <div class="alert alert-danger mb-0">
        <strong>Teams Missing:</strong> This match does not have two valid teams assigned yet. Please assign Team A and Team B in <a href="admin_matches.php" class="alert-link">Admin &rarr; Matches</a> before starting live scoring.
    </div>

<?php elseif ($isSecondInningsSetup): ?>

    <?php
        $inn1 = is_array($parsedState['innings1_summary'] ?? null) ? $parsedState['innings1_summary'] : [];
        $inn1BatId = (int)($inn1['batting_team_id'] ?? $bowlingTeamId);
        $inn1Runs = (int)($inn1['runs'] ?? 0);
        $inn1Wkts = (int)($inn1['wickets'] ?? 0);
        $inn1Balls = (int)($inn1['balls'] ?? 0);
        $inn1Overs = intdiv($inn1Balls, 6) . '.' . ($inn1Balls % 6);
        $targetScore = (int)($parsedState['target'] ?? ($inn1Runs + 1));
    ?>

    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <strong><?= h($teamNamesMap[$inn1BatId] ?? '1st Batting') ?></strong>:
            <span class="fw-bold"><?= $inn1Runs ?>/<?= $inn1Wkts ?> (<?= $inn1Overs ?> Ov)</span>
            <span class="mx-2">&bull;</span>
            <span class="badge bg-warning text-dark">Target: <?= $targetScore ?></span>
            <div class="small mt-1">
                Teams swapped for <strong>2nd Innings</strong>:
                Now Batting: <strong><?= h($teamNamesMap[$battingTeamId] ?? 'Team') ?></strong>
                <span class="mx-2">&bull;</span>
                Now Bowling: <strong><?= h($teamNamesMap[$bowlingTeamId] ?? 'Team') ?></strong>
            </div>
        </div>
        <form method="post" onsubmit="return confirm('Reset toss, players, and score for this match?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reset_setup">
            <input type="hidden" name="match_id" value="<?= (int)$currentMatch['id'] ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger">
                <i class="fas fa-rotate-left me-1"></i> Reset Match
            </button>
        </form>
    </div>

    <form method="post" id="secondInningsSetupForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="start_second_innings">
        <input type="hidden" name="match_id" value="<?= (int)$currentMatch['id'] ?>">

        <div class="cp-card p-3 p-md-4 mb-3 border border-success">
            <h5 class="fw-bold mb-1">
                <span class="badge bg-success me-2">2nd Innings</span> Select Opening Batsmen &amp; Bowler
            </h5>
            <p class="small cp-muted mb-3">
                <?= h($teamNamesMap[$battingTeamId] ?? 'Batting Team') ?> needs <strong><?= $targetScore ?></strong> runs to win. Choose Striker, Non-Striker, and Opening Bowler to start.
            </p>

            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Striker (<?= h($teamNamesMap[$battingTeamId] ?? 'Batting') ?>)</label>
                    <select name="striker_id" id="inn2Striker" class="form-select" required>
                        <option value="">-- Select Striker --</option>
                        <?php foreach ($battingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Non-Striker (<?= h($teamNamesMap[$battingTeamId] ?? 'Batting') ?>)</label>
                    <select name="non_striker_id" id="inn2NonStriker" class="form-select" required>
                        <option value="">-- Select Non-Striker --</option>
                        <?php foreach ($battingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Opening Bowler (<?= h($teamNamesMap[$bowlingTeamId] ?? 'Bowling') ?>)</label>
                    <select name="bowler_id" id="inn2Bowler" class="form-select" required>
                        <option value="">-- Select Bowler --</option>
                        <?php foreach ($bowlingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div id="inn2ValidationMsg" class="alert alert-danger mt-3 mb-0 small d-none"></div>

            <div class="mt-4">
                <button type="submit" id="startInn2Btn" class="btn btn-cp btn-lg w-100 fw-bold" disabled>
                    <i class="fas fa-play me-2"></i> Start 2nd Innings &amp; Load Scoreboard
                </button>
            </div>
        </div>
    </form>

    <script>
    (function() {
        const sEl = document.getElementById('inn2Striker');
        const nsEl = document.getElementById('inn2NonStriker');
        const bEl = document.getElementById('inn2Bowler');
        const msgEl = document.getElementById('inn2ValidationMsg');
        const btnEl = document.getElementById('startInn2Btn');

        function checkInn2() {
            const s = sEl.value;
            const ns = nsEl.value;
            const b = bEl.value;
            let valid = Boolean(s && ns && b);
            if (s && ns && s === ns) {
                msgEl.textContent = 'Striker and Non-Striker must be two different batsmen.';
                msgEl.classList.remove('d-none');
                valid = false;
            } else {
                msgEl.classList.add('d-none');
            }
            btnEl.disabled = !valid;
        }

        [sEl, nsEl, bEl].forEach(el => el.addEventListener('change', checkInn2));
        checkInn2();
    })();
    </script>

<?php elseif (!$isMatchReady): ?>

    <!-- PRE-MATCH SETUP: STEP 1 (TOSS) -> STEP 2 (BATTING/BOWLING PLAYERS) -> START MATCH -->
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <strong><?= h($currentMatch['team_a_name'] ?? 'Team A') ?></strong>
            <span class="mx-2 text-muted">VS</span>
            <strong><?= h($currentMatch['team_b_name'] ?? 'Team B') ?></strong>
        </div>
        <span class="badge bg-warning text-dark">
            <i class="fas fa-lock me-1"></i> Scoreboard locked until Toss &amp; Players are selected
        </span>
    </div>

    <form method="post" id="matchSetupForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="start_match">
        <input type="hidden" name="match_id" value="<?= (int)$currentMatch['id'] ?>">
        <input type="hidden" name="toss_winner_id" id="tossWinnerInput" value="<?= (int)($_POST['toss_winner_id'] ?? 0) ?>">
        <input type="hidden" name="toss_decision" id="tossDecisionInput" value="<?= h((string)($_POST['toss_decision'] ?? '')) ?>">

        <!-- STEP 1: TOSS -->
        <div class="cp-card p-3 p-md-4 mb-3 border border-secondary">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <h5 class="fw-bold mb-0">
                    <span class="badge bg-success me-2">Step 1</span> Toss Between Teams
                </h5>
                <button type="button" id="flipCoinBtn" class="btn btn-warning btn-sm fw-bold">
                    <i class="fas fa-coins me-1"></i> Flip Coin Toss
                </button>
            </div>

            <div class="row align-items-center g-3 mb-3">
                <div class="col-md-4">
                    <div class="team-pick-btn" data-team-id="<?= $teamAId ?>" id="pickTeamA">
                        <div class="small cp-muted">Team A</div>
                        <div class="fw-bold fs-6"><?= h($currentMatch['team_a_name'] ?? 'Team A') ?></div>
                    </div>
                </div>
                <div class="col-md-4 text-center">
                    <div class="toss-coin-box" id="tossCoin">TOSS</div>
                    <div class="small cp-muted mt-2" id="tossStatusLabel">Flip coin or tap winning team</div>
                </div>
                <div class="col-md-4">
                    <div class="team-pick-btn" data-team-id="<?= $teamBId ?>" id="pickTeamB">
                        <div class="small cp-muted">Team B</div>
                        <div class="fw-bold fs-6"><?= h($currentMatch['team_b_name'] ?? 'Team B') ?></div>
                    </div>
                </div>
            </div>

            <div id="tossDecisionSection" class="pt-3 border-top border-secondary d-none">
                <div class="fw-semibold mb-2">
                    <span id="tossWinnerNameLabel">Toss winner</span> elected to:
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-outline-success flex-fill decision-btn" data-decision="bat">
                        <i class="fas fa-baseball-bat-ball me-1"></i> Batting First
                    </button>
                    <button type="button" class="btn btn-outline-info flex-fill decision-btn" data-decision="bowl">
                        <i class="fas fa-bowling-ball me-1"></i> Bowling First
                    </button>
                </div>
                <div id="tossSummaryBadge" class="alert alert-success mt-3 mb-0 py-2 small d-none"></div>
            </div>
        </div>

        <!-- STEP 2: OPENING BATSMEN & BOWLER -->
        <div class="cp-card p-3 p-md-4 mb-3 border border-secondary" id="playerSelectCard">
            <h5 class="fw-bold mb-1">
                <span class="badge bg-success me-2">Step 2</span> Select Opening Batsmen &amp; Bowler
            </h5>
            <p class="small cp-muted mb-3" id="playerSelectHint">
                Complete Step 1 (Toss &amp; Batting/Bowling choice) to unlock player selection.
            </p>

            <div id="playerSelectFields" class="d-none">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold" id="strikerLabel">Striker (Batting)</label>
                        <select name="striker_id" id="setupStriker" class="form-select" required>
                            <option value="">-- Select Striker --</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold" id="nonStrikerLabel">Non-Striker (Batting)</label>
                        <select name="non_striker_id" id="setupNonStriker" class="form-select" required>
                            <option value="">-- Select Non-Striker --</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold" id="bowlerLabel">Opening Bowler (Bowling)</label>
                        <select name="bowler_id" id="setupBowler" class="form-select" required>
                            <option value="">-- Select Bowler --</option>
                        </select>
                    </div>
                </div>

                <div id="rosterWarning" class="alert alert-warning mt-3 mb-0 small d-none"></div>
                <div id="playerValidationMsg" class="alert alert-danger mt-3 mb-0 small d-none"></div>

                <div class="mt-4">
                    <button type="submit" id="startMatchBtn" class="btn btn-success btn-lg w-100 fw-bold" disabled>
                        <i class="fas fa-play me-2"></i> Start Match &amp; Load Scoreboard
                    </button>
                </div>
            </div>
        </div>
    </form>

    <script>
    (function() {
        const teamA = { id: <?= $teamAId ?>, name: <?= json_encode($currentMatch['team_a_name'] ?? 'Team A') ?> };
        const teamB = { id: <?= $teamBId ?>, name: <?= json_encode($currentMatch['team_b_name'] ?? 'Team B') ?> };
        const playersByTeam = <?= json_encode($playersByTeam) ?>;

        const tossWinnerInput = document.getElementById('tossWinnerInput');
        const tossDecisionInput = document.getElementById('tossDecisionInput');
        const pickTeamA = document.getElementById('pickTeamA');
        const pickTeamB = document.getElementById('pickTeamB');
        const flipCoinBtn = document.getElementById('flipCoinBtn');
        const tossCoin = document.getElementById('tossCoin');
        const tossStatusLabel = document.getElementById('tossStatusLabel');
        const tossDecisionSection = document.getElementById('tossDecisionSection');
        const tossWinnerNameLabel = document.getElementById('tossWinnerNameLabel');
        const tossSummaryBadge = document.getElementById('tossSummaryBadge');

        const playerSelectHint = document.getElementById('playerSelectHint');
        const playerSelectFields = document.getElementById('playerSelectFields');
        const strikerSelect = document.getElementById('setupStriker');
        const nonStrikerSelect = document.getElementById('setupNonStriker');
        const bowlerSelect = document.getElementById('setupBowler');
        const strikerLabel = document.getElementById('strikerLabel');
        const nonStrikerLabel = document.getElementById('nonStrikerLabel');
        const bowlerLabel = document.getElementById('bowlerLabel');
        const rosterWarning = document.getElementById('rosterWarning');
        const playerValidationMsg = document.getElementById('playerValidationMsg');
        const startMatchBtn = document.getElementById('startMatchBtn');

        const preselectedStriker = <?= (int)($_POST['striker_id'] ?? 0) ?>;
        const preselectedNonStriker = <?= (int)($_POST['non_striker_id'] ?? 0) ?>;
        const preselectedBowler = <?= (int)($_POST['bowler_id'] ?? 0) ?>;

        let selectedWinnerId = parseInt(tossWinnerInput.value, 10) || 0;
        let selectedDecision = tossDecisionInput.value || '';

        function getTeamById(id) {
            return id === teamA.id ? teamA : (id === teamB.id ? teamB : null);
        }

        function setTossWinner(teamId) {
            selectedWinnerId = teamId;
            tossWinnerInput.value = String(teamId);
            const winner = getTeamById(teamId);

            pickTeamA.classList.toggle('active', teamId === teamA.id);
            pickTeamB.classList.toggle('active', teamId === teamB.id);

            if (winner) {
                tossCoin.textContent = winner.name.slice(0, 6).toUpperCase();
                tossStatusLabel.textContent = winner.name + ' won the toss';
                tossWinnerNameLabel.textContent = winner.name;
                tossDecisionSection.classList.remove('d-none');
            }
            updateTeamsAndPlayers();
        }

        function setTossDecision(decision) {
            selectedDecision = decision;
            tossDecisionInput.value = decision;
            document.querySelectorAll('.decision-btn').forEach(btn => {
                const isActive = btn.dataset.decision === decision;
                btn.classList.toggle('btn-success', isActive && decision === 'bat');
                btn.classList.toggle('btn-outline-success', !isActive && btn.dataset.decision === 'bat');
                btn.classList.toggle('btn-info', isActive && decision === 'bowl');
                btn.classList.toggle('btn-outline-info', !isActive && btn.dataset.decision === 'bowl');
            });
            updateTeamsAndPlayers();
        }

        function populateSelect(selectEl, list, placeholder, preselectId) {
            selectEl.innerHTML = '';
            const def = document.createElement('option');
            def.value = '';
            def.textContent = placeholder;
            selectEl.appendChild(def);

            list.forEach(p => {
                const opt = document.createElement('option');
                opt.value = String(p.id);
                opt.textContent = p.full_name;
                if (preselectId && p.id === preselectId) {
                    opt.selected = true;
                }
                selectEl.appendChild(opt);
            });
        }

        function updateTeamsAndPlayers() {
            const winner = getTeamById(selectedWinnerId);
            if (!winner || (selectedDecision !== 'bat' && selectedDecision !== 'bowl')) {
                tossSummaryBadge.classList.add('d-none');
                playerSelectFields.classList.add('d-none');
                playerSelectHint.classList.remove('d-none');
                validateForm();
                return;
            }

            const other = winner.id === teamA.id ? teamB : teamA;
            const batTeam = selectedDecision === 'bat' ? winner : other;
            const bowlTeam = selectedDecision === 'bat' ? other : winner;

            tossSummaryBadge.textContent = `${winner.name} won the toss and elected to ${selectedDecision === 'bat' ? 'Bat' : 'Bowl'} first. (Batting: ${batTeam.name} | Bowling: ${bowlTeam.name})`;
            tossSummaryBadge.classList.remove('d-none');

            playerSelectHint.classList.add('d-none');
            playerSelectFields.classList.remove('d-none');

            strikerLabel.textContent = `Striker (${batTeam.name})`;
            nonStrikerLabel.textContent = `Non-Striker (${batTeam.name})`;
            bowlerLabel.textContent = `Opening Bowler (${bowlTeam.name})`;

            const batPlayers = playersByTeam[batTeam.id] || [];
            const bowlPlayers = playersByTeam[bowlTeam.id] || [];

            populateSelect(strikerSelect, batPlayers, '-- Select Striker --', preselectedStriker);
            populateSelect(nonStrikerSelect, batPlayers, '-- Select Non-Striker --', preselectedNonStriker);
            populateSelect(bowlerSelect, bowlPlayers, '-- Select Bowler --', preselectedBowler);

            const missingMsgs = [];
            if (batPlayers.length < 2) {
                missingMsgs.push(`${batTeam.name} needs at least 2 players in its team roster (found ${batPlayers.length}).`);
            }
            if (bowlPlayers.length < 1) {
                missingMsgs.push(`${bowlTeam.name} needs at least 1 player in its team roster (found ${bowlPlayers.length}).`);
            }
            if (missingMsgs.length > 0) {
                rosterWarning.innerHTML = missingMsgs.join('<br>') + ' <a href="admin_teams.php" class="alert-link">Manage Team Players</a>';
                rosterWarning.classList.remove('d-none');
            } else {
                rosterWarning.classList.add('d-none');
            }

            validateForm();
        }

        function validateForm() {
            const s = strikerSelect.value;
            const ns = nonStrikerSelect.value;
            const b = bowlerSelect.value;

            let valid = Boolean(selectedWinnerId && (selectedDecision === 'bat' || selectedDecision === 'bowl') && s && ns && b);
            if (s && ns && s === ns) {
                playerValidationMsg.textContent = 'Striker and Non-Striker must be two different batsmen.';
                playerValidationMsg.classList.remove('d-none');
                valid = false;
            } else {
                playerValidationMsg.classList.add('d-none');
            }

            startMatchBtn.disabled = !valid;
        }

        pickTeamA.addEventListener('click', () => setTossWinner(teamA.id));
        pickTeamB.addEventListener('click', () => setTossWinner(teamB.id));

        flipCoinBtn.addEventListener('click', () => {
            flipCoinBtn.disabled = true;
            tossCoin.classList.remove('flipping');
            void tossCoin.offsetWidth;
            tossCoin.classList.add('flipping');
            tossStatusLabel.textContent = 'Flipping coin...';

            setTimeout(() => {
                const winner = Math.random() < 0.5 ? teamA : teamB;
                setTossWinner(winner.id);
                flipCoinBtn.disabled = false;
            }, 750);
        });

        document.querySelectorAll('.decision-btn').forEach(btn => {
            btn.addEventListener('click', () => setTossDecision(btn.dataset.decision));
        });

        [strikerSelect, nonStrikerSelect, bowlerSelect].forEach(el => {
            el.addEventListener('change', validateForm);
        });

        if (selectedWinnerId) {
            setTossWinner(selectedWinnerId);
        }
        if (selectedDecision) {
            setTossDecision(selectedDecision);
        }
    })();
    </script>

<?php else: ?>

    <!-- MATCH STARTED: SHOW TOSS INFO, ACTIVE PLAYERS SELECTORS & LIVE SCOREBOARD -->
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <strong><?= h($currentMatch['team_a_name'] ?? 'Team A') ?></strong>
            VS
            <strong><?= h($currentMatch['team_b_name'] ?? 'Team B') ?></strong>
            <div class="small mt-1">
                <i class="fas fa-coins text-warning me-1"></i>
                Toss: <strong><?= h($teamNamesMap[$tossWinnerId] ?? '') ?></strong> won &amp; chose to
                <strong><?= $tossDecision === 'bat' ? 'Bat' : 'Bowl' ?></strong>
                <span class="mx-2">&bull;</span>
                Batting: <strong><?= h($teamNamesMap[$battingTeamId] ?? '') ?></strong>
                <span class="mx-2">&bull;</span>
                Bowling: <strong><?= h($teamNamesMap[$bowlingTeamId] ?? '') ?></strong>
            </div>
        </div>
        <form method="post" onsubmit="return confirm('Reset toss, players, and score for this match?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reset_setup">
            <input type="hidden" name="match_id" value="<?= (int)$currentMatch['id'] ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger">
                <i class="fas fa-rotate-left me-1"></i> Reset Toss &amp; Players
            </button>
        </form>
    </div>

    <div id="gully-root" data-initial='<?= h(json_encode($parsedState)) ?>'>

        <!-- 3D Stadium Preview -->
        <div class="mb-3 rounded-4 overflow-hidden border border-secondary position-relative" style="height: 300px; background: #060b10;">
            <div id="gullyField3d" style="width: 100%; height: 100%;"></div>
            <span class="badge bg-dark bg-opacity-75 border border-success text-success position-absolute top-0 start-0 m-2" style="z-index: 6;">
                <i class="fas fa-vr-cardboard me-1"></i> 3D Ground Preview
            </span>
        </div>

        <!-- Broadcast Scorebug -->
        <div class="sb-scorebug mb-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="badge rounded-pill px-2 py-1" style="background: rgba(21,209,122,0.16); border: 1px solid rgba(21,209,122,0.45); color: #4ade80;">
                        <span class="sb-live-dot me-1"></span>
                        <span id="inningsBadgeText"><?= ((int)($parsedState['innings'] ?? 1) === 2) ? '2ND INNINGS' : '1ST INNINGS' ?></span>
                    </span>
                    <span class="fw-bold text-white fs-5"><?= h($teamNamesMap[$battingTeamId] ?? 'Batting XI') ?></span>
                    <span class="small cp-muted">vs <?= h($teamNamesMap[$bowlingTeamId] ?? 'Bowling XI') ?></span>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span id="chaseSummaryPill" class="badge bg-warning text-dark px-3 py-2 d-none"></span>
                    <span id="freeHitBanner" class="sb-freehit-pill d-none">
                        <i class="fas fa-fire"></i> FREE HIT
                    </span>
                </div>
            </div>

            <div class="row g-3 align-items-center">
                <div class="col-md-5 text-center text-md-start">
                    <div class="d-flex flex-wrap align-items-baseline justify-content-center justify-content-md-start gap-3">
                        <div class="sb-score-digits gully-big">0/0</div>
                        <div class="sb-overs-pill">
                            <i class="far fa-clock text-success"></i>
                            <span id="oversValue">0.0</span>
                            <span class="cp-muted fw-normal">/ <?= (int)($currentMatch['overs_limit'] ?? 20) ?> Ov</span>
                        </div>
                    </div>
                </div>

                <div class="col-md-7">
                    <div class="row g-2">
                        <div class="col-4">
                            <div class="sb-stat-box">
                                <div class="sb-stat-label">Current RR</div>
                                <div class="sb-stat-val gully-crr">0.00</div>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="sb-stat-box">
                                <div class="sb-stat-label">Projected</div>
                                <div class="sb-stat-val cyan" id="projectedScoreVal">0</div>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="sb-stat-box">
                                <div class="sb-stat-label">Wickets Left</div>
                                <div class="sb-stat-val amber" id="wicketsLeftVal"><?= (int)($currentMatch['wickets_limit'] ?? 10) ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mt-3 pt-3 border-top border-secondary border-opacity-50 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span class="small text-uppercase fw-bold cp-muted" style="letter-spacing: 0.7px;">Recent Balls</span>
                <div class="sb-ball-strip" id="recentBallStrip">
                    <span class="small cp-muted">No balls bowled yet</span>
                </div>
            </div>
        </div>

        <!-- Active Batsmen & Bowler Controls (Right Above Scoring Keypad) -->
        <div class="row g-2 align-items-stretch mb-3">
            <div class="col-lg-4">
                <div class="sb-player-card is-striker" id="strikerCard">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="badge bg-success bg-opacity-25 text-success border border-success border-opacity-50" style="font-size:0.68rem;">
                            <i class="fas fa-star me-1"></i> ON STRIKE
                        </span>
                        <span class="small cp-muted"><?= h($teamNamesMap[$battingTeamId] ?? 'Batting') ?></span>
                    </div>
                    <select id="liveStriker" class="form-select form-select-sm">
                        <option value="">-- Select Striker --</option>
                        <?php foreach ($battingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-name="<?= h($p['full_name']) ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="sb-player-stat-line" id="strikerStatLine">
                        <span>Runs: 0 (0)</span>
                        <span>SR: 0.0</span>
                    </div>
                </div>
            </div>

            <div class="col-lg-1 d-flex align-items-center justify-content-center py-1">
                <button type="button" id="swapStrikeBtn" class="sb-swap-btn" title="Swap Striker and Non-Striker">
                    <i class="fas fa-right-left"></i>
                </button>
            </div>

            <div class="col-lg-3">
                <div class="sb-player-card" id="nonStrikerCard">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="badge bg-secondary bg-opacity-25 text-light border border-secondary" style="font-size:0.68rem;">
                            NON-STRIKER
                        </span>
                        <span class="small cp-muted"><?= h($teamNamesMap[$battingTeamId] ?? 'Batting') ?></span>
                    </div>
                    <select id="liveNonStriker" class="form-select form-select-sm">
                        <option value="">-- Select Non-Striker --</option>
                        <?php foreach ($battingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-name="<?= h($p['full_name']) ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="sb-player-stat-line" id="nonStrikerStatLine">
                        <span>Runs: 0 (0)</span>
                        <span>SR: 0.0</span>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="sb-player-card is-bowler" id="bowlerCard">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="badge bg-info bg-opacity-25 text-info border border-info border-opacity-50" style="font-size:0.68rem;">
                            <i class="fas fa-bolt me-1"></i> BOWLING
                        </span>
                        <span class="small cp-muted"><?= h($teamNamesMap[$bowlingTeamId] ?? 'Bowling') ?></span>
                    </div>
                    <select id="liveBowler" class="form-select form-select-sm">
                        <option value="">-- Select Bowler --</option>
                        <?php foreach ($bowlingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-name="<?= h($p['full_name']) ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="sb-player-stat-line" id="bowlerStatLine">
                        <span>0.0 Ov &bull; 0-0</span>
                        <span>Econ: 0.00</span>
                    </div>
                </div>
            </div>
        </div>

        <div id="liveRulesHint" class="small cp-muted mb-2 d-none"></div>
        <div id="livePlayerGateAlert" class="alert alert-warning mb-3 py-2 small d-none"></div>

        <!-- Innings Complete / Match Result Action Banner -->
        <div id="inningsCompleteBanner" class="cp-card p-3 mb-3 border border-warning d-none" style="background: linear-gradient(145deg, rgba(250,204,21,0.14), rgba(16,24,32,0.95));">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <span class="badge bg-warning text-dark mb-1">1ST INNINGS COMPLETE</span>
                    <h5 class="fw-bold text-white mb-0" id="inningsCompleteTitle">Innings Finished!</h5>
                    <div class="small cp-muted" id="inningsCompleteSub">Swap teams so the bowling team bats in the 2nd innings.</div>
                </div>
                <button type="button" id="startSecondInningsBtn" class="btn btn-cp px-4 fw-bold">
                    <i class="fas fa-arrows-rotate me-1"></i> Start 2nd Innings (Swap Teams)
                </button>
            </div>
        </div>

        <div id="matchResultBanner" class="cp-card p-3 mb-3 border border-success d-none" style="background: linear-gradient(145deg, rgba(21,209,122,0.16), rgba(10,18,24,0.95));">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <span class="badge bg-success mb-1">MATCH COMPLETE</span>
                    <h4 class="fw-bold text-white mb-1" id="matchResultTitle">Match Finished</h4>
                    <div class="small text-warning fw-semibold" id="matchMomLine">
                        <?php if ($initialMomInfo): ?>
                            <i class="fas fa-trophy me-1"></i> Man of the Match: <?= h($initialMomInfo['player_name']) ?> (<?= (int)$initialMomInfo['points'] ?> pts)
                        <?php endif; ?>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="mom.php" class="btn btn-sm btn-warning fw-bold">
                        <i class="fas fa-trophy me-1"></i> Man of the Match
                    </a>
                    <a href="leaderboard.php" class="btn btn-sm btn-outline-success fw-bold">
                        <i class="fas fa-ranking-star me-1"></i> Leaderboard
                    </a>
                </div>
            </div>
        </div>

        <!-- Tactile Broadcast Scoring Keypad -->
        <div class="sb-keypad-card">
            <div id="scoringControls">
                <div class="sb-runs-grid mb-3">
                    <button type="button" class="sb-key sb-key-dot score-action-btn" data-run="0">
                        <span>0</span><small>Dot</small>
                    </button>
                    <button type="button" class="sb-key sb-key-run score-action-btn" data-run="1">
                        <span>1</span><small>Single</small>
                    </button>
                    <button type="button" class="sb-key sb-key-run score-action-btn" data-run="2">
                        <span>2</span><small>Double</small>
                    </button>
                    <button type="button" class="sb-key sb-key-run score-action-btn" data-run="3">
                        <span>3</span><small>Triple</small>
                    </button>
                    <button type="button" class="sb-key sb-key-four score-action-btn" data-run="4">
                        <span>4</span><small>Four</small>
                    </button>
                    <button type="button" class="sb-key sb-key-six score-action-btn" data-run="6">
                        <span>6</span><small>Six</small>
                    </button>
                </div>

                <div class="sb-actions-row">
                    <button type="button" class="sb-key sb-key-extra score-action-btn" data-extra="wd">
                        <span>Wide</span><small>+1 Run</small>
                    </button>
                    <button type="button" class="sb-key sb-key-extra score-action-btn" data-extra="nb">
                        <span>No Ball</span><small>+0..6 Runs</small>
                    </button>
                    <button type="button" class="sb-key sb-key-wicket score-action-btn" data-wicket="1">
                        <span>Wicket</span><small>Out</small>
                    </button>
                    <button type="button" class="sb-key sb-key-undo" data-undo="1">
                        <span>Undo</span><small>Last Ball</small>
                    </button>
                </div>
            </div>

            <div id="noBallOptionsBox" class="sb-nb-drawer mt-3 d-none">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold text-warning small">
                        <i class="fas fa-triangle-exclamation me-1"></i> No Ball &mdash; Select Runs Scored Off This Ball
                    </span>
                    <button type="button" class="btn btn-sm btn-outline-light py-0 px-2" id="cancelNoBallBtn">Cancel</button>
                </div>
                <div class="d-flex flex-wrap gap-2 justify-content-center">
                    <button type="button" class="btn btn-warning btn-sm fw-bold px-3 score-action-btn" data-nb-run="0">NB + 0 (1)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold px-3 score-action-btn" data-nb-run="1">NB + 1 (2)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold px-3 score-action-btn" data-nb-run="2">NB + 2 (3)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold px-3 score-action-btn" data-nb-run="3">NB + 3 (4)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold px-3 score-action-btn" data-nb-run="4">NB + 4 (5)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold px-3 score-action-btn" data-nb-run="5">NB + 5 (6)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold px-3 score-action-btn" data-nb-run="6">NB + 6 (7)</button>
                </div>
            </div>

            <!-- Wicket Type & Player Selection Drawer -->
            <div id="wicketOptionsBox" class="sb-nb-drawer mt-3 d-none" style="border-color: rgba(239,68,68,0.55); background: rgba(127,29,29,0.18);">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold text-danger small">
                        <i class="fas fa-skull-crossbones me-1"></i> Select Dismissal Type
                    </span>
                    <button type="button" class="btn btn-sm btn-outline-light py-0 px-2" id="cancelWicketBtn">Cancel</button>
                </div>

                <div class="d-flex flex-wrap gap-2 mb-3" id="wicketTypeBtnGroup">
                    <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 wkt-type-btn" data-wkt-type="caught">
                        <i class="fas fa-hand me-1"></i> Caught Out
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 wkt-type-btn" data-wkt-type="run_out">
                        <i class="fas fa-person-running me-1"></i> Run Out
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 wkt-type-btn" data-wkt-type="stumped">
                        <i class="fas fa-shield-halved me-1"></i> Stumped Out
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 wkt-type-btn" data-wkt-type="lbw">
                        <i class="fas fa-shoe-prints me-1"></i> LBW Out
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 wkt-type-btn" data-wkt-type="bowled">
                        <i class="fas fa-burst me-1"></i> Bowled
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 wkt-type-btn" data-wkt-type="hit_wicket">
                        <i class="fas fa-gavel me-1"></i> Hit Wicket
                    </button>
                </div>

                <!-- Step 2: Which player got OUT (shown for Run Out & Caught Out) -->
                <div id="wktOutPlayerSection" class="mb-3 d-none">
                    <div class="small fw-semibold text-light mb-1">Which batsman got <span id="wktOutTypeLabel">OUT</span>?</div>
                    <div class="d-flex flex-wrap gap-2" id="wktOutPlayerChoices"></div>
                </div>

                <!-- Step 3: Fielder dropdown (shown for Caught Out, Run Out, Stumped Out) -->
                <div id="wktFielderSection" class="mb-3 d-none">
                    <label for="wktFielderSelect" class="small fw-semibold text-light mb-1 d-block" id="wktFielderLabel">Select Fielder</label>
                    <select id="wktFielderSelect" class="form-select form-select-sm">
                        <option value="0">-- Select Player (Optional) --</option>
                        <?php foreach ($bowlingPlayers as $bp): ?>
                            <option value="<?= (int)$bp['id'] ?>"><?= h($bp['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Optional runs completed on Run Out -->
                <div id="wktRunOutRunsSection" class="mb-3 d-none">
                    <div class="small fw-semibold text-light mb-1">Runs completed before Run Out</div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-warning wkt-ro-run-btn active" data-ro-run="0">0</button>
                        <button type="button" class="btn btn-sm btn-outline-warning wkt-ro-run-btn" data-ro-run="1">1</button>
                        <button type="button" class="btn btn-sm btn-outline-warning wkt-ro-run-btn" data-ro-run="2">2</button>
                        <button type="button" class="btn btn-sm btn-outline-warning wkt-ro-run-btn" data-ro-run="3">3</button>
                    </div>
                </div>

                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top border-danger border-opacity-25">
                    <div id="wktSummaryText" class="small text-warning">Choose a dismissal type above.</div>
                    <button type="button" class="btn btn-danger btn-sm fw-bold px-4" id="confirmWicketBtn" disabled>
                        <i class="fas fa-check me-1"></i> Confirm Wicket
                    </button>
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3 border-top border-secondary border-opacity-50">
                <div id="saveStatusText" class="small cp-muted">
                    <i class="fas fa-cloud-arrow-up me-1 text-success"></i> Live auto-save enabled
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" id="endFirstInningsEarlyBtn" class="btn btn-outline-warning btn-sm <?= ((int)($parsedState['innings'] ?? 1) === 1) ? '' : 'd-none' ?>">
                        <i class="fas fa-flag-checkered me-1"></i> End 1st Innings
                    </button>
                    <button id="gully-save" class="btn btn-cp px-4">
                        <i class="fas fa-floppy-disk me-1"></i> Save Scoreboard
                    </button>
                </div>
            </div>
        </div>

        <form id="gully-save-form" method="post" class="d-none">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_score">
            <input type="hidden" name="match_id" value="<?= (int)$matchId ?>">
            <input type="hidden" name="gully_json" id="gully-json-field">
        </form>

        <form id="prepareSecondInningsForm" method="post" class="d-none">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="prepare_second_innings">
            <input type="hidden" name="match_id" value="<?= (int)$matchId ?>">
            <input type="hidden" name="gully_json" id="prepare-inn2-json">
        </form>
    </div>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/three@0.128.0/examples/js/controls/OrbitControls.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.2/gsap.min.js"></script>
    <script src="<?= h(url_for('js/cricket_field.js')) ?>?v=<?= @filemtime(__DIR__ . '/js/cricket_field.js') ?: '2' ?>"></script>

    <script>
    const root = document.getElementById("gully-root");
    const battingTeamName = <?= json_encode($teamNamesMap[$battingTeamId] ?? 'Batting XI') ?>;
    const bowlingTeamName = <?= json_encode($teamNamesMap[$bowlingTeamId] ?? 'Bowling XI') ?>;
    const wicketsLimit = <?= (int)($currentMatch['wickets_limit'] ?? 10) ?>;
    const oversLimit = <?= (int)($currentMatch['overs_limit'] ?? 20) ?>;
    const bowlingPlayerCount = <?= count($bowlingPlayers) ?>;
    const playerNameMap = <?= json_encode(
        array_column(array_merge($battingPlayers, $bowlingPlayers), 'full_name', 'id')
    ) ?>;

    let state;
    try {
        state = root.dataset.initial ? JSON.parse(root.dataset.initial) : null;
    } catch (e) {
        state = null;
    }

    if (!state || typeof state !== 'object') {
        state = { runs: 0, wickets: 0, balls: 0 };
    }
    state.innings = Number(state.innings) || 1;
    state.runs = Number(state.runs) || 0;
    state.wickets = Number(state.wickets) || 0;
    state.balls = Number(state.balls) || 0;
    state.target = (state.target !== null && state.target !== undefined) ? Number(state.target) : null;
    state.striker_id = Number(state.striker_id) || 0;
    state.non_striker_id = Number(state.non_striker_id) || 0;
    state.bowler_id = Number(state.bowler_id) || 0;
    state.last_over_bowler_id = Number(state.last_over_bowler_id) || 0;
    state.is_free_hit = Boolean(state.is_free_hit);
    if (!Array.isArray(state.out_player_ids)) {
        state.out_player_ids = [];
    } else {
        state.out_player_ids = state.out_player_ids.map(Number).filter(id => id > 0);
    }
    if (!Array.isArray(state.recent_balls)) {
        state.recent_balls = [];
    }
    if (!state.player_stats || typeof state.player_stats !== 'object' || Array.isArray(state.player_stats)) {
        state.player_stats = {};
    }

    const strikerEl = document.getElementById('liveStriker');
    const nonStrikerEl = document.getElementById('liveNonStriker');
    const bowlerEl = document.getElementById('liveBowler');
    const swapStrikeBtn = document.getElementById('swapStrikeBtn');
    const rulesHint = document.getElementById('liveRulesHint');
    const gateAlert = document.getElementById('livePlayerGateAlert');
    const saveStatusText = document.getElementById('saveStatusText');
    const noBallOptionsBox = document.getElementById('noBallOptionsBox');
    const cancelNoBallBtn = document.getElementById('cancelNoBallBtn');
    const wicketOptionsBox = document.getElementById('wicketOptionsBox');
    const cancelWicketBtn = document.getElementById('cancelWicketBtn');
    const wktOutPlayerSection = document.getElementById('wktOutPlayerSection');
    const wktOutTypeLabel = document.getElementById('wktOutTypeLabel');
    const wktOutPlayerChoices = document.getElementById('wktOutPlayerChoices');
    const wktFielderSection = document.getElementById('wktFielderSection');
    const wktFielderLabel = document.getElementById('wktFielderLabel');
    const wktFielderSelect = document.getElementById('wktFielderSelect');
    const wktRunOutRunsSection = document.getElementById('wktRunOutRunsSection');
    const wktSummaryText = document.getElementById('wktSummaryText');
    const confirmWicketBtn = document.getElementById('confirmWicketBtn');
    let pendingWicketType = '';
    let pendingOutPlayerId = 0;
    let pendingRunOutRuns = 0;
    const strikerStatLine = document.getElementById('strikerStatLine');
    const nonStrikerStatLine = document.getElementById('nonStrikerStatLine');
    const bowlerStatLine = document.getElementById('bowlerStatLine');
    const oversValueEl = document.getElementById('oversValue');
    const projectedScoreEl = document.getElementById('projectedScoreVal');
    const wicketsLeftEl = document.getElementById('wicketsLeftVal');
    const recentBallStrip = document.getElementById('recentBallStrip');
    const freeHitBanner = document.getElementById('freeHitBanner');
    const chaseSummaryPill = document.getElementById('chaseSummaryPill');
    const inningsCompleteBanner = document.getElementById('inningsCompleteBanner');
    const inningsCompleteTitle = document.getElementById('inningsCompleteTitle');
    const inningsCompleteSub = document.getElementById('inningsCompleteSub');
    const matchResultBanner = document.getElementById('matchResultBanner');
    const matchResultTitle = document.getElementById('matchResultTitle');
    const matchMomLine = document.getElementById('matchMomLine');
    const startSecondInningsBtn = document.getElementById('startSecondInningsBtn');
    const endFirstInningsEarlyBtn = document.getElementById('endFirstInningsEarlyBtn');

    let history = [];
    let gullyField3d = null;
    try {
        gullyField3d = new CricketField3D('gullyField3d', { isInteractive: true, isMini: true });
    } catch (e) {
        console.error('3D init error:', e);
    }

    function getPlayerStats(pid) {
        const key = String(pid);
        if (!state.player_stats[key]) {
            state.player_stats[key] = { runs: 0, balls: 0, fours: 0, sixes: 0, bowled_balls: 0, runs_conceded: 0, wickets: 0, catches: 0, runouts: 0, stumpings: 0 };
        }
        if (state.player_stats[key].fours === undefined) state.player_stats[key].fours = 0;
        if (state.player_stats[key].sixes === undefined) state.player_stats[key].sixes = 0;
        if (state.player_stats[key].catches === undefined) state.player_stats[key].catches = 0;
        if (state.player_stats[key].runouts === undefined) state.player_stats[key].runouts = 0;
        if (state.player_stats[key].stumpings === undefined) state.player_stats[key].stumpings = 0;
        return state.player_stats[key];
    }

    function formatOvers(balls) {
        return Math.floor(balls / 6) + "." + (balls % 6);
    }

    function overs() {
        return formatOvers(state.balls);
    }

    function rr() {
        if (state.balls === 0) return "0.00";
        return (state.runs / (state.balls / 6)).toFixed(2);
    }

    function isInningsAllOut() {
        return state.wickets >= wicketsLimit;
    }

    function isOversComplete() {
        return state.balls >= oversLimit * 6;
    }

    function isTargetReached() {
        return state.innings === 2 && state.target !== null && state.runs >= state.target;
    }

    function isInningsFinished() {
        return isInningsAllOut() || isOversComplete() || isTargetReached();
    }

    function hasValidPlayers() {
        if (isInningsFinished()) {
            return false;
        }
        const outSet = new Set(state.out_player_ids.map(Number));
        if (state.striker_id <= 0 || state.non_striker_id <= 0 || state.bowler_id <= 0) {
            return false;
        }
        if (state.striker_id === state.non_striker_id) {
            return false;
        }
        if (outSet.has(state.striker_id) || outSet.has(state.non_striker_id)) {
            return false;
        }
        if (state.last_over_bowler_id > 0 && state.bowler_id === state.last_over_bowler_id && bowlingPlayerCount > 1) {
            return false;
        }
        return true;
    }

    function refreshOptionStates() {
        const outSet = new Set(state.out_player_ids.map(Number));

        [strikerEl, nonStrikerEl].forEach(selectEl => {
            Array.from(selectEl.options).forEach(opt => {
                if (!opt.value) return;
                const pid = Number(opt.value);
                const baseName = opt.dataset.name || opt.textContent;
                const isOut = outSet.has(pid);
                opt.disabled = isOut;
                opt.textContent = isOut ? `${baseName} (OUT)` : baseName;
            });
        });

        if (outSet.has(state.striker_id)) {
            state.striker_id = 0;
        }
        if (outSet.has(state.non_striker_id)) {
            state.non_striker_id = 0;
        }

        Array.from(bowlerEl.options).forEach(opt => {
            if (!opt.value) return;
            const pid = Number(opt.value);
            const baseName = opt.dataset.name || opt.textContent;
            const isPrevBowler = state.last_over_bowler_id > 0 &&
                pid === state.last_over_bowler_id &&
                bowlingPlayerCount > 1;
            opt.disabled = isPrevBowler;
            opt.textContent = isPrevBowler ? `${baseName} (Bowled previous over)` : baseName;
        });

        if (state.last_over_bowler_id > 0 && state.bowler_id === state.last_over_bowler_id && bowlingPlayerCount > 1) {
            state.bowler_id = 0;
        }
    }

    function syncPlayerDropdowns(customNotice = '') {
        refreshOptionStates();

        strikerEl.value = state.striker_id > 0 ? String(state.striker_id) : '';
        nonStrikerEl.value = state.non_striker_id > 0 ? String(state.non_striker_id) : '';
        bowlerEl.value = state.bowler_id > 0 ? String(state.bowler_id) : '';

        document.getElementById('strikerCard').classList.toggle('border-warning', state.striker_id <= 0);
        document.getElementById('nonStrikerCard').classList.toggle('border-warning', state.non_striker_id <= 0 || state.striker_id === state.non_striker_id);
        document.getElementById('bowlerCard').classList.toggle('border-warning', state.bowler_id <= 0);

        const hintParts = [];
        if (state.last_over_bowler_id > 0 && playerNameMap[state.last_over_bowler_id]) {
            hintParts.push(`Previous over bowler: ${playerNameMap[state.last_over_bowler_id]} (cannot bowl consecutive overs)`);
        }
        if (state.out_player_ids.length > 0) {
            const outNames = state.out_player_ids.map(id => playerNameMap[id]).filter(Boolean);
            if (outNames.length > 0) {
                hintParts.push(`Out: ${outNames.join(', ')}`);
            }
        }
        if (hintParts.length > 0) {
            rulesHint.textContent = hintParts.join(' • ');
            rulesHint.classList.remove('d-none');
        } else {
            rulesHint.classList.add('d-none');
        }

        const valid = hasValidPlayers();
        document.querySelectorAll('.score-action-btn').forEach(btn => {
            btn.disabled = !valid;
        });

        if (!valid) {
            let msg = 'Scoring locked: ';
            if (isInningsFinished()) {
                if (state.innings === 1) {
                    msg = '1st Innings Complete! Click "Start 2nd Innings (Swap Teams)" below to continue.';
                } else {
                    msg = 'Match Complete!';
                }
            } else if (state.striker_id > 0 && state.striker_id === state.non_striker_id) {
                msg += 'Striker and Non-Striker cannot be the same batsman.';
            } else if (state.bowler_id === 0 && state.last_over_bowler_id > 0 && bowlingPlayerCount > 1) {
                msg += 'Over complete! Choose a new bowler below (previous over bowler cannot bowl 2 overs in a row).';
            } else {
                msg += 'Please select Striker, Non-Striker, and Bowler before scoring.';
            }
            gateAlert.textContent = customNotice || msg;
            gateAlert.className = 'alert alert-warning mb-3 py-2 small';
        } else if (customNotice) {
            gateAlert.textContent = customNotice;
            gateAlert.className = 'alert alert-info mb-3 py-2 small';
        } else {
            gateAlert.classList.add('d-none');
        }
    }

    function syncGully3D(ballEvent = null) {
        if (ballEvent) {
            state.last_ball_details = ballEvent;
        }
        if (!gullyField3d) return;
        const wasFirstLoad = (gullyField3d.lastBallId === null);
        const sStats = getPlayerStats(state.striker_id);
        const nsStats = getPlayerStats(state.non_striker_id);
        const bStats = getPlayerStats(state.bowler_id);

        const data = {
            match_name: <?= json_encode($currentMatch['match_name'] ?? 'Live Score Board') ?>,
            status: <?= json_encode($currentMatch['status'] ?? 'live') ?>,
            innings: state.innings,
            batting_team: { name: battingTeamName },
            score: {
                total_runs: state.runs,
                wickets: state.wickets,
                overs: overs(),
                run_rate: parseFloat(rr()) || 0,
                target: state.target
            },
            next_striker: {
                name: playerNameMap[state.striker_id] || 'Striker',
                runs: sStats.runs || 0,
                balls: sStats.balls || 0
            },
            non_striker: {
                name: playerNameMap[state.non_striker_id] || 'Non-Striker',
                runs: nsStats.runs || 0,
                balls: nsStats.balls || 0
            },
            bowler: {
                name: playerNameMap[state.bowler_id] || 'Bowler',
                overs: formatOvers(bStats.bowled_balls || 0),
                wickets: bStats.wickets || 0
            },
            last_six_balls: (state.recent_balls || []).slice(-6).map(b => ({
                display: b.label,
                runs: parseInt(b.label, 10) || 0,
                is_wicket: b.type === 'wicket',
                strike: playerNameMap[state.striker_id] || '',
                bowler: playerNameMap[state.bowler_id] || ''
            })),
            last_ball_details: ballEvent
        };
        gullyField3d.updateState(data);
        if (ballEvent && wasFirstLoad) {
            gullyField3d.triggerLiveBallSequence(ballEvent);
        }
    }

    function autoSaveState(isUndo = false) {
        const hasStartedPlay = state.balls > 0 || state.wickets > 0;
        if (!hasValidPlayers() && !hasStartedPlay) return;
        const body = new FormData();
        body.append('action', 'save_score');
        body.append('ajax', '1');
        if (isUndo) body.append('is_undo', '1');
        body.append('csrf_token', window.CP_CSRF_TOKEN || '');
        body.append('match_id', String(<?= (int)$matchId ?>));
        body.append('gully_json', JSON.stringify(state));

        fetch('live_score_board.php', { method: 'POST', body })
            .then(r => r.json())
            .then(res => {
                if (res && res.success) {
                    saveStatusText.textContent = 'Auto-saved at ' + new Date().toLocaleTimeString();
                    if (res.mom && matchMomLine) {
                        matchMomLine.innerHTML = '<i class="fas fa-trophy me-1"></i>';
                        matchMomLine.appendChild(document.createTextNode(` Man of the Match: ${res.mom.player_name} (${res.mom.points} pts)`));
                    }
                } else if (res && res.error) {
                    saveStatusText.textContent = res.error;
                }
            })
            .catch(() => {});
    }

    function pushRecentBall(label, cssType) {
        state.recent_balls.push({ label, type: cssType });
        if (state.recent_balls.length > 12) {
            state.recent_balls = state.recent_balls.slice(-12);
        }
    }

    function updatePlayerStatLines() {
        const sStat = state.striker_id > 0 ? getPlayerStats(state.striker_id) : { runs: 0, balls: 0 };
        const nsStat = state.non_striker_id > 0 ? getPlayerStats(state.non_striker_id) : { runs: 0, balls: 0 };
        const bStat = state.bowler_id > 0 ? getPlayerStats(state.bowler_id) : { bowled_balls: 0, runs_conceded: 0, wickets: 0 };

        const sSr = sStat.balls > 0 ? ((sStat.runs / sStat.balls) * 100).toFixed(1) : '0.0';
        const nsSr = nsStat.balls > 0 ? ((nsStat.runs / nsStat.balls) * 100).toFixed(1) : '0.0';
        const bOvers = formatOvers(bStat.bowled_balls || 0);
        const bEcon = (bStat.bowled_balls || 0) > 0 ? ((bStat.runs_conceded / (bStat.bowled_balls / 6))).toFixed(2) : '0.00';

        strikerStatLine.innerHTML = `<span><strong>${sStat.runs || 0}</strong> (${sStat.balls || 0}b)</span><span>SR: ${sSr}</span>`;
        nonStrikerStatLine.innerHTML = `<span><strong>${nsStat.runs || 0}</strong> (${nsStat.balls || 0}b)</span><span>SR: ${nsSr}</span>`;
        bowlerStatLine.innerHTML = `<span>${bOvers} Ov &bull; <strong>${bStat.wickets || 0}-${bStat.runs_conceded || 0}</strong></span><span>Econ: ${bEcon}</span>`;
    }

    function renderRecentBalls() {
        recentBallStrip.innerHTML = '';
        if (!state.recent_balls || state.recent_balls.length === 0) {
            recentBallStrip.innerHTML = '<span class="small cp-muted">No balls bowled yet</span>';
            return;
        }
        state.recent_balls.forEach(item => {
            const chip = document.createElement('span');
            chip.className = 'sb-ball-chip ' + (item.type || 'dot');
            chip.textContent = item.label;
            recentBallStrip.appendChild(chip);
        });
    }

    function render(notice = '') {
        const currentRr = parseFloat(rr()) || 0;
        const projected = state.balls > 0 ? Math.round(currentRr * oversLimit) : 0;
        const wicketsLeft = Math.max(0, wicketsLimit - state.wickets);

        document.querySelector(".gully-big").textContent = state.runs + "/" + state.wickets;
        oversValueEl.textContent = overs();
        document.querySelector(".gully-crr").textContent = rr();
        projectedScoreEl.textContent = String(projected);
        wicketsLeftEl.textContent = String(wicketsLeft);
        freeHitBanner.classList.toggle('d-none', !state.is_free_hit || isInningsFinished());

        if (state.innings === 2 && state.target !== null) {
            const runsNeeded = Math.max(0, state.target - state.runs);
            const ballsRemaining = Math.max(0, (oversLimit * 6) - state.balls);
            const rrr = ballsRemaining > 0 ? ((runsNeeded / ballsRemaining) * 6).toFixed(2) : (runsNeeded > 0 ? '99.99' : '0.00');
            chaseSummaryPill.textContent = runsNeeded > 0
                ? `Target ${state.target} • Need ${runsNeeded} off ${ballsRemaining}b (RRR ${rrr})`
                : `Target ${state.target} Chased!`;
            chaseSummaryPill.classList.remove('d-none');
        } else {
            chaseSummaryPill.classList.add('d-none');
        }

        const finished = isInningsFinished();
        if (state.innings === 1 && finished) {
            inningsCompleteTitle.textContent = `${battingTeamName}: ${state.runs}/${state.wickets} (${overs()} Ov)`;
            inningsCompleteSub.textContent = `${bowlingTeamName} needs ${state.runs + 1} runs to win. Teams will swap for 2nd Innings.`;
            inningsCompleteBanner.classList.remove('d-none');
        } else {
            inningsCompleteBanner.classList.add('d-none');
        }

        if (endFirstInningsEarlyBtn) {
            endFirstInningsEarlyBtn.classList.toggle('d-none', state.innings !== 1 || finished);
        }

        if (state.innings === 2 && finished && state.target !== null) {
            if (state.runs >= state.target) {
                matchResultTitle.textContent = `${battingTeamName} won by ${wicketsLimit - state.wickets} wicket(s)!`;
            } else if (state.runs === state.target - 1) {
                matchResultTitle.textContent = `Match Tied (${state.runs}-${state.runs})!`;
            } else {
                const margin = (state.target - 1) - state.runs;
                matchResultTitle.textContent = `${bowlingTeamName} won by ${margin} run(s)!`;
            }
            matchResultBanner.classList.remove('d-none');
        } else {
            matchResultBanner.classList.add('d-none');
        }

        updatePlayerStatLines();
        renderRecentBalls();
        syncPlayerDropdowns(notice);
    }

    function saveHist() {
        history.push(JSON.stringify(state));
    }

    function swapStrike() {
        const tmp = state.striker_id;
        state.striker_id = state.non_striker_id;
        state.non_striker_id = tmp;
    }

    function hideNoBallOptions() {
        noBallOptionsBox.classList.add('d-none');
    }

    function openNoBallOptions() {
        if (!hasValidPlayers()) {
            syncPlayerDropdowns();
            return;
        }
        noBallOptionsBox.classList.toggle('d-none');
    }

    function undo() {
        hideNoBallOptions();
        if (!history.length) return;
        state = JSON.parse(history.pop());
        render();
        syncGully3D();
        autoSaveState(true);
    }

    function addRun(x) {
        hideNoBallOptions();
        if (!hasValidPlayers()) {
            syncPlayerDropdowns();
            return;
        }
        saveHist();

        const strikerStats = getPlayerStats(state.striker_id);
        const bowlerStats = getPlayerStats(state.bowler_id);

        strikerStats.runs += x;
        strikerStats.balls += 1;
        if (x === 4) strikerStats.fours += 1;
        if (x === 6) strikerStats.sixes += 1;
        bowlerStats.bowled_balls += 1;
        bowlerStats.runs_conceded += x;

        state.runs += x;
        state.balls += 1;
        state.is_free_hit = false;

        const chipType = x === 6 ? 'six' : (x === 4 ? 'four' : (x === 0 ? 'dot' : 'run'));
        pushRecentBall(String(x), chipType);

        if (x % 2 === 1) {
            swapStrike();
        }

        let notice = '';
        if (state.balls > 0 && state.balls % 6 === 0) {
            swapStrike();
            state.last_over_bowler_id = state.bowler_id;
            if (bowlingPlayerCount > 1) {
                state.bowler_id = 0;
                notice = 'Over complete! Choose a new bowler for the next over (previous over bowler cannot bowl consecutive overs).';
            } else {
                notice = 'Over complete! Only 1 bowler in team roster — add more bowlers in Team Players to rotate overs.';
            }
        } else if (state.balls % 6 === 1 && state.last_over_bowler_id > 0) {
            // Once the new over's first legal ball is bowled, clear previous-over restriction
            // only at the end of THIS over (handled when balls % 6 === 0 above).
        }

        render(notice);
        const legalIdx = Math.max(0, state.balls - 1);
        syncGully3D({
            id: Date.now(),
            over: Math.floor(legalIdx / 6),
            ball: (legalIdx % 6) + 1,
            runs: x,
            extras: 0,
            total_runs: x,
            extra_type: 'none',
            is_wicket: false,
            wicket_type: 'none'
        });
        autoSaveState();
    }

    function wide() {
        hideNoBallOptions();
        if (!hasValidPlayers()) {
            syncPlayerDropdowns();
            return;
        }
        saveHist();
        const bowlerStats = getPlayerStats(state.bowler_id);
        bowlerStats.runs_conceded += 1;
        state.runs += 1;
        pushRecentBall('Wd', 'extra');
        render();
        syncGully3D({
            id: Date.now(),
            over: Math.floor(state.balls / 6),
            ball: (state.balls % 6) + 1,
            runs: 0,
            extras: 1,
            total_runs: 1,
            extra_type: 'wide',
            is_wicket: false,
            wicket_type: 'none'
        });
        autoSaveState();
    }

    function nb(extraBatRuns = 0) {
        hideNoBallOptions();
        if (!hasValidPlayers()) {
            syncPlayerDropdowns();
            return;
        }
        saveHist();
        const strikerStats = getPlayerStats(state.striker_id);
        const bowlerStats = getPlayerStats(state.bowler_id);
        const totalBallRuns = 1 + extraBatRuns;

        if (extraBatRuns > 0) {
            strikerStats.runs += extraBatRuns;
            if (extraBatRuns === 4) strikerStats.fours += 1;
            if (extraBatRuns === 6) strikerStats.sixes += 1;
        }
        strikerStats.balls += 1;
        bowlerStats.runs_conceded += totalBallRuns;
        state.runs += totalBallRuns;
        state.is_free_hit = true;
        pushRecentBall(extraBatRuns > 0 ? `Nb+${extraBatRuns}` : 'Nb', 'extra');

        if (extraBatRuns % 2 === 1) {
            swapStrike();
        }

        render(`No Ball + ${extraBatRuns} run${extraBatRuns === 1 ? '' : 's'} (${totalBallRuns} total) — Free Hit next ball!`);
        syncGully3D({
            id: Date.now(),
            over: Math.floor(state.balls / 6),
            ball: (state.balls % 6) + 1,
            runs: extraBatRuns,
            extras: 1,
            total_runs: totalBallRuns,
            extra_type: 'no_ball',
            is_wicket: false,
            wicket_type: 'none'
        });
        autoSaveState();
    }

    function hideWicketOptions() {
        if (wicketOptionsBox) wicketOptionsBox.classList.add('d-none');
        pendingWicketType = '';
        pendingOutPlayerId = 0;
        pendingRunOutRuns = 0;
        if (wktFielderSelect) wktFielderSelect.value = '0';
        if (confirmWicketBtn) confirmWicketBtn.disabled = true;
        document.querySelectorAll('.wkt-type-btn').forEach(b => {
            b.classList.remove('btn-danger', 'active');
            b.classList.add('btn-outline-danger');
        });
    }

    function updateWicketSummary() {
        if (!wktSummaryText || !confirmWicketBtn) return;
        const typeLabels = {
            caught: 'Caught Out',
            run_out: 'Run Out',
            stumped: 'Stumped Out',
            lbw: 'LBW Out',
            bowled: 'Bowled',
            hit_wicket: 'Hit Wicket'
        };
        if (!pendingWicketType) {
            wktSummaryText.textContent = 'Choose a dismissal type above.';
            confirmWicketBtn.disabled = true;
            return;
        }
        const outId = pendingOutPlayerId || state.striker_id;
        const outName = playerNameMap[String(outId)] || 'Batsman';
        const fId = Number(wktFielderSelect ? wktFielderSelect.value : 0) || 0;
        const fName = fId > 0 ? (playerNameMap[String(fId)] || 'Fielder') : '';
        let msg = `${outName} — ${typeLabels[pendingWicketType] || pendingWicketType}`;
        if (fName) msg += ` (by ${fName})`;
        if (pendingWicketType === 'run_out' && pendingRunOutRuns > 0) msg += ` + ${pendingRunOutRuns} run(s)`;
        const isFreeHitProtected = state.is_free_hit && pendingWicketType !== 'run_out';
        if (isFreeHitProtected) {
            wktSummaryText.textContent = `FREE HIT! ${outName} (${typeLabels[pendingWicketType] || pendingWicketType}) is NOT OUT — continues batting!`;
            wktSummaryText.className = 'small fw-bold text-warning';
            confirmWicketBtn.innerHTML = '<i class="fas fa-shield-halved me-1"></i> Call Not Out (Free Hit)';
            confirmWicketBtn.classList.remove('btn-danger');
            confirmWicketBtn.classList.add('btn-warning', 'text-dark');
        } else {
            wktSummaryText.textContent = msg;
            wktSummaryText.className = 'small text-warning';
            confirmWicketBtn.innerHTML = '<i class="fas fa-check me-1"></i> Confirm Wicket';
            confirmWicketBtn.classList.remove('btn-warning', 'text-dark');
            confirmWicketBtn.classList.add('btn-danger');
        }
        confirmWicketBtn.disabled = false;
    }

    function selectWicketType(wType) {
        pendingWicketType = wType;
        pendingOutPlayerId = state.striker_id;
        pendingRunOutRuns = 0;

        document.querySelectorAll('.wkt-type-btn').forEach(b => {
            const active = b.dataset.wktType === wType;
            b.classList.toggle('btn-danger', active);
            b.classList.toggle('active', active);
            b.classList.toggle('btn-outline-danger', !active);
        });

        // Show "Which batsman got out?" picker for Run Out & Caught Out
        if ((wType === 'run_out' || wType === 'caught') && wktOutPlayerSection && wktOutPlayerChoices) {
            wktOutTypeLabel.textContent = wType === 'run_out' ? 'Run Out' : 'Caught Out';
            const candidates = [];
            if (state.striker_id > 0) {
                candidates.push({ id: state.striker_id, role: 'Striker', name: playerNameMap[String(state.striker_id)] || 'Striker' });
            }
            if (state.non_striker_id > 0 && state.non_striker_id !== state.striker_id) {
                candidates.push({ id: state.non_striker_id, role: 'Non-Striker', name: playerNameMap[String(state.non_striker_id)] || 'Non-Striker' });
            }
            wktOutPlayerChoices.innerHTML = candidates.map((c, idx) => `
                <button type="button" class="btn btn-sm ${idx === 0 ? 'btn-danger active' : 'btn-outline-light'} wkt-out-player-btn" data-out-pid="${c.id}">
                    ${c.name} <span class="opacity-75">(${c.role})</span>
                </button>
            `).join('');
            wktOutPlayerSection.classList.remove('d-none');
        } else if (wktOutPlayerSection) {
            wktOutPlayerSection.classList.add('d-none');
        }

        // Show Fielder dropdown for Caught Out, Run Out, Stumped Out
        if (['caught', 'run_out', 'stumped'].includes(wType) && wktFielderSection && wktFielderLabel) {
            wktFielderLabel.textContent = wType === 'caught'
                ? 'Caught by (Bowling Team Player)'
                : (wType === 'run_out' ? 'Run Out by (Fielder)' : 'Stumped by (Wicketkeeper / Fielder)');
            wktFielderSection.classList.remove('d-none');
        } else if (wktFielderSection) {
            wktFielderSection.classList.add('d-none');
            if (wktFielderSelect) wktFielderSelect.value = '0';
        }

        // Optional completed runs for Run Out
        if (wktRunOutRunsSection) {
            wktRunOutRunsSection.classList.toggle('d-none', wType !== 'run_out');
            document.querySelectorAll('.wkt-ro-run-btn').forEach(b => b.classList.toggle('active', b.dataset.roRun === '0'));
        }

        updateWicketSummary();
    }

    function openWicketOptions() {
        hideNoBallOptions();
        if (!hasValidPlayers()) {
            syncPlayerDropdowns();
            return;
        }
        if (!wicketOptionsBox) {
            wicket('bowled', state.striker_id, 0, 0);
            return;
        }
        const opening = wicketOptionsBox.classList.contains('d-none');
        hideWicketOptions();
        if (opening) {
            wicketOptionsBox.classList.remove('d-none');
            updateWicketSummary();
        }
    }

    function wicket(wicketType = 'bowled', outPlayerId = 0, fielderId = 0, runOutRuns = 0) {
        hideNoBallOptions();
        hideWicketOptions();
        if (!hasValidPlayers()) {
            syncPlayerDropdowns();
            return;
        }
        saveHist();

        const targetOutId = (outPlayerId > 0 && (outPlayerId === state.striker_id || outPlayerId === state.non_striker_id))
            ? outPlayerId
            : state.striker_id;
        const strikerStats = getPlayerStats(state.striker_id);
        const bowlerStats = getPlayerStats(state.bowler_id);
        const extraBatRuns = wicketType === 'run_out' ? Math.max(0, Number(runOutRuns) || 0) : 0;
        const outName = playerNameMap[String(targetOutId)] || 'Batsman';
        const fName = fielderId > 0 ? (playerNameMap[String(fielderId)] || '') : '';
        const typePretty = {
            caught: 'Caught Out',
            run_out: 'Run Out',
            stumped: 'Stumped Out',
            lbw: 'LBW Out',
            bowled: 'Bowled',
            hit_wicket: 'Hit Wicket'
        }[wicketType] || 'Out';

        // Official Free Hit Rule: Caught, LBW, Hit Wicket, Bowled, Stumped are NOT OUT!
        // Only Run Out can dismiss a batsman on a Free Hit.
        if (state.is_free_hit && wicketType !== 'run_out') {
            strikerStats.balls += 1;
            bowlerStats.bowled_balls += 1;
            state.balls += 1;
            state.is_free_hit = false;
            pushRecentBall('FH•0', 'dot');

            const overCompleted = state.balls > 0 && state.balls % 6 === 0;
            if (overCompleted) {
                swapStrike();
                state.last_over_bowler_id = state.bowler_id;
                if (bowlingPlayerCount > 1) {
                    state.bowler_id = 0;
                }
            }

            let fhNotice = `FREE HIT! ${outName} (${typePretty}) is NOT OUT — continues batting!`;
            if (overCompleted && bowlingPlayerCount > 1) {
                fhNotice += ' Over complete — choose a new Bowler.';
            }
            render(fhNotice);
            const fhIdx = Math.max(0, state.balls - 1);
            syncGully3D({
                id: Date.now(),
                over: Math.floor(fhIdx / 6),
                ball: (fhIdx % 6) + 1,
                runs: 0,
                extras: 0,
                total_runs: 0,
                extra_type: 'none',
                is_wicket: false,
                wicket_type: 'none'
            });
            autoSaveState();
            return;
        }

        strikerStats.balls += 1;
        if (extraBatRuns > 0) {
            strikerStats.runs += extraBatRuns;
            bowlerStats.runs_conceded += extraBatRuns;
            state.runs += extraBatRuns;
        }
        bowlerStats.bowled_balls += 1;
        if (wicketType !== 'run_out') {
            bowlerStats.wickets += 1;
        }

        // Credit fielding stats for Caught / Run Out / Stumped
        if (fielderId > 0) {
            const fielderStats = getPlayerStats(fielderId);
            if (wicketType === 'caught') fielderStats.catches += 1;
            else if (wicketType === 'run_out') fielderStats.runouts += 1;
            else if (wicketType === 'stumped') fielderStats.stumpings += 1;
        }

        if (!state.out_player_ids.includes(targetOutId)) {
            state.out_player_ids.push(targetOutId);
        }
        if (!state.dismissals || typeof state.dismissals !== 'object' || Array.isArray(state.dismissals)) {
            state.dismissals = {};
        }
        const bowlerNameTxt = playerNameMap[String(state.bowler_id)] || 'Bowler';
        const fielderNameTxt = fielderId > 0 ? (playerNameMap[String(fielderId)] || '') : '';
        const dismMap = {
            caught: fielderNameTxt ? `c ${fielderNameTxt} b ${bowlerNameTxt}` : `c & b ${bowlerNameTxt}`,
            run_out: fielderNameTxt ? `run out (${fielderNameTxt})` : 'run out',
            stumped: fielderNameTxt ? `st ${fielderNameTxt} b ${bowlerNameTxt}` : `st b ${bowlerNameTxt}`,
            lbw: `lbw b ${bowlerNameTxt}`,
            bowled: `b ${bowlerNameTxt}`,
            hit_wicket: `hit wicket b ${bowlerNameTxt}`
        };
        state.dismissals[String(targetOutId)] = dismMap[wicketType] || 'out';

        state.wickets += 1;
        state.balls += 1;
        state.is_free_hit = false;

        const shortTag = {
            caught: 'W (C)',
            run_out: 'W (RO)',
            stumped: 'W (St)',
            lbw: 'W (LBW)',
            bowled: 'W (B)',
            hit_wicket: 'W (HW)'
        }[wicketType] || 'W';
        pushRecentBall(extraBatRuns > 0 ? `${extraBatRuns}+${shortTag}` : shortTag, 'wicket');

        const overCompleted = state.balls > 0 && state.balls % 6 === 0;
        if (overCompleted) {
            state.last_over_bowler_id = state.bowler_id;
            if (bowlingPlayerCount > 1) {
                state.bowler_id = 0;
            }
        }

        let notice = '';
        if (state.wickets < wicketsLimit) {
            const wasNonStriker = (targetOutId === state.non_striker_id);
            if (wasNonStriker) {
                state.non_striker_id = 0;
            } else {
                state.striker_id = 0;
            }
            const slotLabel = wasNonStriker ? 'Non-Striker' : 'Striker';
            notice = `${outName} (${typePretty}${fName ? ' by ' + fName : ''})! Select the next ${slotLabel} above.`;
            if (overCompleted && bowlingPlayerCount > 1) {
                notice += ' Over complete — choose a new Bowler too.';
            }
        } else {
            notice = `${outName} (${typePretty}${fName ? ' by ' + fName : ''})! All out / wickets limit reached!`;
        }

        render(notice);
        const wIdx = Math.max(0, state.balls - 1);
        syncGully3D({
            id: Date.now(),
            over: Math.floor(wIdx / 6),
            ball: (wIdx % 6) + 1,
            runs: extraBatRuns,
            extras: 0,
            total_runs: extraBatRuns,
            extra_type: 'none',
            is_wicket: true,
            wicket_type: wicketType,
            out_player_id: targetOutId,
            fielder_id: fielderId > 0 ? fielderId : null
        });
        autoSaveState();
    }

    strikerEl.addEventListener('change', () => {
        const picked = Number(strikerEl.value) || 0;
        if (picked > 0 && state.out_player_ids.includes(picked)) {
            render('That batsman is already OUT and cannot bat again.');
            return;
        }
        state.striker_id = picked;
        render();
        syncGully3D();
        autoSaveState();
    });

    nonStrikerEl.addEventListener('change', () => {
        const picked = Number(nonStrikerEl.value) || 0;
        if (picked > 0 && state.out_player_ids.includes(picked)) {
            render('That batsman is already OUT and cannot bat again.');
            return;
        }
        state.non_striker_id = picked;
        render();
        syncGully3D();
        autoSaveState();
    });

    bowlerEl.addEventListener('change', () => {
        const picked = Number(bowlerEl.value) || 0;
        if (picked > 0 && state.last_over_bowler_id > 0 && picked === state.last_over_bowler_id && bowlingPlayerCount > 1) {
            render('That bowler bowled the previous over and cannot bowl two overs in a row.');
            return;
        }
        state.bowler_id = picked;
        render();
        syncGully3D();
        autoSaveState();
    });

    swapStrikeBtn.addEventListener('click', () => {
        swapStrike();
        render();
        syncGully3D();
        autoSaveState();
    });

    cancelNoBallBtn.addEventListener('click', hideNoBallOptions);
    if (cancelWicketBtn) cancelWicketBtn.addEventListener('click', hideWicketOptions);
    if (wktFielderSelect) wktFielderSelect.addEventListener('change', updateWicketSummary);
    if (confirmWicketBtn) {
        confirmWicketBtn.addEventListener('click', () => {
            if (!pendingWicketType) return;
            const fid = Number(wktFielderSelect ? wktFielderSelect.value : 0) || 0;
            wicket(pendingWicketType, pendingOutPlayerId || state.striker_id, fid, pendingRunOutRuns);
        });
    }

    function submitSecondInningsTransition() {
        document.getElementById('prepare-inn2-json').value = JSON.stringify(state);
        document.getElementById('prepareSecondInningsForm').submit();
    }

    if (startSecondInningsBtn) {
        startSecondInningsBtn.addEventListener('click', submitSecondInningsTransition);
    }

    if (endFirstInningsEarlyBtn) {
        endFirstInningsEarlyBtn.addEventListener('click', () => {
            if (confirm('End 1st Innings now and swap teams for the 2nd Innings?')) {
                submitSecondInningsTransition();
            }
        });
    }

    root.addEventListener("click", e => {
        const btn = e.target.closest('button');
        if (!btn) return;

        if (btn.dataset.run !== undefined) {
            hideWicketOptions();
            addRun(parseInt(btn.dataset.run, 10));
        } else if (btn.dataset.extra === "wd") {
            hideWicketOptions();
            wide();
        } else if (btn.dataset.extra === "nb") {
            hideWicketOptions();
            openNoBallOptions();
        } else if (btn.dataset.nbRun !== undefined) {
            nb(parseInt(btn.dataset.nbRun, 10));
        } else if (btn.dataset.wicket) {
            openWicketOptions();
        } else if (btn.dataset.wktType) {
            selectWicketType(btn.dataset.wktType);
        } else if (btn.dataset.outPid) {
            pendingOutPlayerId = parseInt(btn.dataset.outPid, 10);
            document.querySelectorAll('.wkt-out-player-btn').forEach(b => {
                const active = b === btn;
                b.classList.toggle('btn-danger', active);
                b.classList.toggle('active', active);
                b.classList.toggle('btn-outline-light', !active);
            });
            updateWicketSummary();
        } else if (btn.dataset.roRun !== undefined) {
            pendingRunOutRuns = parseInt(btn.dataset.roRun, 10) || 0;
            document.querySelectorAll('.wkt-ro-run-btn').forEach(b => b.classList.toggle('active', b === btn));
            updateWicketSummary();
        } else if (btn.dataset.undo) {
            hideWicketOptions();
            undo();
        }
    });

    document.getElementById("gully-save").onclick = function() {
        const hasStartedPlay = state.balls > 0 || state.wickets > 0;
        if (!hasValidPlayers() && !hasStartedPlay) {
            syncPlayerDropdowns('Cannot save: select Striker, Non-Striker, and Bowler first.');
            return;
        }
        document.getElementById("gully-json-field").value = JSON.stringify(state);
        document.getElementById("gully-save-form").submit();
    };

    render();
    syncGully3D();
    </script>

<?php endif; ?>

</div>
</div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
