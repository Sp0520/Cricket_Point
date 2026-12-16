<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';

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
                    'out_player_ids' => [],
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
            $st = $pdo->prepare("
                UPDATE matches
                SET gully_state = :g,
                    batting_team_id = :bat,
                    bowling_team_id = :bowl
                WHERE id = :id
            ");
            $st->execute([
                ':g' => json_encode($decoded),
                ':bat' => (int)$decoded['batting_team_id'],
                ':bowl' => (int)$decoded['bowling_team_id'],
                ':id' => $formMatchId,
            ]);

            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => true]);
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

$teamNamesMap = [];
if ($currentMatch) {
    if ($teamAId > 0) {
        $teamNamesMap[$teamAId] = (string)($currentMatch['team_a_name'] ?? 'Team A');
    }
    if ($teamBId > 0) {
        $teamNamesMap[$teamBId] = (string)($currentMatch['team_b_name'] ?? 'Team B');
    }
}

$battingTeamId = $isMatchReady ? (int)$parsedState['batting_team_id'] : 0;
$bowlingTeamId = $isMatchReady ? (int)$parsedState['bowling_team_id'] : 0;
$tossWinnerId = $isMatchReady ? (int)$parsedState['toss_winner_id'] : 0;
$tossDecision = $isMatchReady ? (string)$parsedState['toss_decision'] : '';

$battingPlayers = $battingTeamId > 0 ? ($playersByTeam[$battingTeamId] ?? []) : [];
$bowlingPlayers = $bowlingTeamId > 0 ? ($playersByTeam[$bowlingTeamId] ?? []) : [];

require_once __DIR__ . '/header.php';
?>

<style>
.toss-coin-box {
    width: 82px;
    height: 82px;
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
    box-shadow: 0 0 24px rgba(250, 204, 21, 0.35);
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
    background: rgba(255, 255, 255, 0.03);
    color: #eef8f3;
    border-radius: 12px;
    padding: 0.85rem 1rem;
    transition: all 0.18s ease;
    cursor: pointer;
    text-align: center;
}
.team-pick-btn:hover {
    border-color: rgba(21, 209, 122, 0.55);
    background: rgba(21, 209, 122, 0.08);
}
.team-pick-btn.active {
    border-color: #15d17a;
    background: rgba(21, 209, 122, 0.18);
    box-shadow: 0 0 0 2px rgba(21, 209, 122, 0.25);
}
</style>

<div class="admin-shell">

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
            <input type="hidden" name="action" value="reset_setup">
            <input type="hidden" name="match_id" value="<?= (int)$currentMatch['id'] ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger">
                <i class="fas fa-rotate-left me-1"></i> Reset Toss &amp; Players
            </button>
        </form>
    </div>

    <div id="gully-root" data-initial='<?= h(json_encode($parsedState)) ?>'>

        <!-- Active Batsmen & Bowler Bar -->
        <div class="cp-card p-3 mb-3 border border-secondary">
            <div class="row g-2 align-items-end">
                <div class="col-md-4">
                    <label class="form-label small fw-semibold mb-1">
                        Striker (<?= h($teamNamesMap[$battingTeamId] ?? 'Batting') ?>)
                    </label>
                    <select id="liveStriker" class="form-select form-select-sm">
                        <option value="">-- Select Striker --</option>
                        <?php foreach ($battingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-name="<?= h($p['full_name']) ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-1 text-center">
                    <button type="button" id="swapStrikeBtn" class="btn btn-sm btn-outline-info w-100" title="Swap Striker and Non-Striker">
                        <i class="fas fa-right-left"></i>
                    </button>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold mb-1">
                        Non-Striker (<?= h($teamNamesMap[$battingTeamId] ?? 'Batting') ?>)
                    </label>
                    <select id="liveNonStriker" class="form-select form-select-sm">
                        <option value="">-- Select Non-Striker --</option>
                        <?php foreach ($battingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-name="<?= h($p['full_name']) ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold mb-1">
                        Bowler (<?= h($teamNamesMap[$bowlingTeamId] ?? 'Bowling') ?>)
                    </label>
                    <select id="liveBowler" class="form-select form-select-sm">
                        <option value="">-- Select Bowler --</option>
                        <?php foreach ($bowlingPlayers as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-name="<?= h($p['full_name']) ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div id="liveRulesHint" class="small cp-muted mt-2 d-none"></div>
            <div id="livePlayerGateAlert" class="alert alert-warning mt-2 mb-0 py-2 small d-none"></div>
        </div>

        <!-- 3D Stadium & Score Live Preview -->
        <div class="mb-4 rounded-3 overflow-hidden border border-secondary position-relative" style="height: 320px; background: #060b10;">
            <div id="gullyField3d" style="width: 100%; height: 100%;"></div>
            <span class="badge bg-dark bg-opacity-75 border border-success text-success position-absolute top-0 start-0 m-2" style="z-index: 6;">
                <i class="fas fa-vr-cardboard me-1"></i> 3D Ground Preview
            </span>
        </div>

        <div class="text-center">
            <h1 class="gully-big">0/0 (0.0 Ov)</h1>
            <div class="gully-crr mb-3">CRR 0.00</div>

            <div class="d-flex flex-wrap gap-2 justify-content-center" id="scoringControls">
                <button class="btn btn-success score-action-btn" data-run="0">0</button>
                <button class="btn btn-success score-action-btn" data-run="1">1</button>
                <button class="btn btn-success score-action-btn" data-run="2">2</button>
                <button class="btn btn-success score-action-btn" data-run="3">3</button>
                <button class="btn btn-success score-action-btn" data-run="4">4</button>
                <button class="btn btn-success score-action-btn" data-run="6">6</button>
                <button class="btn btn-warning score-action-btn" data-extra="wd">Wide</button>
                <button class="btn btn-warning score-action-btn" data-extra="nb">No Ball</button>
                <button class="btn btn-danger score-action-btn" data-wicket="1">Wicket</button>
                <button class="btn btn-dark" data-undo="1">Undo</button>
            </div>

            <div id="noBallOptionsBox" class="cp-card p-3 mt-3 mx-auto border border-warning d-none" style="max-width: 640px; background: rgba(250, 204, 21, 0.08);">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold text-warning small">
                        <i class="fas fa-triangle-exclamation me-1"></i> No Ball &mdash; Select Runs Scored
                    </span>
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="cancelNoBallBtn">Cancel</button>
                </div>
                <div class="d-flex flex-wrap gap-2 justify-content-center">
                    <button type="button" class="btn btn-warning btn-sm fw-bold score-action-btn" data-nb-run="0">NB + 0 (1)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold score-action-btn" data-nb-run="1">NB + 1 (2)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold score-action-btn" data-nb-run="2">NB + 2 (3)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold score-action-btn" data-nb-run="3">NB + 3 (4)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold score-action-btn" data-nb-run="4">NB + 4 (5)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold score-action-btn" data-nb-run="5">NB + 5 (6)</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold score-action-btn" data-nb-run="6">NB + 6 (7)</button>
                </div>
            </div>

            <hr>

            <button id="gully-save" class="btn btn-outline-success">Save Scoreboard</button>
            <div id="saveStatusText" class="small cp-muted mt-2"></div>
        </div>

        <form id="gully-save-form" method="post" class="d-none">
            <input type="hidden" name="action" value="save_score">
            <input type="hidden" name="match_id" value="<?= (int)$matchId ?>">
            <input type="hidden" name="gully_json" id="gully-json-field">
        </form>
    </div>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/three@0.128.0/examples/js/controls/OrbitControls.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.2/gsap.min.js"></script>
    <script src="<?= h(url_for('js/cricket_field.js')) ?>?v=<?= @filemtime(__DIR__ . '/js/cricket_field.js') ?: '2' ?>"></script>

    <script>
    const root = document.getElementById("gully-root");
    const battingTeamName = <?= json_encode($teamNamesMap[$battingTeamId] ?? 'Batting XI') ?>;
    const wicketsLimit = <?= (int)($currentMatch['wickets_limit'] ?? 10) ?>;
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
    state.runs = Number(state.runs) || 0;
    state.wickets = Number(state.wickets) || 0;
    state.balls = Number(state.balls) || 0;
    state.striker_id = Number(state.striker_id) || 0;
    state.non_striker_id = Number(state.non_striker_id) || 0;
    state.bowler_id = Number(state.bowler_id) || 0;
    state.last_over_bowler_id = Number(state.last_over_bowler_id) || 0;
    if (!Array.isArray(state.out_player_ids)) {
        state.out_player_ids = [];
    } else {
        state.out_player_ids = state.out_player_ids.map(Number).filter(id => id > 0);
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
            state.player_stats[key] = { runs: 0, balls: 0, bowled_balls: 0, runs_conceded: 0, wickets: 0 };
        }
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

    function hasValidPlayers() {
        if (isInningsAllOut()) {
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
            if (isInningsAllOut()) {
                msg = 'Innings Complete! Wickets limit reached.';
            } else if (state.striker_id > 0 && state.striker_id === state.non_striker_id) {
                msg += 'Striker and Non-Striker cannot be the same batsman.';
            } else if (state.bowler_id === 0 && state.last_over_bowler_id > 0 && bowlingPlayerCount > 1) {
                msg += 'Over complete! Choose a new bowler for this over (previous over bowler cannot bowl 2 overs in a row).';
            } else {
                msg += 'Please select Striker, Non-Striker, and Bowler above before scoring.';
            }
            gateAlert.textContent = customNotice || msg;
            gateAlert.className = 'alert alert-warning mt-2 mb-0 py-2 small';
        } else if (customNotice) {
            gateAlert.textContent = customNotice;
            gateAlert.className = 'alert alert-info mt-2 mb-0 py-2 small';
        } else {
            gateAlert.classList.add('d-none');
        }
    }

    function syncGully3D(ballEvent = null) {
        if (!gullyField3d) return;
        const sStats = getPlayerStats(state.striker_id);
        const nsStats = getPlayerStats(state.non_striker_id);
        const bStats = getPlayerStats(state.bowler_id);

        const data = {
            match_name: <?= json_encode($currentMatch['match_name'] ?? 'Live Score Board') ?>,
            status: <?= json_encode($currentMatch['status'] ?? 'live') ?>,
            innings: 1,
            batting_team: { name: battingTeamName },
            score: {
                total_runs: state.runs,
                wickets: state.wickets,
                overs: overs(),
                run_rate: parseFloat(rr()) || 0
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
            last_six_balls: [],
            last_ball_details: ballEvent
        };
        gullyField3d.updateState(data);
        if (ballEvent && !gullyField3d.isAnimating) {
            gullyField3d.triggerLiveBallSequence(ballEvent);
        }
    }

    function autoSaveState() {
        const hasStartedPlay = state.balls > 0 || state.wickets > 0;
        if (!hasValidPlayers() && !hasStartedPlay) return;
        const body = new FormData();
        body.append('action', 'save_score');
        body.append('ajax', '1');
        body.append('match_id', String(<?= (int)$matchId ?>));
        body.append('gully_json', JSON.stringify(state));

        fetch('live_score_board.php', { method: 'POST', body })
            .then(r => r.json())
            .then(res => {
                if (res && res.success) {
                    saveStatusText.textContent = 'Auto-saved at ' + new Date().toLocaleTimeString();
                } else if (res && res.error) {
                    saveStatusText.textContent = res.error;
                }
            })
            .catch(() => {});
    }

    function render(notice = '') {
        document.querySelector(".gully-big").innerHTML =
            state.runs + "/" + state.wickets + " (" + overs() + " Ov)";
        document.querySelector(".gully-crr").innerHTML = "CRR " + rr();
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
        autoSaveState();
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
        bowlerStats.bowled_balls += 1;
        bowlerStats.runs_conceded += x;

        state.runs += x;
        state.balls += 1;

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
        syncGully3D({ id: Date.now(), runs: x, extra_type: 'none', is_wicket: false, wicket_type: 'none' });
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
        render();
        syncGully3D({ id: Date.now(), runs: 0, extra_type: 'wide', is_wicket: false, wicket_type: 'none' });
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
        }
        strikerStats.balls += 1;
        bowlerStats.runs_conceded += totalBallRuns;
        state.runs += totalBallRuns;

        if (extraBatRuns % 2 === 1) {
            swapStrike();
        }

        render(`No Ball + ${extraBatRuns} run${extraBatRuns === 1 ? '' : 's'} (${totalBallRuns} total) — Free Hit next ball!`);
        syncGully3D({ id: Date.now(), runs: extraBatRuns, extra_type: 'no_ball', is_wicket: false, wicket_type: 'none' });
        autoSaveState();
    }

    function wicket() {
        hideNoBallOptions();
        if (!hasValidPlayers()) {
            syncPlayerDropdowns();
            return;
        }
        saveHist();

        const strikerStats = getPlayerStats(state.striker_id);
        const bowlerStats = getPlayerStats(state.bowler_id);

        strikerStats.balls += 1;
        bowlerStats.bowled_balls += 1;
        bowlerStats.wickets += 1;

        if (!state.out_player_ids.includes(state.striker_id)) {
            state.out_player_ids.push(state.striker_id);
        }

        state.wickets += 1;
        state.balls += 1;

        const overCompleted = state.balls > 0 && state.balls % 6 === 0;
        if (overCompleted) {
            state.last_over_bowler_id = state.bowler_id;
            if (bowlingPlayerCount > 1) {
                state.bowler_id = 0;
            }
        }

        let notice = '';
        if (state.wickets < wicketsLimit) {
            state.striker_id = 0;
            if (overCompleted && bowlingPlayerCount > 1) {
                notice = 'Wicket & Over complete! Select the next Striker (out batsmen cannot bat again) and choose a new Bowler.';
            } else {
                notice = 'Wicket! Select the next Striker above (out batsmen cannot bat again).';
            }
        } else {
            notice = 'All out / wickets limit reached!';
        }

        render(notice);
        syncGully3D({ id: Date.now(), runs: 0, extra_type: 'none', is_wicket: true, wicket_type: 'bowled' });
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

    root.addEventListener("click", e => {
        const btn = e.target.closest('button');
        if (!btn) return;

        if (btn.dataset.run !== undefined) {
            addRun(parseInt(btn.dataset.run, 10));
        } else if (btn.dataset.extra === "wd") {
            wide();
        } else if (btn.dataset.extra === "nb") {
            openNoBallOptions();
        } else if (btn.dataset.nbRun !== undefined) {
            nb(parseInt(btn.dataset.nbRun, 10));
        } else if (btn.dataset.wicket) {
            wicket();
        } else if (btn.dataset.undo) {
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
