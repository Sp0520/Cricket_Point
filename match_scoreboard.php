<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/database/cricket_db.php';

$pdo = db();
$match_id = (int)($_GET['match_id'] ?? 0);
$innings = max(1, min(2, (int)($_GET['innings'] ?? 1)));
$forceDemo = isset($_GET['demo']) && $_GET['demo'] === '1';

// Load recent matches for quick switcher & fallback selection
$recentMatches = [];
try {
    $recentMatches = $pdo->query("
        SELECT id, match_name, match_date, status, venue
        FROM matches
        ORDER BY CASE WHEN status = 'live' THEN 0 ELSE 1 END, id DESC
        LIMIT 20
    ")->fetchAll() ?: [];
} catch (Throwable $e) {
    $recentMatches = [];
}

if ($match_id <= 0 && !$forceDemo && !empty($recentMatches)) {
    $match_id = (int)$recentMatches[0]['id'];
}

$match = ($match_id > 0 && !$forceDemo) ? get_match_details($match_id) : null;
$isDemoMode = ($match === null);
$isScoreboardReady = $isDemoMode;
$hasGullyReady = false;
$canScoreLive = false;
$liveBatPlayers = [];
$liveBowlPlayers = [];
$liveScorePlayersMap = [];
$liveGullyInitial = null;
$liveWicketsLimit = 10;
$myFantasyScore = null;
if (!$isDemoMode && !empty($_SESSION['user']['id']) && $match_id > 0) {
    try {
        require_once __DIR__ . '/lib/cricket_math.php';
        $uid = (int)$_SESSION['user']['id'];
        $stFx = $pdo->prepare('SELECT id, team_name, captain_player_id, vice_captain_player_id FROM fantasy_teams WHERE user_id = :u AND match_id = :m LIMIT 1');
        $stFx->execute([':u' => $uid, ':m' => $match_id]);
        $fxRow = $stFx->fetch();
        if ($fxRow) {
            $stFp = $pdo->prepare('SELECT player_id FROM fantasy_team_players WHERE fantasy_team_id = :ftid');
            $stFp->execute([':ftid' => (int)$fxRow['id']]);
            $pIds = array_map('intval', array_column($stFp->fetchAll() ?: [], 'player_id'));
            $ptsMap = [];
            $stPt = $pdo->prepare('SELECT player_id, COALESCE(SUM(points), 0) AS pts FROM player_match_stats WHERE match_id = :m GROUP BY player_id');
            $stPt->execute([':m' => $match_id]);
            foreach ($stPt->fetchAll() ?: [] as $pr) $ptsMap[(int)$pr['player_id']] = (float)$pr['pts'];
            $calc = cp_score_fantasy_team($ptsMap, $pIds, (int)$fxRow['captain_player_id'], (int)$fxRow['vice_captain_player_id']);
            $myFantasyScore = [
                'team_name' => (string)$fxRow['team_name'],
                'total_points' => $calc['total_points'],
            ];
        }
    } catch (Throwable $e) {
    }
}

if (!$isDemoMode) {
    $ballCount = 0;
    try {
        $stCnt = $pdo->prepare("SELECT COUNT(*) FROM ball_by_ball WHERE match_id = :mid AND innings = :inn");
        $stCnt->execute([':mid' => $match_id, ':inn' => $innings]);
        $ballCount = (int)$stCnt->fetchColumn();
    } catch (Throwable $e) {
        $ballCount = 0;
    }

    $gullyState = !empty($match['gully_state'])
        ? json_decode((string)$match['gully_state'], true)
        : null;

    $gHasPlay = is_array($gullyState) && (((int)($gullyState['balls'] ?? 0) > 0) || ((int)($gullyState['wickets'] ?? 0) > 0));
    $hasGullyReady = is_array($gullyState)
        && !empty($gullyState['started'])
        && (int)($gullyState['batting_team_id'] ?? 0) > 0
        && (int)($gullyState['bowling_team_id'] ?? 0) > 0
        && ($gHasPlay || (
            (int)($gullyState['striker_id'] ?? 0) > 0
            && (int)($gullyState['non_striker_id'] ?? 0) > 0
            && (int)($gullyState['bowler_id'] ?? 0) > 0
            && (int)$gullyState['striker_id'] !== (int)$gullyState['non_striker_id']
        ));

    $hasBallByBallReady = $ballCount > 0
        && (int)($match['batting_team_id'] ?? 0) > 0
        && (int)($match['bowling_team_id'] ?? 0) > 0;

    $isScoreboardReady = ($hasGullyReady || $hasBallByBallReady);
    $liveWicketsLimit = max(1, (int)($match['wickets_limit'] ?? 10));

    $canScoreLive = can_access_match_row($match);
    if ($canScoreLive && $hasGullyReady) {
        $liveGullyInitial = $gullyState;
        $gBatTid = (int)($gullyState['batting_team_id'] ?? 0);
        $gBowlTid = (int)($gullyState['bowling_team_id'] ?? 0);
        if ($gBatTid > 0 && $gBowlTid > 0) {
            try {
                $stLp = $pdo->prepare("
                    SELECT p.id, p.full_name, tp.team_id
                    FROM players p
                    JOIN team_players tp ON tp.player_id = p.id
                    WHERE tp.team_id IN (:t1, :t2)
                    ORDER BY p.full_name
                ");
                $stLp->execute([':t1' => $gBatTid, ':t2' => $gBowlTid]);
                foreach ($stLp->fetchAll() ?: [] as $row) {
                    $pid = (int)$row['id'];
                    $tid = (int)$row['team_id'];
                    $liveScorePlayersMap[(string)$pid] = (string)$row['full_name'];
                    if ($tid === $gBatTid) $liveBatPlayers[] = $row;
                    if ($tid === $gBowlTid) $liveBowlPlayers[] = $row;
                }
            } catch (Throwable $e) {
            }
        }
    }
}

if ($isDemoMode) {
    $match = [
        'id' => 0,
        'match_name' => 'Royal Strikers vs Emerald Titans',
        'venue' => 'Cricket Points International Arena',
        'match_date' => date('Y-m-d'),
        'status' => 'live',
        'overs_limit' => 20,
        'total_overs' => 20,
        'batting_team_name' => 'Royal Strikers',
        'bowling_team_name' => 'Emerald Titans',
    ];
}

$oversLimit = (int)($match['overs_limit'] ?? $match['total_overs'] ?? 20);
if ($oversLimit <= 0) {
    $oversLimit = 20;
}

require_once __DIR__ . '/header.php';
?>

<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;600;700;800;900&display=swap" rel="stylesheet">

<link rel="stylesheet" href="css/scoreboard.css?v=<?= @filemtime(__DIR__ . '/css/scoreboard.css') ?: '1' ?>">

<div class="container-fluid px-2 px-md-3 pb-4">
    <!-- Top Match Bar -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <span class="badge rounded-pill px-2 py-1" style="background: rgba(21,209,122,0.16); border: 1px solid rgba(21,209,122,0.45); color: #4ade80;">
                    <span class="live-dot me-1"></span> <?= $isDemoMode ? '3D STADIUM SHOWCASE' : 'LIVE 3D BROADCAST' ?>
                </span>
                <span class="badge bg-dark border border-secondary text-info" id="stadiumPresetBadge">SETUP: NORMAL</span>
            </div>
            <h3 class="fw-bold mb-0 text-white"><?= h($match['match_name']) ?></h3>
            <div class="small cp-muted">
                <i class="fas fa-location-dot me-1 text-success"></i><?= h($match['venue'] ?: 'Stadium Arena') ?>
                <span class="mx-2">•</span>
                <i class="far fa-calendar me-1"></i><?= h($match['match_date']) ?>
            </div>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2 w-100 w-lg-auto justify-content-lg-end" style="flex: 1 1 280px;">
            <?php if (!empty($recentMatches)): ?>
                <select class="form-select form-select-sm match-select-control" onchange="if(this.value) location.href='match_scoreboard.php?match_id=' + this.value;">
                    <?php foreach ($recentMatches as $rm): ?>
                        <option value="<?= (int)$rm['id'] ?>" <?= ((int)$rm['id'] === $match_id && !$isDemoMode) ? 'selected' : '' ?>>
                            <?= h($rm['match_name']) ?> (<?= h($rm['status'] ?? 'match') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>

            <?php if (!$isDemoMode): ?>
                <div class="btn-group btn-group-sm">
                    <a href="?match_id=<?= $match_id ?>&innings=1" class="btn <?= $innings === 1 ? 'btn-success' : 'btn-outline-secondary text-light' ?>">Inn 1</a>
                    <a href="?match_id=<?= $match_id ?>&innings=2" class="btn <?= $innings === 2 ? 'btn-success' : 'btn-outline-secondary text-light' ?>">Inn 2</a>
                </div>
                <a href="wagon_wheel.php?match_id=<?= $match_id ?>&innings=<?= $innings ?>" class="btn btn-sm btn-outline-warning" title="Wagon Wheel & Pitch Map">
                    <i class="fas fa-crosshairs me-1"></i>Wheel
                </a>
                <a href="obs_overlay.php?match_id=<?= $match_id ?>&innings=<?= $innings ?>" target="_blank" class="btn btn-sm btn-outline-light" title="Transparent OBS/YouTube Stream Overlay">
                    <i class="fas fa-broadcast-tower me-1"></i>OBS
                </a>
                <a href="share_card.php?match_id=<?= $match_id ?>" class="btn btn-sm btn-outline-success" title="Download Shareable Match Card PNG">
                    <i class="fas fa-share-alt me-1"></i>Share
                </a>
                <button type="button" id="sfxToggleBtn" class="btn btn-sm btn-outline-secondary text-light" onclick="toggleStadiumSfx(this)" title="Toggle Stadium Audio FX">
                    <i class="fas fa-volume-mute"></i>
                </button>
                <button type="button" id="voiceToggleBtn" class="btn btn-sm btn-outline-secondary text-light" onclick="window.CPFanBar && CPFanBar.toggleVoice(this)" title="Toggle Live Voice Commentary">
                    <i class="fas fa-microphone-slash"></i>
                </button>
                <button type="button" id="cpAlertsToggleBtn" class="btn btn-sm btn-outline-secondary text-light" onclick="window.cpMatchAlerts && cpMatchAlerts.toggleAlerts(this)" title="Toggle Match Alerts">
                    <i class="fas fa-bell-slash me-1"></i>Alerts
                </button>
                <a href="match_scoreboard.php?demo=1" class="btn btn-sm btn-outline-info">
                    <i class="fas fa-vr-cardboard me-1"></i>3D Demo
                </a>
            <?php else: ?>
                <span class="badge bg-warning text-dark px-2 py-2">Interactive Demo Mode</span>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$isDemoMode && !$isScoreboardReady): ?>
        <div class="cp-card p-4 p-md-5 text-center my-4" style="border: 1px solid rgba(250, 204, 21, 0.35); background: rgba(15, 25, 34, 0.9);">
            <div class="mb-3">
                <span class="badge bg-warning text-dark px-3 py-2">
                    <i class="fas fa-lock me-1"></i> MATCH SCORE NOT LOADED YET
                </span>
            </div>
            <h4 class="fw-bold text-white mb-2">Waiting for Toss, Opening Batsmen &amp; Bowler</h4>
            <p class="cp-muted mx-auto mb-4" style="max-width: 560px;">
                The live scoreboard cannot load until the <strong>Toss</strong> is completed and the
                <strong>Striker</strong>, <strong>Non-Striker</strong>, and <strong>Bowler</strong> are selected for this match.
            </p>
            <div class="d-flex flex-wrap justify-content-center gap-2">
                <?php if (!empty($_SESSION['user']) && in_array($_SESSION['user']['role'] ?? '', ['admin', 'organizer'], true)): ?>
                    <a href="live_score_board.php?match_id=<?= (int)$match_id ?>" class="btn btn-success px-4">
                        <i class="fas fa-coins me-1"></i> Complete Toss &amp; Select Players
                    </a>
                <?php endif; ?>
                <a href="match_scoreboard.php?demo=1" class="btn btn-outline-info px-4">
                    <i class="fas fa-vr-cardboard me-1"></i> View 3D Demo Instead
                </a>
            </div>
        </div>
    <?php else: ?>
    <?php if (!$isDemoMode && !empty($match['result_summary'])): ?>
        <div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2 py-2 px-3 mb-3">
            <span><i class="fas fa-trophy text-warning me-2"></i><strong>Match Result:</strong> <?= h((string)$match['result_summary']) ?></span>
            <?php if (!empty($match['mom_name'])): ?>
                <span class="badge bg-warning text-dark"><i class="fas fa-medal me-1"></i>MoM: <?= h((string)$match['mom_name']) ?></span>
            <?php endif; ?>
        </div>
    <?php elseif (!$isDemoMode && ($match['status'] ?? '') === 'innings_break'): ?>
        <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2 py-2 px-3 mb-3">
            <span><i class="fas fa-flag-checkered me-2"></i><strong>Innings Break:</strong> 1st Innings complete. Ready for 2nd Innings openers!</span>
            <?php if ($canScoreLive): ?>
                <a href="live_score_board.php?match_id=<?= (int)$match_id ?>" class="btn btn-sm btn-warning text-dark fw-bold rounded-pill px-3">Start 2nd Innings</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- HERO 3D STADIUM & IN-GROUND SCORE/PLAYER STAGE -->
    <div class="broadcast-stage mb-3" id="broadcastStage">
        <div class="stage-viewport">
            <div id="fieldContainer3d"></div>

            <!-- Top Floating Broadcast Controls -->
            <div class="hud-top-bar">
                <div class="hud-pill-group hud-cam-group">
                    <span class="small fw-bold text-white px-1 flex-shrink-0"><i class="fas fa-video text-success me-1"></i>CAM</span>
                    <button class="hud-btn active" onclick="switchCamera('broadcast', this)">Broadcast</button>
                    <button class="hud-btn" onclick="switchCamera('bowler', this)">Bowler</button>
                    <button class="hud-btn" onclick="switchCamera('batsman', this)">Striker</button>
                    <button class="hud-btn" onclick="switchCamera('drone', this)">Drone</button>
                    <button class="hud-btn" onclick="switchCamera('follow', this)" title="Ball-Follow Action Cam">Follow</button>
                    <button class="hud-btn" onclick="switchCamera('top', this)">Top Radar</button>
                    <button class="hud-btn" onclick="switchCamera('free', this)">Free Orbit</button>
                </div>

                <div class="hud-pill-group hud-util-group">
                    <button class="hud-btn" id="btnWagon3d" onclick="toggleWagon3D(this)" title="Toggle 3D Wagon Wheel Shot Arcs">
                        <i class="fas fa-bullseye me-1 text-info"></i>Wagon 3D
                    </button>
                    <button class="hud-btn" id="btnPitchMap3d" onclick="togglePitchMap3D(this)" title="Toggle 3D Pitch Bounce Heatmap">
                        <i class="fas fa-crosshairs me-1 text-warning"></i>Pitch Map
                    </button>
                    <button class="hud-btn active" id="btnNightDay" onclick="toggleDayNight(this)" title="Toggle Stadium Night / Day">
                        <i class="fas fa-moon me-1"></i>Night
                    </button>
                    <button class="hud-btn active" id="btnLabels" onclick="toggleGroundLabels(this)" title="Show/Hide In-Ground Player Tags">
                        <i class="fas fa-tags me-1"></i>Players
                    </button>
                    <button class="hud-btn" id="btnCinema" onclick="toggleCinemaHud(this)" title="Hide Score Overlay">
                        <i class="fas fa-eye-slash me-1"></i>Cinema
                    </button>
                    <button class="hud-btn" onclick="toggleFullscreen()" title="Toggle Fullscreen">
                        <i class="fas fa-expand"></i>
                    </button>
                </div>
            </div>

            <!-- Floating Player Inspector (appears when clicking a player in the 3D ground) -->
            <div class="player-inspector-float" id="playerInspector">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div>
                        <span class="badge bg-info text-dark" id="inspectorRole">PLAYER</span>
                        <h6 class="fw-bold text-white mb-0 mt-1" id="inspectorName">-</h6>
                    </div>
                    <button class="btn btn-sm btn-link text-secondary p-0" onclick="closeInspector()"><i class="fas fa-times"></i></button>
                </div>
                <div class="small text-info fw-semibold mb-2" id="inspectorStats">On Ground</div>
                <div class="d-flex gap-2">
                    <button class="hud-btn active flex-fill text-center" id="inspectorFocusBtn">
                        <i class="fas fa-crosshairs me-1"></i>Zoom Player
                    </button>
                    <button class="hud-btn" onclick="switchCamera('broadcast', document.querySelector('.hud-top-bar .hud-btn'))">Reset</button>
                </div>
            </div>
        </div>

        <!-- Bottom Broadcast Scorebug (Overlaid on Desktop, Docked Cleanly on Phone & Tablet) -->
        <div class="hud-bottom-scorebug">
            <!-- Team & Score Block -->
            <div class="scorebug-panel scorebug-main">
                <div class="scorebug-main-top d-flex justify-content-between align-items-center">
                    <span class="custom-stat-label" id="hudBattingTeam"><?= h($match['batting_team_name'] ?? 'BATTING TEAM') ?></span>
                    <span class="badge bg-danger" id="freeHitBadge" style="display:none;">FREE HIT</span>
                </div>
                <div class="scorebug-main-bottom">
                    <div class="d-flex align-items-baseline gap-2 my-1">
                        <div class="scorebug-digits"><span id="hudRuns">0</span>/<span id="hudWickets">0</span></div>
                        <div class="small fw-bold text-light">
                            (<span id="hudOvers">0.0</span> / <?= $oversLimit ?> ov)
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-3 small">
                        <span class="cp-muted">CRR: <strong class="text-white" id="hudCrr">0.00</strong></span>
                        <span class="text-warning fw-semibold" id="hudTargetLine" style="display:none;"></span>
                    </div>
                </div>
            </div>

            <!-- In-Ground Active Players Block (clickable to zoom in 3D ground!) -->
            <div class="scorebug-panel">
                <div class="hud-player-row striker" onclick="focusGroundPlayer('striker')" title="Click to focus Striker in 3D Ground">
                    <div class="text-truncate me-2"><span class="badge bg-warning text-dark me-1">★</span><strong class="text-white" id="hudStrikerName">-</strong></div>
                    <div class="fw-bold text-warning text-nowrap" id="hudStrikerScore">0 (0)</div>
                </div>
                <div class="hud-player-row" onclick="focusGroundPlayer('nonStriker')" title="Click to focus Non-Striker in 3D Ground">
                    <div class="text-truncate me-2"><span class="badge bg-secondary me-1">NS</span><span class="text-light fw-semibold" id="hudNonStrikerName">-</span></div>
                    <div class="text-light fw-semibold text-nowrap" id="hudNonStrikerScore">0 (0)</div>
                </div>
                <div class="hud-player-row bowler" onclick="focusGroundPlayer('bowler')" title="Click to focus Bowler in 3D Ground">
                    <div class="text-truncate me-2"><span class="badge bg-info text-dark me-1">⚡</span><strong class="text-white" id="hudBowlerName">-</strong></div>
                    <div class="fw-bold text-info text-nowrap" id="hudBowlerFigures">0W • 0.0 ov</div>
                </div>
            </div>

            <!-- Last 6 Balls Ticker Block -->
            <div class="scorebug-panel scorebug-balls-panel">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <span class="custom-stat-label"><i class="fas fa-circle-dot text-success me-1"></i>Last 6 Balls</span>
                    <span class="small cp-muted" id="hudPartnership">P'ship: 0(0)</span>
                </div>
                <div id="ballTimeline" class="ball-timeline-container">
                    <span class="ball-dot runs-0">-</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Interactive 3D Action & Field Setup Toolbar -->
    <div class="card glass-card p-3 mb-3">
        <div class="d-flex flex-column flex-xl-row justify-content-between align-items-stretch align-items-xl-center gap-3">
            <div class="toolbar-group-box d-flex flex-sm-row flex-wrap align-items-sm-center gap-2">
                <span class="custom-stat-label me-1">
                    <i class="fas fa-bolt text-warning me-1"></i><?= $isDemoMode ? '3D Replay / Shot Preview:' : '3D Broadcast Replay:' ?>
                </span>
                <div class="toolbar-btn-wrap d-flex flex-wrap align-items-center gap-2">
                    <button class="btn btn-sm btn-outline-light rounded-pill px-3" onclick="replayLastBall()">
                        <i class="fas fa-rotate-right me-1"></i>Replay Ball
                    </button>
                    <button class="btn btn-sm btn-outline-warning rounded-pill px-3" id="btnSlowMo" onclick="toggleSlowMo(this)" title="Replay deliveries in 0.35× broadcast slow motion">
                        <i class="fas fa-gauge-simple-low me-1"></i>Slow-Mo
                    </button>
                    <button class="btn btn-sm btn-outline-info rounded-pill px-3" onclick="replayLastSix()">
                        <i class="fas fa-film me-1"></i>Last 6 Reel
                    </button>
                    <?php if ($isDemoMode): ?>
                        <button class="btn btn-sm btn-outline-secondary rounded-pill" onclick="previewShot(0, false)">Dot</button>
                        <button class="btn btn-sm btn-outline-info rounded-pill" onclick="previewShot(1, false)">1 Run</button>
                        <button class="btn btn-sm btn-outline-info rounded-pill" onclick="previewShot(2, false)">2 Runs</button>
                        <button class="btn btn-sm btn-outline-info rounded-pill" onclick="previewShot(3, false)">3 Runs</button>
                        <button class="btn btn-sm btn-outline-warning rounded-pill fw-bold" onclick="previewShot(4, false)">FOUR</button>
                        <button class="btn btn-sm btn-outline-danger rounded-pill fw-bold" onclick="previewShot(6, false)">SIX!</button>
                        <button class="btn btn-sm btn-outline-warning rounded-pill fw-bold" onclick="previewShot(6, false, 'no_ball')">NB+6 (7)</button>
                        <button class="btn btn-sm btn-outline-secondary rounded-pill" onclick="previewShot(0, false, 'wide')">Wide</button>
                        <button class="btn btn-sm btn-danger rounded-pill fw-bold" onclick="previewShot(0, true)">WICKET</button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="toolbar-group-box d-flex flex-sm-row flex-wrap align-items-sm-center gap-2">
                <?php if ($isDemoMode): ?>
                    <span class="custom-stat-label me-1"><i class="fas fa-chess-board text-info me-1"></i>Field Placement:</span>
                    <div class="btn-group btn-group-sm toolbar-field-group" role="group">
                        <button class="btn btn-outline-success active" onclick="setPreviewField('normal', this)">Normal</button>
                        <button class="btn btn-outline-success" onclick="setPreviewField('powerplay', this)">Powerplay</button>
                        <button class="btn btn-outline-success" onclick="setPreviewField('defensive', this)">Defensive</button>
                        <button class="btn btn-outline-success" onclick="setPreviewField('attacking', this)">Attacking</button>
                    </div>
                <?php else: ?>
                    <?php if ($canScoreLive): ?>
                        <span class="badge rounded-pill px-3 py-2" style="background: rgba(21,209,122,0.16); border: 1px solid rgba(21,209,122,0.45); color: #86efac;">
                            <i class="fas fa-bolt me-1"></i>Scorer Mode Enabled
                        </span>
                        <a href="live_score_board.php?match_id=<?= (int)$match_id ?>" class="btn btn-sm btn-outline-success rounded-pill px-3 fw-semibold">
                            <i class="fas fa-up-right-from-square me-1"></i>Full Scorer
                        </a>
                    <?php else: ?>
                        <span class="badge rounded-pill px-3 py-2" style="background: rgba(15,23,42,0.85); border: 1px solid rgba(56,189,248,0.4); color: #7dd3fc;">
                            <i class="fas fa-lock me-1"></i>Live Read-Only Broadcast
                        </span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (!$isDemoMode && $canScoreLive && $hasGullyReady && !empty($liveGullyInitial)): ?>
    <!-- Admin / Organizer Live Score Add Panel (Saves Directly to DB & Syncs 3D + SSE) -->
    <div class="card glass-card p-3 mb-3" id="cp3dScorerPanel" style="border: 1px solid rgba(21,209,122,0.4);">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-success text-dark fw-bold px-2 py-1"><i class="fas fa-pen-to-square me-1"></i>LIVE SCORER</span>
                <span class="fw-bold text-white small">Add Runs, Extras &amp; Wickets Directly in 3D Live</span>
            </div>
            <div class="small" id="cp3dSaveStatus"><i class="fas fa-cloud-check text-success me-1"></i>Ready &amp; auto-saving</div>
        </div>

        <div class="row g-2 mb-3 align-items-end">
            <div class="col-6 col-md-4 col-xl-3">
                <label class="small cp-muted mb-1 d-block">Striker ★</label>
                <select id="cp3dStriker" class="form-select form-select-sm">
                    <option value="0">-- Select Striker --</option>
                    <?php foreach ($liveBatPlayers as $bp): ?>
                        <option value="<?= (int)$bp['id'] ?>"><?= h($bp['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-xl-3">
                <label class="small cp-muted mb-1 d-block">Non-Striker</label>
                <select id="cp3dNonStriker" class="form-select form-select-sm">
                    <option value="0">-- Select Non-Striker --</option>
                    <?php foreach ($liveBatPlayers as $bp): ?>
                        <option value="<?= (int)$bp['id'] ?>"><?= h($bp['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-8 col-md-4 col-xl-4">
                <label class="small cp-muted mb-1 d-block">Bowler ⚡</label>
                <select id="cp3dBowler" class="form-select form-select-sm">
                    <option value="0">-- Select Bowler --</option>
                    <?php foreach ($liveBowlPlayers as $bw): ?>
                        <option value="<?= (int)$bw['id'] ?>"><?= h($bw['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-4 col-xl-2">
                <button type="button" class="btn btn-sm btn-outline-info w-100" id="cp3dSwapBtn">
                    <i class="fas fa-right-left me-1"></i>Swap
                </button>
            </div>
        </div>

        <div id="cp3dScorerNotice" class="alert alert-warning py-2 px-3 small mb-2 d-none"></div>

        <div class="d-flex flex-wrap gap-2 align-items-center">
            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-bold cp3d-run-btn" data-cp3d-run="0">0 Dot</button>
            <button type="button" class="btn btn-sm btn-outline-info rounded-pill px-3 fw-bold cp3d-run-btn" data-cp3d-run="1">1</button>
            <button type="button" class="btn btn-sm btn-outline-info rounded-pill px-3 fw-bold cp3d-run-btn" data-cp3d-run="2">2</button>
            <button type="button" class="btn btn-sm btn-outline-info rounded-pill px-3 fw-bold cp3d-run-btn" data-cp3d-run="3">3</button>
            <button type="button" class="btn btn-sm btn-warning rounded-pill px-3 fw-bold text-dark cp3d-run-btn" data-cp3d-run="4">4 FOUR</button>
            <button type="button" class="btn btn-sm btn-success rounded-pill px-3 fw-bold text-dark cp3d-run-btn" data-cp3d-run="6">6 SIX</button>
            <button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-3 fw-bold" id="cp3dWideBtn">Wide (+1)</button>
            <button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-3 fw-bold" id="cp3dNbBtn">No Ball</button>
            <button type="button" class="btn btn-sm btn-danger rounded-pill px-3 fw-bold" id="cp3dWicketBtn"><i class="fas fa-burst me-1"></i>WICKET</button>
            <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3 ms-auto" id="cp3dUndoBtn"><i class="fas fa-rotate-left me-1"></i>Undo</button>
            <?php if ((int)($liveGullyInitial['innings'] ?? 1) === 1): ?>
                <button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-3" id="cp3dEndInn1Btn"><i class="fas fa-flag-checkered me-1"></i>End 1st Inn</button>
            <?php endif; ?>
            <a href="ball_editor.php?match_id=<?= (int)$match_id ?>&innings=<?= (int)$innings ?>" class="btn btn-sm btn-outline-info rounded-pill px-3" title="Edit ball, DLS target, or launch Super Over">
                <i class="fas fa-cloud-rain me-1"></i>DLS / Editor
            </a>
        </div>

        <!-- Optional Quick Shot Direction & Pitch Length Pad (populates Wagon 3D & Pitch Map!) -->
        <div class="d-flex flex-wrap align-items-center gap-2 mt-2 pt-2 border-top border-secondary border-opacity-25">
            <span class="small cp-muted">Shot Zone:</span>
            <select id="cp3dShotZone" class="form-select form-select-sm" style="width:auto;min-width:130px;">
                <option value="">Auto</option>
                <option value="0">Straight (0°)</option>
                <option value="45">Extra Cover (45°)</option>
                <option value="90">Point / Off (90°)</option>
                <option value="135">Third Man (135°)</option>
                <option value="180">Fine Leg (180°)</option>
                <option value="225">Square Leg (225°)</option>
                <option value="270">Mid-Wicket (270°)</option>
                <option value="315">Long-On (315°)</option>
            </select>
            <span class="small cp-muted ms-1">Pitch Length:</span>
            <select id="cp3dPitchLen" class="form-select form-select-sm" style="width:auto;min-width:120px;">
                <option value="">Auto</option>
                <option value="86">Yorker</option>
                <option value="70">Full</option>
                <option value="52">Good</option>
                <option value="30">Short</option>
            </select>
        </div>
        <form id="cp3dEndInn1Form" method="post" action="live_score_board.php" class="d-none">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="prepare_second_innings">
            <input type="hidden" name="match_id" value="<?= (int)$match_id ?>">
            <input type="hidden" name="gully_json" id="cp3dEndInn1Json">
        </form>

        <!-- No Ball Drawer -->
        <div id="cp3dNbBox" class="mt-3 p-2 rounded border border-warning border-opacity-50 d-none" style="background: rgba(120,53,15,0.2);">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="small fw-bold text-warning">No Ball — Select runs scored off bat (Free Hit next ball!)</span>
                <button type="button" class="btn btn-sm btn-outline-light py-0 px-2" id="cp3dNbCancel">Cancel</button>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php for ($r = 0; $r <= 6; $r++): ?>
                    <button type="button" class="btn btn-sm btn-warning fw-bold px-3 cp3d-nb-run-btn" data-cp3d-nb="<?= $r ?>">NB+<?= $r ?> (<?= $r + 1 ?>)</button>
                <?php endfor; ?>
            </div>
        </div>

        <!-- Wicket Dismissal Drawer (with Caught/Run Out player picker + Free Hit Not Out rule) -->
        <div id="cp3dWktBox" class="mt-3 p-3 rounded border border-danger border-opacity-50 d-none" style="background: rgba(127,29,29,0.2);">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="small fw-bold text-danger"><i class="fas fa-skull-crossbones me-1"></i>Select Dismissal Type</span>
                <button type="button" class="btn btn-sm btn-outline-light py-0 px-2" id="cp3dWktCancel">Cancel</button>
            </div>
            <div class="d-flex flex-wrap gap-2 mb-3">
                <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 cp3d-wkt-type" data-wt="caught">Caught Out</button>
                <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 cp3d-wkt-type" data-wt="run_out">Run Out</button>
                <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 cp3d-wkt-type" data-wt="stumped">Stumped Out</button>
                <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 cp3d-wkt-type" data-wt="lbw">LBW Out</button>
                <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 cp3d-wkt-type" data-wt="bowled">Bowled</button>
                <button type="button" class="btn btn-sm btn-outline-danger fw-bold px-3 cp3d-wkt-type" data-wt="hit_wicket">Hit Wicket</button>
            </div>
            <div id="cp3dOutPlayerWrap" class="mb-2 d-none">
                <div class="small fw-semibold text-light mb-1">Which batsman got <span id="cp3dOutTypeLbl">OUT</span>?</div>
                <div class="d-flex flex-wrap gap-2" id="cp3dOutPlayerBtns"></div>
            </div>
            <div id="cp3dFielderWrap" class="mb-2 d-none">
                <label class="small fw-semibold text-light mb-1 d-block" id="cp3dFielderLbl">Fielder</label>
                <select id="cp3dFielderSel" class="form-select form-select-sm" style="max-width:300px;">
                    <option value="0">-- Select Player (Optional) --</option>
                    <?php foreach ($liveBowlPlayers as $bw): ?>
                        <option value="<?= (int)$bw['id'] ?>"><?= h($bw['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div id="cp3dRoRunsWrap" class="mb-2 d-none">
                <div class="small fw-semibold text-light mb-1">Runs completed before Run Out</div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-outline-warning cp3d-ro-run active" data-ro="0">0</button>
                    <button type="button" class="btn btn-sm btn-outline-warning cp3d-ro-run" data-ro="1">1</button>
                    <button type="button" class="btn btn-sm btn-outline-warning cp3d-ro-run" data-ro="2">2</button>
                    <button type="button" class="btn btn-sm btn-outline-warning cp3d-ro-run" data-ro="3">3</button>
                </div>
            </div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top border-danger border-opacity-25">
                <span id="cp3dWktSummary" class="small text-warning">Choose a dismissal type above.</span>
                <button type="button" class="btn btn-sm btn-danger fw-bold px-4" id="cp3dWktConfirm" disabled>Confirm Wicket</button>
            </div>
        </div>
    </div>
    <?php elseif (!$isDemoMode && $canScoreLive && !$hasGullyReady): ?>
    <div class="card glass-card p-3 mb-3 d-flex flex-row justify-content-between align-items-center flex-wrap gap-2">
        <span class="small text-light"><i class="fas fa-circle-info text-info me-1"></i>This match is scored via Ball-by-Ball Admin Scorer.</span>
        <a href="admin/scoring/live_scoring.php?match_id=<?= (int)$match_id ?>&innings=<?= (int)$innings ?>" class="btn btn-sm btn-success rounded-pill px-3 fw-bold">
            <i class="fas fa-pen-to-square me-1"></i>Open Live Scorer
        </a>
    </div>
    <?php endif; ?>

    <!-- Detailed Match Analytics & Tactical Radar -->
    <div class="row g-3">
        <!-- Left Column: Detailed Cards + Commentary & Graphs -->
        <div class="col-12 col-xl-8">
            <div class="row g-3">
                <!-- Main Score Summary Card -->
                <div class="col-12">
                    <div class="card glass-card p-3 p-md-4">
                        <div class="row align-items-center g-3">
                            <div class="col-12 col-md-6 score-summary-divider">
                                <span class="custom-stat-label">Batting Team</span>
                                <h3 class="fw-bold text-white mb-2" id="battingTeamName">-</h3>
                                <div class="d-flex align-items-baseline gap-2">
                                    <h1 class="display-4 fw-bold neon-green-text mb-0" id="totalRuns">0</h1>
                                    <h3 class="fw-bold text-white mb-0">/ <span id="wickets">0/10</span></h3>
                                </div>
                                <p class="small cp-muted mt-2 mb-0">Current Run Rate: <span id="runRate" class="fw-bold text-white">0.00</span></p>
                            </div>
                            <div class="col-12 col-md-6 ps-md-4">
                                <div class="row g-3">
                                    <div class="col-6">
                                        <span class="custom-stat-label">Overs Completed</span>
                                        <div class="custom-stat-val text-white" id="overs">0.0 / <?= $oversLimit ?>.0</div>
                                    </div>
                                    <div class="col-6" id="targetContainer" style="display: none;">
                                        <span class="custom-stat-label">Target Score</span>
                                        <div class="custom-stat-val text-warning" id="targetScore">-</div>
                                    </div>
                                    <div class="col-12" id="requiredContainer" style="display: none;">
                                        <div class="p-2 rounded bg-warning bg-opacity-10 border border-warning border-opacity-25">
                                            <span class="small text-warning d-block">Required to Win:</span>
                                            <span class="fw-bold text-white small" id="requiredText">-</span>
                                        </div>
                                    </div>
                                    <div class="col-12" id="partnershipContainer">
                                        <span class="custom-stat-label">Current Partnership</span>
                                        <div class="custom-stat-val text-white small" id="partnershipText">0 runs off 0 balls</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Active Batsmen Card -->
                <div class="col-12 col-md-6">
                    <div class="card glass-card p-3 h-100">
                        <h6 class="fw-bold mb-3 border-bottom border-secondary border-opacity-50 pb-2 text-warning">
                            <i class="fas fa-person-running me-1"></i> Active Batsmen
                        </h6>
                        <div class="d-flex flex-column gap-3">
                            <div class="p-3 rounded player-highlight-card" id="strikerCard">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-bold text-white" id="strikerName">-</span>
                                    <span class="badge bg-warning text-dark">On Strike ★</span>
                                </div>
                                <div class="row g-2 mt-1">
                                    <div class="col-3"><span class="custom-stat-label d-block">Runs</span><strong class="text-white" id="strikerRuns">0</strong></div>
                                    <div class="col-3"><span class="custom-stat-label d-block">Balls</span><span class="cp-muted" id="strikerBalls">0</span></div>
                                    <div class="col-3"><span class="custom-stat-label d-block">4s/6s</span><span class="cp-muted" id="strikerBoundaries">0/0</span></div>
                                    <div class="col-3"><span class="custom-stat-label d-block">S/R</span><span class="neon-green-text fw-bold" id="strikerSR">0.0</span></div>
                                </div>
                            </div>

                            <div class="p-3 rounded" id="nonStrikerCard" style="background: rgba(255,255,255,0.02); border-left: 4px solid rgba(255,255,255,0.2);">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-bold text-white" id="nonStrikerName">-</span>
                                    <span class="cp-muted small">Non-Striker</span>
                                </div>
                                <div class="row g-2 mt-1">
                                    <div class="col-3"><span class="custom-stat-label d-block">Runs</span><strong class="text-white" id="nonStrikerRuns">0</strong></div>
                                    <div class="col-3"><span class="custom-stat-label d-block">Balls</span><span class="cp-muted" id="nonStrikerBalls">0</span></div>
                                    <div class="col-3"><span class="custom-stat-label d-block">4s/6s</span><span class="cp-muted" id="nonStrikerBoundaries">0/0</span></div>
                                    <div class="col-3"><span class="custom-stat-label d-block">S/R</span><span class="cp-muted" id="nonStrikerSR">0.0</span></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Active Bowler Card -->
                <div class="col-12 col-md-6">
                    <div class="card glass-card p-3 h-100">
                        <h6 class="fw-bold mb-3 border-bottom border-secondary border-opacity-50 pb-2 text-info">
                            <i class="fas fa-bowling-ball me-1"></i> Active Bowler
                        </h6>
                        <div class="p-3 rounded bowler-highlight-card" id="bowlerCard">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold text-white" id="bowlerName">-</span>
                                <span class="badge bg-info text-dark">Bowling</span>
                            </div>
                            <div class="row g-2 mt-2">
                                <div class="col-4 mb-2"><span class="custom-stat-label d-block">Overs</span><strong class="text-white" id="bowlerOvers">0.0</strong></div>
                                <div class="col-4 mb-2"><span class="custom-stat-label d-block">Maidens</span><span class="cp-muted" id="bowlerMaidens">0</span></div>
                                <div class="col-4 mb-2"><span class="custom-stat-label d-block">Runs</span><span class="cp-muted" id="bowlerRunsConceded">0</span></div>
                                <div class="col-4"><span class="custom-stat-label d-block">Wickets</span><strong class="neon-cyan-text" id="bowlerWickets">0</strong></div>
                                <div class="col-4"><span class="custom-stat-label d-block">Econ</span><span class="cp-muted" id="bowlerEconomy">0.00</span></div>
                                <div class="col-4"><span class="custom-stat-label d-block">Status</span><span class="badge bg-dark border border-info border-opacity-50 text-info" id="bowlerStatusBadge">Active</span></div>
                            </div>
                        </div>
                        <div class="mt-3 pt-2 border-top border-secondary border-opacity-25 d-flex justify-content-between align-items-center">
                            <span class="small cp-muted">Last Wicket</span>
                            <span class="small text-danger fw-semibold" id="lastWicketText">-</span>
                        </div>
                    </div>
                </div>

                <!-- Win Probability, Fall of Wickets & Phase Breakdown -->
                <div class="col-12">
                    <div class="card glass-card p-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold mb-0 text-white"><i class="fas fa-chart-pie text-success me-1"></i> Win Probability &amp; Match Phases</h6>
                            <span class="small cp-muted" id="winProbLabel">50% / 50%</span>
                        </div>
                        <div class="progress mb-3" style="height: 12px; background: rgba(255,255,255,0.08);">
                            <div id="winProbBatBar" class="progress-bar bg-success" style="width: 50%;">Bat 50%</div>
                            <div id="winProbBowlBar" class="progress-bar bg-danger" style="width: 50%;">Bowl 50%</div>
                        </div>
                        <div class="row g-2 mb-3" id="phaseBreakdownRow">
                            <div class="col-4"><div class="p-2 rounded bg-dark bg-opacity-50 text-center small"><div class="cp-muted">Powerplay</div><strong class="text-white" id="phasePP">0/0 (0.0)</strong></div></div>
                            <div class="col-4"><div class="p-2 rounded bg-dark bg-opacity-50 text-center small"><div class="cp-muted">Middle</div><strong class="text-white" id="phaseMid">0/0 (0.0)</strong></div></div>
                            <div class="col-4"><div class="p-2 rounded bg-dark bg-opacity-50 text-center small"><div class="cp-muted">Death</div><strong class="text-white" id="phaseDeath">0/0 (0.0)</strong></div></div>
                        </div>
                        <div class="small cp-muted mb-1">Fall of Wickets</div>
                        <div id="fowStrip" class="d-flex flex-wrap gap-1 small"><span class="cp-muted">—</span></div>
                    </div>
                </div>

                <!-- Commentary & Analytics Tabs -->
                <div class="col-12">
                    <div class="card glass-card p-3">
                        <nav>
                            <div class="nav nav-tabs stage-nav-tabs border-bottom border-secondary border-opacity-25" id="nav-tab" role="tablist">
                                <button class="nav-link active" id="nav-comm-tab" data-bs-toggle="tab" data-bs-target="#nav-comm" type="button" role="tab">
                                    <i class="fas fa-comment-alt me-1"></i> Live Commentary
                                </button>
                                <button class="nav-link" id="nav-worm-tab" data-bs-toggle="tab" data-bs-target="#nav-worm" type="button" role="tab">
                                    <i class="fas fa-chart-line me-1"></i> Worm Graph
                                </button>
                                <button class="nav-link" id="nav-rate-tab" data-bs-toggle="tab" data-bs-target="#nav-rate" type="button" role="tab">
                                    <i class="fas fa-chart-bar me-1"></i> Manhattan (Runs/Over)
                                </button>
                                <button class="nav-link" id="nav-pship-tab" data-bs-toggle="tab" data-bs-target="#nav-pship" type="button" role="tab">
                                    <i class="fas fa-handshake me-1"></i> Partnerships
                                </button>
                                <button class="nav-link" id="nav-overs-tab" data-bs-toggle="tab" data-bs-target="#nav-overs" type="button" role="tab">
                                    <i class="fas fa-list-ol me-1"></i> Over-by-Over
                                </button>
                            </div>
                        </nav>
                        <div class="tab-content mt-3">
                            <div class="tab-pane fade show active" id="nav-comm" role="tabpanel">
                                <div class="commentary-box pe-2" id="commentaryContainer">
                                    <div class="commentary-item">
                                        <span class="text-success fw-bold">LIVE</span>
                                        <strong>Broadcast Arena:</strong> Stadium cameras & 3D ground tracking online.
                                    </div>
                                </div>
                            </div>
                            <div class="tab-pane fade" id="nav-worm" role="tabpanel">
                                <div style="position: relative; height: 220px; width: 100%;">
                                    <canvas id="wormChart"></canvas>
                                </div>
                            </div>
                            <div class="tab-pane fade" id="nav-rate" role="tabpanel">
                                <div style="position: relative; height: 220px; width: 100%;">
                                    <canvas id="runRateChart"></canvas>
                                </div>
                                <div class="small cp-muted text-center mt-1">
                                    <span class="me-3"><span style="display:inline-block;width:10px;height:10px;background:#15d17a;border-radius:3px;"></span> Big Over (10+)</span>
                                    <span class="me-3"><span style="display:inline-block;width:10px;height:10px;background:#00d4ff;border-radius:3px;"></span> Standard Over</span>
                                    <span><span style="display:inline-block;width:10px;height:10px;border:2px solid #ef4444;border-radius:3px;"></span> Wicket Over</span>
                                </div>
                            </div>
                            <div class="tab-pane fade" id="nav-pship" role="tabpanel">
                                <div id="partnershipsHistory" class="vstack gap-2">
                                    <div class="cp-muted small text-center py-3">Partnerships appear once balls are recorded.</div>
                                </div>
                            </div>
                            <div class="tab-pane fade" id="nav-overs" role="tabpanel">
                                <div id="overByOverStrip" class="vstack gap-2">
                                    <div class="cp-muted small text-center py-3">Over-by-over summary appears once balls are recorded.</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right Column: 2D Ground Tactical Radar & Lineups -->
        <div class="col-12 col-xl-4">
            <div class="row g-3">
                <!-- Live Fan Reactions & Winner Poll -->
                <?php if ($myFantasyScore !== null): ?>
                <div class="col-12 col-md-6 col-xl-12">
                    <div class="card glass-card p-3 border border-warning border-opacity-50">
                        <div class="d-flex justify-content-between align-items-center gap-2">
                            <div>
                                <div class="small text-warning fw-bold text-uppercase"><i class="fas fa-gamepad me-1"></i>My Fantasy XI</div>
                                <div class="fw-bold text-white"><?= h($myFantasyScore['team_name']) ?></div>
                            </div>
                            <div class="text-end">
                                <div class="h4 fw-bold text-warning mb-0"><?= number_format((float)$myFantasyScore['total_points'], 1) ?></div>
                                <a href="fantasy.php?match_id=<?= (int)$match_id ?>" class="small text-info text-decoration-none">View Leaderboard →</a>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!$isDemoMode && $match_id > 0): ?>
                <div class="col-12 col-md-6 col-xl-12">
                    <div class="card glass-card p-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <h6 class="fw-bold mb-0 text-white"><i class="fas fa-fire text-warning me-1"></i> Fan Zone</h6>
                            <div class="d-flex flex-wrap gap-1">
                                <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 fw-semibold" onclick="CPFanBar.react(<?= $match_id ?>, 'four')">FOUR</button>
                                <button type="button" class="btn btn-sm btn-outline-success py-0 px-2 fw-semibold" onclick="CPFanBar.react(<?= $match_id ?>, 'six')">SIX</button>
                                <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 fw-semibold" onclick="CPFanBar.react(<?= $match_id ?>, 'wicket')">WICKET</button>
                                <button type="button" class="btn btn-sm btn-outline-warning py-0 px-2 fw-semibold" onclick="CPFanBar.react(<?= $match_id ?>, 'fire')">FIRE</button>
                                <button type="button" class="btn btn-sm btn-outline-light py-0 px-2 fw-semibold" onclick="CPFanBar.react(<?= $match_id ?>, 'clap')">CLAP</button>
                            </div>
                        </div>
                        <div class="small cp-muted mb-2">Who wins this match?</div>
                        <div class="d-flex gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-success flex-fill text-truncate" id="pollBtnA" onclick="CPFanBar.vote(<?= $match_id ?>, 'team_a')"><?= h((string)($match['batting_team_name'] ?? 'Team A')) ?></button>
                            <button type="button" class="btn btn-sm btn-outline-info flex-fill text-truncate" id="pollBtnB" onclick="CPFanBar.vote(<?= $match_id ?>, 'team_b')"><?= h((string)($match['bowling_team_name'] ?? 'Team B')) ?></button>
                        </div>
                        <div class="progress" style="height: 10px; background: rgba(255,255,255,0.08);">
                            <div id="cpPollBarA" class="progress-bar bg-success" style="width:50%"></div>
                            <div id="cpPollBarB" class="progress-bar bg-info" style="width:50%"></div>
                        </div>
                        <div class="d-flex justify-content-between small mt-1 cp-muted">
                            <span id="cpPollPctA">50%</span>
                            <span id="cpPollPctB">50%</span>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- 2D Tactical Radar -->
                <div class="col-12 col-md-6 col-xl-12">
                    <div class="card glass-card p-3 h-100">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold mb-0 text-white"><i class="fas fa-radar text-success me-1"></i> Ground Field Radar</h6>
                            <span class="small cp-muted">Click dot to zoom in 3D</span>
                        </div>
                        <div class="d-flex justify-content-center align-items-center">
                            <canvas id="groundRadarCanvas" width="280" height="280" style="width: min(280px, 100%); height: auto; aspect-ratio: 1 / 1; border-radius: 50%; cursor: pointer;"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Lineups Accordion -->
                <div class="col-12 col-md-6 col-xl-12">
                    <div class="card glass-card p-3">
                        <div class="accordion" id="lineupAccordion">
                            <div class="accordion-item">
                                <h2 class="accordion-header">
                                    <button class="accordion-button rounded" type="button" data-bs-toggle="collapse" data-bs-target="#collapseBatting">
                                        <i class="fas fa-users me-2 text-warning"></i> Batting Lineup & Stats
                                    </button>
                                </h2>
                                <div id="collapseBatting" class="accordion-collapse collapse show" data-bs-parent="#lineupAccordion">
                                    <div class="accordion-body px-0 py-2">
                                        <div id="battingLineup" style="max-height: 260px; overflow-y: auto;">
                                            <p class="cp-muted small text-center m-0">Waiting for lineup...</p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="accordion-item mt-2">
                                <h2 class="accordion-header">
                                    <button class="accordion-button collapsed rounded" type="button" data-bs-toggle="collapse" data-bs-target="#collapseBowling">
                                        <i class="fas fa-bowling-ball me-2 text-info"></i> Bowling Lineup & Figures
                                    </button>
                                </h2>
                                <div id="collapseBowling" class="accordion-collapse collapse" data-bs-parent="#lineupAccordion">
                                    <div class="accordion-body px-0 py-2">
                                        <div id="bowlingLineup" style="max-height: 260px; overflow-y: auto;">
                                            <p class="cp-muted small text-center m-0">Waiting for bowling figures...</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- 3D Engine & Chart Libraries -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/three@0.128.0/examples/js/controls/OrbitControls.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.2/gsap.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="<?= h(url_for('js/cricket_field.js')) ?>?v=<?= @filemtime(__DIR__ . '/js/cricket_field.js') ?: '2' ?>"></script>

<script>
const matchId = <?= (int)$match_id ?>;
const innings = <?= (int)$innings ?>;
const oversLimit = <?= (int)$oversLimit ?>;
const isDemoMode = <?= $isDemoMode ? 'true' : 'false' ?>;
const isScoreboardReady = <?= ($isDemoMode || $isScoreboardReady) ? 'true' : 'false' ?>;
const apiMatchStateUrl = <?= json_encode(url_for('api/match_state.php')) ?>;
const apiWagonWheelUrl = <?= json_encode(url_for('api/wagon_wheel.php')) ?>;

let field3d = null;
let lastRecordedBallId = null;
let latestData = null;
let wormChart = null;
let runRateChart = null;
let innings1GraphData = null;
let radarHits = [];

// Realistic Demo Match State (used when demo=1 or when no DB match exists yet)
const demoState = {
    match_id: 0,
    match_name: 'Royal Strikers vs Emerald Titans',
    status: 'live',
    innings: 1,
    field_setup: 'normal',
    last_ball_details: {
        id: 1, over: 15, ball: 4, runs: 4, extras: 0, extra_type: 'none', total_runs: 4, is_wicket: false, wicket_type: 'none'
    },
    batting_team: { id: 1, name: 'Royal Strikers' },
    bowling_team: { id: 2, name: 'Emerald Titans' },
    score: { total_runs: 148, wickets: 3, overs: '15.4', run_rate: 9.45, target: null, runs_needed: null, required_run_rate: 0 },
    next_striker: { id: 101, name: 'Aarav Sharma', runs: 64, balls: 36 },
    non_striker: { id: 102, name: 'Rohan Verma', runs: 31, balls: 22 },
    bowler: { id: 201, name: 'Vikram Patel', overs: '3.4', wickets: 2 },
    last_six_balls: [
        { display: '1', runs: 1, is_wicket: false, shot_angle: 118, shot_distance: 32, pitch_x: 46, pitch_y: 62, strike: 'Rohan Verma', bowler: 'Vikram Patel' },
        { display: '6', runs: 6, is_wicket: false, shot_angle: 155, shot_distance: 98, pitch_x: 54, pitch_y: 74, strike: 'Aarav Sharma', bowler: 'Vikram Patel' },
        { display: '0', runs: 0, is_wicket: false, shot_angle: 0, shot_distance: 0, pitch_x: 42, pitch_y: 44, strike: 'Aarav Sharma', bowler: 'Vikram Patel' },
        { display: 'W', runs: 0, is_wicket: true, shot_angle: 0, shot_distance: 0, pitch_x: 50, pitch_y: 82, strike: 'Kabir Mehta', bowler: 'Vikram Patel' },
        { display: '2', runs: 2, is_wicket: false, shot_angle: 265, shot_distance: 54, pitch_x: 62, pitch_y: 52, strike: 'Aarav Sharma', bowler: 'Vikram Patel' },
        { display: '4', runs: 4, is_wicket: false, shot_angle: 52, shot_distance: 92, pitch_x: 38, pitch_y: 68, strike: 'Aarav Sharma', bowler: 'Vikram Patel' }
    ],
    batting_lineup: [
        { id: 101, full_name: 'Aarav Sharma', runs: 64, balls_faced: 36, fours: 7, sixes: 3, is_out: 0 },
        { id: 102, full_name: 'Rohan Verma', runs: 31, balls_faced: 22, fours: 3, sixes: 1, is_out: 0 },
        { id: 103, full_name: 'Kabir Mehta', runs: 28, balls_faced: 19, fours: 4, sixes: 0, is_out: 1 },
        { id: 104, full_name: 'Devansh Joshi', runs: 19, balls_faced: 14, fours: 2, sixes: 0, is_out: 1 }
    ],
    bowling_lineup: [
        { id: 201, full_name: 'Vikram Patel', balls_bowled: 22, runs_conceded: 29, wickets: 2, economy: 7.91, maiden_overs: 0 },
        { id: 202, full_name: 'Siddharth Rao', balls_bowled: 24, runs_conceded: 34, wickets: 1, economy: 8.50, maiden_overs: 0 }
    ],
    graph_worm: [
        { ball_display: '1.0', cumulative_runs: 8, wickets: 0, runs_off_this_ball: 1 },
        { ball_display: '3.0', cumulative_runs: 26, wickets: 1, runs_off_this_ball: 4 },
        { ball_display: '6.0', cumulative_runs: 54, wickets: 1, runs_off_this_ball: 6 },
        { ball_display: '10.0', cumulative_runs: 92, wickets: 2, runs_off_this_ball: 2 },
        { ball_display: '13.0', cumulative_runs: 121, wickets: 2, runs_off_this_ball: 4 },
        { ball_display: '15.4', cumulative_runs: 148, wickets: 3, runs_off_this_ball: 4 }
    ],
    graph_run_rate: {
        labels: ['Ov 1', 'Ov 2', 'Ov 3', 'Ov 4', 'Ov 5', 'Ov 6'],
        runs: [8, 11, 7, 14, 9, 13]
    }
};

const commentaries = {
    wicket: [
        'STUMPS SHATTERED! {striker} is clean bowled by {bowler}!',
        'OUT! Lofted high and CAUGHT in the deep off {bowler}!',
        'TRAPPED IN FRONT! Big appeal and given LBW off {bowler}!'
    ],
    six: [
        'MAMMOTH SIX! {striker} launches {bowler} high into the night sky!',
        'OUT OF THE STADIUM! Towering strike over long-on by {striker}!'
    ],
    four: [
        'CRACKING FOUR! {striker} pierces the cover gap effortlessly!',
        'BULLET BOUNDARY! Races away to the LED boards for FOUR!'
    ],
    three: ['Great running between the wickets! Three runs added.'],
    two: ['Tucked neatly into the gap for a comfortable brace.'],
    one: ['Quick single by {striker} to rotate the strike.'],
    zero: ['Solid defense by {striker}, dot ball from {bowler}.'],
    wide: ['Wide ball! {bowler} strays outside the tramline.'],
    no_ball: ['No Ball! Overstepped by {bowler} — FREE HIT coming up!']
};

document.addEventListener('DOMContentLoaded', function() {
    if (!isScoreboardReady) {
        return;
    }

    try {
        field3d = new CricketField3D('fieldContainer3d', {
            isInteractive: true,
            lighting: 'night',
            onPlayerSelect: handlePlayerSelect
        });
    } catch (e) {
        console.error('Three.js initialization failed:', e);
        const fc = document.getElementById('fieldContainer3d');
        if (fc) {
            fc.innerHTML = '<div style="display:flex;align-items:center;justify-content:center;height:100%;padding:24px;text-align:center;color:#98b6a7;background:#070d11;"><div><i class="fas fa-satellite-dish fa-2x text-success mb-2"></i><div class="fw-bold text-white">Live Scoreboard Active (2D Mode)</div><div class="small mt-1">3D WebGL is unavailable on this browser/device — live scores &amp; charts continue updating normally.</div></div></div>';
        }
    }

    setupRadarClick();

    if (isDemoMode) {
        applyMatchData(demoState);
        if (field3d) {
            field3d.setAnalyticsOverlays(demoState.last_six_balls);
        }
        // Play an opening showcase shot shortly after load
        setTimeout(() => {
            if (field3d) previewShot(6, false);
        }, 1200);
        return;
    }

    load3DAnalyticsOverlays();

    if (innings === 2) {
        fetch(`${apiMatchStateUrl}?match_id=${matchId}&innings=1`)
            .then(r => r.json())
            .then(data => {
                if (data && data.graph_worm) {
                    innings1GraphData = data.graph_worm;
                }
                initScoreboardRefresh();
            })
            .catch(() => initScoreboardRefresh());
    } else {
        initScoreboardRefresh();
    }
});

let cpSfxEnabled = false;
let cpAudioCtx = null;
function toggleStadiumSfx(btn) {
    cpSfxEnabled = !cpSfxEnabled;
    if (btn) {
        btn.innerHTML = cpSfxEnabled ? '<i class="fas fa-volume-up text-success"></i>' : '<i class="fas fa-volume-mute"></i>';
    }
    if (cpSfxEnabled && !cpAudioCtx && (window.AudioContext || window.webkitAudioContext)) {
        cpAudioCtx = new (window.AudioContext || window.webkitAudioContext)();
        playStadiumTone('tick');
    }
}

function playStadiumTone(kind) {
    if (!cpSfxEnabled || !cpAudioCtx) return;
    try {
        if (cpAudioCtx.state === 'suspended') cpAudioCtx.resume();
        const now = cpAudioCtx.currentTime;
        // Synthesized white-noise burst for bat crack / crowd roar / stump clatter
        const noiseBurst = (dur, filterFreq, q, vol, attack = 0.005) => {
            const bufSize = Math.floor(cpAudioCtx.sampleRate * dur);
            const buf = cpAudioCtx.createBuffer(1, bufSize, cpAudioCtx.sampleRate);
            const data = buf.getChannelData(0);
            for (let i = 0; i < bufSize; i++) data[i] = Math.random() * 2 - 1;
            const src = cpAudioCtx.createBufferSource();
            src.buffer = buf;
            const flt = cpAudioCtx.createBiquadFilter();
            flt.type = 'bandpass'; flt.frequency.value = filterFreq; flt.Q.value = q;
            const g = cpAudioCtx.createGain();
            g.gain.setValueAtTime(0.001, now);
            g.gain.linearRampToValueAtTime(vol, now + attack);
            g.gain.exponentialRampToValueAtTime(0.001, now + dur);
            src.connect(flt); flt.connect(g); g.connect(cpAudioCtx.destination);
            src.start(now); src.stop(now + dur);
        };
        if (kind === 'wicket') {
            // Wooden stump clatter + dramatic drop tone
            noiseBurst(0.18, 1450, 2.2, 0.24, 0.002);
            const osc = cpAudioCtx.createOscillator();
            const g = cpAudioCtx.createGain();
            osc.type = 'sawtooth';
            osc.frequency.setValueAtTime(240, now);
            osc.frequency.exponentialRampToValueAtTime(75, now + 0.48);
            g.gain.setValueAtTime(0.16, now);
            g.gain.exponentialRampToValueAtTime(0.001, now + 0.52);
            osc.connect(g); g.connect(cpAudioCtx.destination);
            osc.start(now); osc.stop(now + 0.52);
        } else if (kind === 'six') {
            // Bat crack + stadium crowd roar + celebration chime
            noiseBurst(0.09, 1800, 1.8, 0.22, 0.001);
            noiseBurst(1.15, 780, 0.65, 0.16, 0.18);
            [523.25, 659.25, 783.99, 1046.5].forEach((freq, i) => {
                const osc = cpAudioCtx.createOscillator();
                const g = cpAudioCtx.createGain();
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(freq, now + i * 0.06);
                g.gain.setValueAtTime(0.09, now + i * 0.06);
                g.gain.exponentialRampToValueAtTime(0.001, now + i * 0.06 + 0.35);
                osc.connect(g); g.connect(cpAudioCtx.destination);
                osc.start(now + i * 0.06); osc.stop(now + i * 0.06 + 0.36);
            });
        } else if (kind === 'four') {
            // Crisp bat crack + applause swell
            noiseBurst(0.08, 1750, 2.0, 0.18, 0.001);
            noiseBurst(0.75, 920, 0.8, 0.11, 0.1);
            const osc = cpAudioCtx.createOscillator();
            const g = cpAudioCtx.createGain();
            osc.type = 'triangle';
            osc.frequency.setValueAtTime(440, now);
            osc.frequency.exponentialRampToValueAtTime(660, now + 0.22);
            g.gain.setValueAtTime(0.11, now);
            g.gain.exponentialRampToValueAtTime(0.001, now + 0.3);
            osc.connect(g); g.connect(cpAudioCtx.destination);
            osc.start(now); osc.stop(now + 0.32);
        } else {
            noiseBurst(0.04, 1500, 2.5, 0.08, 0.001);
        }
    } catch (e) {}
}

let sseHealthy = false;
let fallbackPollTimer = null;
function initScoreboardRefresh() {
    refreshScoreboard();
    // Use SSE live stream exclusively when healthy; fall back to 10s polling only if SSE fails
    if (window.EventSource && !isDemoMode && matchId > 0) {
        try {
            const es = new EventSource(`api/match_stream.php?match_id=${matchId}&innings=${innings}`);
            es.addEventListener('open', () => {
                sseHealthy = true;
                if (fallbackPollTimer) { clearInterval(fallbackPollTimer); fallbackPollTimer = null; }
            });
            es.addEventListener('update', () => refreshScoreboard());
            es.addEventListener('error', () => {
                sseHealthy = false;
                if (!fallbackPollTimer) {
                    fallbackPollTimer = setInterval(() => { if (!document.hidden) refreshScoreboard(); }, 10000);
                }
            });
        } catch (e) {
            fallbackPollTimer = setInterval(() => { if (!document.hidden) refreshScoreboard(); }, 10000);
        }
    } else if (!isDemoMode && matchId > 0) {
        fallbackPollTimer = setInterval(() => { if (!document.hidden) refreshScoreboard(); }, 10000);
    }
    if (window.CPFanBar && !isDemoMode && matchId > 0) {
        CPFanBar.startPolling(matchId);
    }
}

function refreshScoreboard() {
    fetch(`${apiMatchStateUrl}?match_id=${matchId}&innings=${innings}`)
        .then(r => r.json())
        .then(data => {
            if (!data || data.error) {
                console.error(data ? data.error : 'Empty response');
                return;
            }
            if (data.setup_complete === false) {
                return;
            }
            applyMatchData(data);
        })
        .catch(e => console.error('Scoreboard Refresh error:', e));
}

function applyMatchData(data) {
    latestData = data;

    // Main Card & HUD Sync
    const teamName = data.batting_team?.name || 'Batting Team';
    const totalRuns = data.score?.total_runs ?? 0;
    const wickets = data.score?.wickets ?? 0;
    const overs = data.score?.overs || '0.0';
    const runRate = Number(data.score?.run_rate ?? 0).toFixed(2);

    document.getElementById('battingTeamName').textContent = teamName;
    document.getElementById('hudBattingTeam').textContent = teamName.toUpperCase();
    document.getElementById('totalRuns').textContent = totalRuns;
    document.getElementById('hudRuns').textContent = totalRuns;
    document.getElementById('wickets').textContent = `${wickets}/10`;
    document.getElementById('hudWickets').textContent = wickets;
    document.getElementById('overs').textContent = `${overs} / ${oversLimit}.0`;
    document.getElementById('hudOvers').textContent = overs;
    document.getElementById('runRate').textContent = runRate;
    document.getElementById('hudCrr').textContent = runRate;

    updatePartnership(data);

    // Target & RRR (Innings 2)
    const hudTargetLine = document.getElementById('hudTargetLine');
    if (data.score && data.score.target !== null && data.score.target !== undefined) {
        document.getElementById('targetContainer').style.display = 'block';
        document.getElementById('requiredContainer').style.display = 'block';
        document.getElementById('targetScore').textContent = data.score.target;

        const needed = data.score.runs_needed;
        const parts = String(overs).split('.');
        const totalBalls = ((parseInt(parts[0], 10) || 0) * 6) + (parseInt(parts[1], 10) || 0);
        const ballsRemaining = Math.max(0, (oversLimit * 6) - totalBalls);

        hudTargetLine.style.display = 'inline';
        if (needed > 0 && ballsRemaining >= 0) {
            const msg = `Need ${needed} off ${ballsRemaining}b (RRR: ${data.score.required_run_rate})`;
            document.getElementById('requiredText').textContent = msg;
            hudTargetLine.textContent = `Target ${data.score.target} • ${msg}`;
        } else if (needed <= 0) {
            document.getElementById('requiredText').textContent = 'Match Won by Batting Team!';
            hudTargetLine.textContent = 'Match Won!';
        } else {
            document.getElementById('requiredText').textContent = 'Innings completed!';
            hudTargetLine.textContent = 'Innings Completed';
        }
    } else {
        hudTargetLine.style.display = 'none';
    }

    // Striker
    if (data.next_striker && data.next_striker.name) {
        const s = data.next_striker;
        document.getElementById('strikerName').textContent = s.name;
        document.getElementById('strikerRuns').textContent = s.runs;
        document.getElementById('strikerBalls').textContent = s.balls;
        document.getElementById('hudStrikerName').textContent = s.name;
        document.getElementById('hudStrikerScore').textContent = `${s.runs}* (${s.balls})`;

        const strikerStats = (data.batting_lineup || []).find(p => p.id === s.id);
        document.getElementById('strikerBoundaries').textContent = strikerStats
            ? `${strikerStats.fours || 0}/${strikerStats.sixes || 0}`
            : '0/0';
        document.getElementById('strikerSR').textContent = s.balls > 0 ? ((s.runs / s.balls) * 100).toFixed(1) : '0.0';
    }

    // Non-Striker
    if (data.non_striker && data.non_striker.name) {
        const ns = data.non_striker;
        document.getElementById('nonStrikerName').textContent = ns.name;
        document.getElementById('nonStrikerRuns').textContent = ns.runs;
        document.getElementById('nonStrikerBalls').textContent = ns.balls;
        document.getElementById('hudNonStrikerName').textContent = ns.name;
        document.getElementById('hudNonStrikerScore').textContent = `${ns.runs} (${ns.balls})`;

        const nsStats = (data.batting_lineup || []).find(p => p.id === ns.id);
        document.getElementById('nonStrikerBoundaries').textContent = nsStats
            ? `${nsStats.fours || 0}/${nsStats.sixes || 0}`
            : '0/0';
        document.getElementById('nonStrikerSR').textContent = ns.balls > 0 ? ((ns.runs / ns.balls) * 100).toFixed(1) : '0.0';
    }

    // Bowler
    if (data.bowler && data.bowler.name) {
        const bw = data.bowler;
        document.getElementById('bowlerName').textContent = bw.name;
        document.getElementById('bowlerOvers').textContent = bw.overs || '0.0';
        document.getElementById('hudBowlerName').textContent = bw.name;

        const bowlerStats = (data.bowling_lineup || []).find(p => p.id === bw.id);
        const wk = bowlerStats ? (bowlerStats.wickets || 0) : (bw.wickets || 0);
        const rc = bowlerStats ? (bowlerStats.runs_conceded || 0) : 0;
        const ec = bowlerStats ? Number(bowlerStats.economy || 0).toFixed(2) : '0.00';

        if (bowlerStats) {
            document.getElementById('bowlerMaidens').textContent = bowlerStats.maiden_overs || 0;
            document.getElementById('bowlerRunsConceded').textContent = rc;
            document.getElementById('bowlerWickets').textContent = wk;
            document.getElementById('bowlerEconomy').textContent = ec;
        }
        document.getElementById('hudBowlerFigures').textContent = `${wk}-${rc} (${bw.overs || '0.0'})`;
    }

    // Last 6 Balls
    const timeline = document.getElementById('ballTimeline');
    timeline.innerHTML = '';
    const lastSix = data.last_six_balls || [];
    if (lastSix.length === 0) {
        timeline.innerHTML = '<span class="ball-dot runs-0">-</span>';
    } else {
        lastSix.forEach(ball => {
            const dot = document.createElement('span');
            dot.className = 'ball-dot';
            if (ball.is_wicket) {
                dot.className += ' wicket';
                dot.textContent = 'W';
            } else {
                dot.className += ` runs-${ball.runs}`;
                dot.textContent = ball.display;
            }
            dot.title = `${ball.strike || ''} vs ${ball.bowler || ''}: ${ball.display}`;
            timeline.appendChild(dot);
        });
    }

    updateBattingLineupList(data.batting_lineup || []);
    updateBowlingLineupList(data.bowling_lineup || []);
    updateGraphs(data);

    // Fire optional browser match alerts on wickets/boundaries
    if (window.cpMatchAlerts && lastSix.length > 0) {
        const newest = lastSix[lastSix.length - 1];
        const matchLbl = data.match?.name || teamName;
        window.cpMatchAlerts.checkBallEvent(newest, `${totalRuns}/${wickets} (${overs})`, matchLbl);
    }

    // Win Probability, Phase Breakdown, & Fall of Wickets
    if (data.win_probability) {
        const bp = Number(data.win_probability.batting_pct ?? 50);
        const bw = Number(data.win_probability.bowling_pct ?? (100 - bp));
        const batBar = document.getElementById('winProbBatBar');
        const bowlBar = document.getElementById('winProbBowlBar');
        const lbl = document.getElementById('winProbLabel');
        if (batBar) { batBar.style.width = `${bp}%`; batBar.textContent = `${teamName} ${bp}%`; }
        if (bowlBar) { bowlBar.style.width = `${bw}%`; bowlBar.textContent = `${bw}%`; }
        if (lbl) lbl.textContent = `${bp}% / ${bw}%`;
    }
    if (Array.isArray(data.phases) && data.phases.length === 3) {
        const [pp, mid, dth] = data.phases;
        const pEl = document.getElementById('phasePP');
        const mEl = document.getElementById('phaseMid');
        const dEl = document.getElementById('phaseDeath');
        if (pEl) pEl.textContent = `${pp.runs}/${pp.wickets} (${pp.overs})`;
        if (mEl) mEl.textContent = `${mid.runs}/${mid.wickets} (${mid.overs})`;
        if (dEl) dEl.textContent = `${dth.runs}/${dth.wickets} (${dth.overs})`;
    }
    const fowStrip = document.getElementById('fowStrip');
    if (fowStrip) {
        const fow = Array.isArray(data.fall_of_wickets) ? data.fall_of_wickets : [];
        if (!fow.length) {
            fowStrip.innerHTML = '<span class="cp-muted">No wickets fallen</span>';
        } else {
            fowStrip.innerHTML = fow.map(w =>
                `<span class="badge bg-danger bg-opacity-25 text-danger border border-danger border-opacity-50">${w.score}/${w.wicket_no} (${w.over})</span>`
            ).join('');
        }
    }

    const presetVal = data.field_setup || 'normal';
    document.getElementById('stadiumPresetBadge').textContent = `SETUP: ${presetVal.toUpperCase()}`;

    const isFreeHit = Boolean(data.is_free_hit) || (data.last_ball_details && data.last_ball_details.extra_type === 'no_ball');
    document.getElementById('freeHitBadge').style.display = isFreeHit ? 'inline-block' : 'none';

    if (field3d) {
        field3d.updateState(data);
        drawGroundRadar(presetVal);
    }

    if (data.last_ball_details && data.last_ball_details.id !== lastRecordedBallId) {
        const isNewBall = (lastRecordedBallId !== null);
        lastRecordedBallId = data.last_ball_details.id;
        if (isNewBall) {
            if (cpWagon3dActive || cpPitchMap3dActive) {
                load3DAnalyticsOverlays();
            }
            triggerCommentaryLog(data.last_ball_details, data.next_striker, data.bowler);
            const _runsOff = Number(data.last_ball_details.runs_off_bat || data.last_ball_details.runs || 0);
            if (data.last_ball_details.is_wicket) {
                playStadiumTone('wicket');
                if (window.CPFanBar) CPFanBar.speak('Wicket! What a delivery!');
            } else if (_runsOff === 6) {
                playStadiumTone('six');
                if (window.CPFanBar) CPFanBar.speak('Massive six!');
            } else if (_runsOff === 4) {
                playStadiumTone('four');
                if (window.CPFanBar) CPFanBar.speak('Four runs! Glorious boundary.');
            } else {
                playStadiumTone('tick');
                if (window.CPFanBar) CPFanBar.speak(_runsOff === 0 ? 'Dot ball.' : `${_runsOff} run${_runsOff > 1 ? 's' : ''}.`);
            }
        }
    }
}

function updatePartnership(data) {
    if (!data.graph_worm || data.graph_worm.length === 0) {
        document.getElementById('partnershipText').textContent = '0 runs off 0 balls';
        document.getElementById('hudPartnership').textContent = "P'ship: 0(0)";
        document.getElementById('lastWicketText').textContent = '-';
        return;
    }

    const worm = data.graph_worm;
    let lastWicketScore = 0;
    let lastWicketBallCount = 0;
    let lastWicketDesc = '-';

    for (let i = 0; i < worm.length; i++) {
        const ball = worm[i];
        const prevWickets = i > 0 ? worm[i - 1].wickets : 0;
        if (ball.wickets > prevWickets) {
            lastWicketScore = ball.cumulative_runs;
            lastWicketBallCount = i + 1;
            lastWicketDesc = `${lastWicketScore}/${ball.wickets} (Over ${Math.floor(i / 6)}.${(i % 6) + 1})`;
        }
    }

    document.getElementById('lastWicketText').textContent = lastWicketDesc;
    const partnershipRuns = Math.max(0, (data.score?.total_runs || 0) - lastWicketScore);
    const partnershipBalls = Math.max(0, worm.length - lastWicketBallCount);
    document.getElementById('partnershipText').textContent = `${partnershipRuns} runs off ${partnershipBalls} balls`;
    document.getElementById('hudPartnership').textContent = `P'ship: ${partnershipRuns}(${partnershipBalls})`;
}

function triggerCommentaryLog(ball, striker, bowler) {
    const container = document.getElementById('commentaryContainer');
    let text = '';
    let category = 'runs';
    const sName = (striker && striker.name) ? striker.name : 'Batsman';
    const bName = (bowler && bowler.name) ? bowler.name : 'Bowler';

    if (ball.is_wicket) {
        category = 'wicket';
        const wPretty = { caught: 'CAUGHT OUT', run_out: 'RUN OUT', stumped: 'STUMPED', lbw: 'LBW', bowled: 'BOWLED', hit_wicket: 'HIT WICKET' }[ball.wicket_type] || 'OUT';
        text = `${wPretty}! ` + commentaries.wicket[Math.floor(Math.random() * commentaries.wicket.length)];
        if (window.CPFanBar) CPFanBar.speak(`${sName} is ${wPretty.toLowerCase()} off ${bName}!`);
    } else if (ball.extra_type === 'wide') {
        text = commentaries.wide[Math.floor(Math.random() * commentaries.wide.length)];
    } else if (ball.extra_type === 'no_ball') {
        text = commentaries.no_ball[0];
    } else if (ball.runs === 6) {
        category = 'boundary';
        text = commentaries.six[Math.floor(Math.random() * commentaries.six.length)];
    } else if (ball.runs === 4) {
        category = 'boundary';
        text = commentaries.four[Math.floor(Math.random() * commentaries.four.length)];
    } else if (ball.runs === 3) {
        text = commentaries.three[0];
    } else if (ball.runs === 2) {
        text = commentaries.two[0];
    } else if (ball.runs === 1) {
        text = commentaries.one[Math.floor(Math.random() * commentaries.one.length)];
    } else {
        text = commentaries.zero[Math.floor(Math.random() * commentaries.zero.length)];
    }

    text = text.replace('{striker}', sName).replace('{bowler}', bName);

    const item = document.createElement('div');
    item.className = `commentary-item ${category}`;
    item.innerHTML = `<span class="text-success fw-bold">${ball.over}.${ball.ball}</span> <strong>${bName} to ${sName}:</strong> ${text}`;
    container.insertBefore(item, container.firstChild);
}

function updateBattingLineupList(lineup) {
    const el = document.getElementById('battingLineup');
    let html = '';
    lineup.forEach(p => {
        const runs = p.runs || 0;
        const balls = p.balls_faced || 0;
        const fours = p.fours || 0;
        const sixes = p.sixes || 0;
        const sr = balls > 0 ? ((runs / balls) * 100).toFixed(1) : '0.0';
        const outStatus = p.is_out
            ? '<span class="badge bg-danger ms-1">Out</span>'
            : '<span class="badge bg-success ms-1">Not Out</span>';

        html += `
            <div class="p-2 border-bottom border-secondary border-opacity-25 d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-white fw-bold small">${p.full_name} ${outStatus}</div>
                    <span class="small cp-muted">${runs} (${balls}b) • 4s: ${fours} • 6s: ${sixes}</span>
                </div>
                <div class="text-end">
                    <span class="small custom-stat-label d-block">SR</span>
                    <strong class="neon-green-text small">${sr}</strong>
                </div>
            </div>
        `;
    });
    el.innerHTML = html || '<p class="cp-muted small text-center m-0">No stats available</p>';
}

function updateBowlingLineupList(lineup) {
    const el = document.getElementById('bowlingLineup');
    let html = '';
    lineup.forEach(p => {
        const balls = p.balls_bowled || 0;
        const overs = Math.floor(balls / 6) + '.' + (balls % 6);
        const maidens = p.maiden_overs || 0;
        const runs = p.runs_conceded || 0;
        const wickets = p.wickets || 0;
        const econ = Number(p.economy || 0).toFixed(2);

        html += `
            <div class="p-2 border-bottom border-secondary border-opacity-25 d-flex justify-content-between align-items-center">
                <div>
                    <div class="text-white fw-bold small">${p.full_name}</div>
                    <span class="small cp-muted">${overs} ov • ${maidens}M • ${runs}R</span>
                </div>
                <div class="text-end">
                    <strong class="neon-cyan-text small">${wickets}W</strong>
                    <div class="small cp-muted">Econ ${econ}</div>
                </div>
            </div>
        `;
    });
    el.innerHTML = html || '<p class="cp-muted small text-center m-0">No figures available</p>';
}

function updateGraphs(data) {
    const wormCtx = document.getElementById('wormChart').getContext('2d');
    const wormLabels = (data.graph_worm || []).map(b => b.ball_display);
    const wormData = (data.graph_worm || []).map(b => b.cumulative_runs);

    if (!wormChart) {
        const datasets = [{
            label: 'Innings ' + innings,
            data: wormData,
            borderColor: '#15d17a',
            backgroundColor: 'rgba(21, 209, 122, 0.08)',
            borderWidth: 3,
            fill: true,
            tension: 0.2
        }];
        if (innings === 2 && innings1GraphData) {
            datasets.unshift({
                label: 'Innings 1',
                data: innings1GraphData.map(b => b.cumulative_runs),
                borderColor: '#64748b',
                borderDash: [5, 5],
                borderWidth: 2,
                fill: false,
                tension: 0.2
            });
        }
        wormChart = new Chart(wormCtx, {
            type: 'line',
            data: { labels: wormLabels, datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: '#94b4a5' } } },
                scales: {
                    x: { grid: { color: 'rgba(255,255,255,0.05)' }, ticks: { color: '#94b4a5', maxTicksLimit: 10 } },
                    y: { grid: { color: 'rgba(255,255,255,0.05)' }, ticks: { color: '#94b4a5' } }
                }
            }
        });
    } else {
        const idx = innings === 2 && wormChart.data.datasets.length > 1 ? 1 : 0;
        wormChart.data.labels = wormLabels;
        wormChart.data.datasets[idx].data = wormData;
        wormChart.update('none');
    }

    const rrCtx = document.getElementById('runRateChart').getContext('2d');
    const rrLabels = data.graph_run_rate?.labels || [];
    const rrData = data.graph_run_rate?.runs || [];
    const wicketOvers = new Set(
        (data.fall_of_wickets || []).map(w => {
            const ov = String(w.over || '0.0').split('.')[0];
            return parseInt(ov, 10) + 1;
        })
    );
    const rrColors = rrData.map(v => Number(v) >= 10 ? 'rgba(21, 209, 122, 0.72)' : 'rgba(0, 212, 255, 0.48)');
    const rrBorders = rrData.map((v, i) => wicketOvers.has(i + 1) ? '#ef4444' : (Number(v) >= 10 ? '#15d17a' : '#00d4ff'));
    const rrBorderWidths = rrData.map((_, i) => wicketOvers.has(i + 1) ? 2.5 : 1);

    if (!runRateChart) {
        runRateChart = new Chart(rrCtx, {
            type: 'bar',
            data: {
                labels: rrLabels,
                datasets: [{
                    label: 'Runs in Over',
                    data: rrData,
                    backgroundColor: rrColors,
                    borderColor: rrBorders,
                    borderWidth: rrBorderWidths,
                    borderRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: { grid: { color: 'rgba(255,255,255,0.05)' }, ticks: { color: '#94b4a5' } },
                    y: { grid: { color: 'rgba(255,255,255,0.05)' }, ticks: { color: '#94b4a5', stepSize: 2 } }
                }
            }
        });
    } else {
        runRateChart.data.labels = rrLabels;
        runRateChart.data.datasets[0].data = rrData;
        runRateChart.data.datasets[0].backgroundColor = rrColors;
        runRateChart.data.datasets[0].borderColor = rrBorders;
        runRateChart.data.datasets[0].borderWidth = rrBorderWidths;
        runRateChart.update('none');
    }

    // Update Over-by-Over summary strip
    const ovoEl = document.getElementById('overByOverStrip');
    if (ovoEl && Array.isArray(data.graph_run_rate?.runs) && data.graph_run_rate.runs.length > 0) {
        const labels = data.graph_run_rate.labels || [];
        ovoEl.innerHTML = data.graph_run_rate.runs.map((r, i) => {
            const ovLbl = labels[i] || `Ov ${i + 1}`;
            const num = Number(r || 0);
            const badgeCls = num >= 12 ? 'bg-success text-dark' : (num <= 3 ? 'bg-secondary' : 'bg-info text-dark');
            return `<div class="d-flex justify-content-between align-items-center px-3 py-2 rounded" style="background:rgba(255,255,255,0.04);border:1px solid rgba(255,255,255,0.07);">
                <span class="fw-semibold text-white">${ovLbl}</span>
                <span class="badge ${badgeCls} px-3">${num} run${num === 1 ? '' : 's'}</span>
            </div>`;
        }).reverse().join('');
    }
    // Check live milestones (50 / 100 / 3W / 5W)
    if (field3d && typeof window._lastMilestoneKey === 'undefined') window._lastMilestoneKey = '';
    const stRunsNow = Number(data.next_striker?.runs ?? 0);
    const stNameNow = data.next_striker?.name || 'Batter';
    const bwWktsNow = Number(data.bowler?.wickets ?? 0);
    const bwNameNow = data.bowler?.name || 'Bowler';
    let msKey = '', msTitle = '', msSub = '';
    if (stRunsNow >= 100 && stRunsNow < 107) { msKey = `100-${stNameNow}`; msTitle = 'CENTURY!'; msSub = `${stNameNow} reaches 100!`; }
    else if (stRunsNow >= 50 && stRunsNow < 57) { msKey = `50-${stNameNow}`; msTitle = 'FIFTY!'; msSub = `${stNameNow} raises the bat!`; }
    else if (bwWktsNow === 5) { msKey = `5w-${bwNameNow}`; msTitle = '5-WICKET HAUL!'; msSub = `${bwNameNow} takes 5 wickets!`; }
    else if (bwWktsNow === 3) { msKey = `3w-${bwNameNow}`; msTitle = '3-WICKET HAUL!'; msSub = `${bwNameNow} strikes thrice!`; }
    if (msKey && window._lastMilestoneKey !== msKey && field3d && typeof field3d.triggerBanner === 'function') {
        window._lastMilestoneKey = msKey;
        field3d.triggerBanner(msTitle, '#facc15', msSub);
        if (window.CPFanBar) CPFanBar.speak(`${msTitle} ${msSub}`);
    }

    // Update Partnership History strip
    const pHistEl = document.getElementById('partnershipsHistory');
    if (pHistEl && Array.isArray(data.graph_worm) && data.graph_worm.length > 0) {
        const stands = [];
        let prevRuns = 0, prevBalls = 0, wktNum = 1;
        data.graph_worm.forEach((b, idx) => {
            const prevW = idx > 0 ? Number(data.graph_worm[idx - 1].wickets || 0) : 0;
            const curW = Number(b.wickets || 0);
            if (curW > prevW) {
                stands.push({
                    label: wktNum + (wktNum === 1 ? 'st' : (wktNum === 2 ? 'nd' : (wktNum === 3 ? 'rd' : 'th'))) + ' Wkt',
                    runs: Math.max(0, Number(b.cumulative_runs || 0) - prevRuns),
                    balls: Math.max(1, (idx + 1) - prevBalls),
                    notOut: false
                });
                prevRuns = Number(b.cumulative_runs || 0);
                prevBalls = idx + 1;
                wktNum++;
            }
        });
        const totalNow = Number(data.score?.total_runs ?? data.graph_worm[data.graph_worm.length - 1]?.cumulative_runs ?? 0);
        if (data.graph_worm.length > prevBalls) {
            stands.push({
                label: wktNum + (wktNum === 1 ? 'st' : (wktNum === 2 ? 'nd' : (wktNum === 3 ? 'rd' : 'th'))) + ' Wkt*',
                runs: Math.max(0, totalNow - prevRuns),
                balls: data.graph_worm.length - prevBalls,
                notOut: true
            });
        }
        const maxR = Math.max(1, ...stands.map(s => s.runs));
        pHistEl.innerHTML = stands.map(s => {
            const pct = Math.max(4, Math.round((s.runs / maxR) * 100));
            return `<div>
                <div class="d-flex justify-content-between small mb-1">
                    <span class="fw-semibold text-white">${s.label}</span>
                    <span class="${s.notOut ? 'text-success fw-bold' : 'cp-muted'}">${s.runs} runs (${s.balls}b)</span>
                </div>
                <div class="progress" style="height:8px;background:rgba(255,255,255,0.07);">
                    <div class="progress-bar ${s.notOut ? 'bg-success' : 'bg-info'}" style="width:${pct}%"></div>
                </div>
            </div>`;
        }).join('');
    }
}

/* Interactive 3D & HUD Controls */
function switchCamera(view, btn) {
    document.querySelectorAll('.hud-top-bar .hud-btn').forEach(b => {
        if (b.getAttribute('onclick') && b.getAttribute('onclick').includes('switchCamera')) {
            b.classList.remove('active');
        }
    });
    if (btn) btn.classList.add('active');
    if (field3d) field3d.setCameraView(view);
}

function toggleDayNight(btn) {
    if (!field3d) return;
    const order = ['night', 'day', 'sunset'];
    const curIdx = Math.max(0, order.indexOf(field3d.lightingMode));
    const nextMode = order[(curIdx + 1) % order.length];
    field3d.setLightingMode(nextMode);
    if (nextMode === 'day') {
        btn.innerHTML = '<i class="fas fa-sun me-1"></i>Day';
        btn.classList.remove('active');
    } else if (nextMode === 'sunset') {
        btn.innerHTML = '<i class="fas fa-cloud-sun text-warning me-1"></i>Sunset';
        btn.classList.add('active');
    } else {
        btn.innerHTML = '<i class="fas fa-moon me-1"></i>Night';
        btn.classList.add('active');
    }
}

function toggleGroundLabels(btn) {
    if (!field3d) return;
    const next = !field3d.labelsVisible;
    field3d.setLabelsVisible(next);
    btn.classList.toggle('active', next);
}

function toggleCinemaHud(btn) {
    const stage = document.getElementById('broadcastStage');
    const hidden = stage.classList.toggle('cinema-hide');
    btn.classList.toggle('active', hidden);
    btn.innerHTML = hidden
        ? '<i class="fas fa-eye me-1"></i>Show HUD'
        : '<i class="fas fa-eye-slash me-1"></i>Cinema';
}

function toggleFullscreen() {
    const stage = document.getElementById('broadcastStage');
    const fsEl = document.fullscreenElement || document.webkitFullscreenElement;
    if (!fsEl) {
        if (stage.requestFullscreen) {
            stage.requestFullscreen();
        } else if (stage.webkitRequestFullscreen) {
            stage.webkitRequestFullscreen();
        }
    } else {
        if (document.exitFullscreen) {
            document.exitFullscreen();
        } else if (document.webkitExitFullscreen) {
            document.webkitExitFullscreen();
        }
    }
}

['fullscreenchange', 'webkitfullscreenchange'].forEach(evt => {
    document.addEventListener(evt, () => {
        setTimeout(() => {
            if (field3d) field3d.onResize();
        }, 120);
    });
});

function focusGroundPlayer(id) {
    if (field3d) {
        field3d.focusPlayer(id);
    }
}

function handlePlayerSelect(id, meta, data) {
    const card = document.getElementById('playerInspector');
    const roleEl = document.getElementById('inspectorRole');
    const nameEl = document.getElementById('inspectorName');
    const statsEl = document.getElementById('inspectorStats');
    const focusBtn = document.getElementById('inspectorFocusBtn');

    roleEl.textContent = (meta?.shortCode || id).toUpperCase();
    nameEl.textContent = meta?.name || id;
    statsEl.textContent = meta?.statText ? `Live Stat: ${meta.statText}` : `Field Position: ${meta?.name || id}`;

    focusBtn.onclick = () => {
        if (field3d) field3d.focusPlayer(id);
    };
    card.style.display = 'block';
}

function closeInspector() {
    document.getElementById('playerInspector').style.display = 'none';
}

function replayLastBall(forceSlowMo = null) {
    if (!field3d) return;
    const ball = latestData?.last_ball_details || { id: Date.now(), runs: 4, extra_type: 'none', total_runs: 4, is_wicket: false, wicket_type: 'none' };
    field3d.triggerLiveBallSequence(ball, forceSlowMo !== null ? { slowMo: forceSlowMo } : {});
}

let cpSlowMoActive = false;
function toggleSlowMo(btn) {
    cpSlowMoActive = !cpSlowMoActive;
    if (btn) {
        btn.classList.toggle('active', cpSlowMoActive);
        btn.classList.toggle('btn-warning', cpSlowMoActive);
        btn.classList.toggle('btn-outline-warning', !cpSlowMoActive);
        btn.innerHTML = cpSlowMoActive
            ? '<i class="fas fa-gauge-simple-low me-1"></i>Slow-Mo ON (0.35×)'
            : '<i class="fas fa-gauge-simple-low me-1"></i>Slow-Mo';
    }
    if (field3d) field3d.setSlowMotion(cpSlowMoActive);
}

let cpWagon3dActive = false;
function toggleWagon3D(btn) {
    if (!field3d) return;
    cpWagon3dActive = !cpWagon3dActive;
    if (btn) btn.classList.toggle('active', cpWagon3dActive);
    if (cpWagon3dActive && !isDemoMode) load3DAnalyticsOverlays();
    field3d.setWagon3DVisible(cpWagon3dActive);
}

let cpPitchMap3dActive = false;
function togglePitchMap3D(btn) {
    if (!field3d) return;
    cpPitchMap3dActive = !cpPitchMap3dActive;
    if (btn) btn.classList.toggle('active', cpPitchMap3dActive);
    if (cpPitchMap3dActive && !isDemoMode) load3DAnalyticsOverlays();
    field3d.setPitchMap3DVisible(cpPitchMap3dActive);
}

function load3DAnalyticsOverlays() {
    if (isDemoMode || !matchId || !field3d) return;
    fetch(`${apiWagonWheelUrl}?match_id=${matchId}&innings=${innings}`)
        .then(r => r.json())
        .then(res => {
            if (res && res.ok && Array.isArray(res.balls) && field3d) {
                field3d.setAnalyticsOverlays(res.balls);
            }
        })
        .catch(() => {});
}

let cpReelRunning = false;
function replayLastSix() {
    if (!field3d || cpReelRunning) return;
    const balls = (latestData && Array.isArray(latestData.last_six_balls) && latestData.last_six_balls.length)
        ? latestData.last_six_balls.slice(-6)
        : [
            { runs: 1, extra_type: 'none', is_wicket: false },
            { runs: 4, extra_type: 'none', is_wicket: false },
            { runs: 0, extra_type: 'none', is_wicket: false },
            { runs: 6, extra_type: 'none', is_wicket: false },
            { runs: 2, extra_type: 'none', is_wicket: false },
            { runs: 0, extra_type: 'none', is_wicket: true, wicket_type: 'bowled' },
        ];
    cpReelRunning = true;
    balls.forEach((b, idx) => {
        setTimeout(() => {
            field3d.triggerLiveBallSequence({
                id: Date.now() + idx,
                runs: Number(b.runs || 0),
                extra_type: b.extra_type || 'none',
                total_runs: Number(b.total_runs ?? b.runs ?? 0),
                is_wicket: !!b.is_wicket,
                wicket_type: b.wicket_type || 'bowled',
            });
            if (idx === balls.length - 1) {
                setTimeout(() => { cpReelRunning = false; }, 2600);
            }
        }, idx * 2900);
    });
}

function previewShot(runs, isWicket, extraType = 'none') {
    if (!field3d || !isDemoMode) return;
    const extraRun = (extraType === 'wide' || extraType === 'no_ball') ? 1 : 0;
    const totalRuns = runs + extraRun;
    const simBall = {
        id: Date.now(),
        over: 16,
        ball: 1,
        runs,
        extras: extraRun,
        extra_type: extraType,
        total_runs: totalRuns,
        is_wicket: isWicket,
        wicket_type: isWicket ? 'bowled' : 'none'
    };
    field3d.triggerLiveBallSequence(simBall);

    if (isDemoMode) {
        demoState.score.total_runs += totalRuns;
        if (isWicket) demoState.score.wickets = Math.min(10, demoState.score.wickets + 1);
        demoState.next_striker.runs += runs;
        if (extraType !== 'wide') demoState.next_striker.balls += 1;
        const disp = isWicket
            ? 'W'
            : (extraType === 'wide'
                ? 'Wd'
                : (extraType === 'no_ball' ? (runs > 0 ? `Nb+${runs}` : 'Nb') : String(runs)));
        demoState.last_six_balls.shift();
        demoState.last_six_balls.push({
            display: disp,
            runs: totalRuns,
            is_wicket: isWicket,
            shot_angle: Math.floor(Math.random() * 360),
            shot_distance: runs >= 6 ? 96 : (runs === 4 ? 90 : (runs >= 2 ? 52 : (runs === 1 ? 30 : 0))),
            pitch_x: 32 + Math.floor(Math.random() * 36),
            pitch_y: 42 + Math.floor(Math.random() * 42),
            strike: demoState.next_striker.name,
            bowler: demoState.bowler.name
        });
        demoState.last_ball_details = simBall;
        field3d.lastBallId = simBall.id;
        applyMatchData(demoState);
        if (field3d) field3d.setAnalyticsOverlays(demoState.last_six_balls);
        triggerCommentaryLog(simBall, demoState.next_striker, demoState.bowler);
    }
}

function setPreviewField(preset, btn) {
    if (!isDemoMode) return;
    document.querySelectorAll('[onclick^="setPreviewField"]').forEach(b => b.classList.remove('active'));
    if (btn) btn.classList.add('active');
    if (field3d) {
        field3d.animateFieldSetupTransition(preset);
        document.getElementById('stadiumPresetBadge').textContent = `SETUP: ${preset.toUpperCase()}`;
        drawGroundRadar(preset);
    }
}

function drawGroundRadar(presetName) {
    const canvas = document.getElementById('groundRadarCanvas');
    if (!canvas || !field3d) return;
    const ctx = canvas.getContext('2d');
    const w = canvas.width, h = canvas.height;
    const cx = w / 2, cy = h / 2;
    const scale = 2.15;

    ctx.clearRect(0, 0, w, h);

    // Outfield circle
    const grad = ctx.createRadialGradient(cx, cy, 10, cx, cy, 134);
    grad.addColorStop(0, '#1e632a');
    grad.addColorStop(1, '#0e3516');
    ctx.fillStyle = grad;
    ctx.beginPath();
    ctx.arc(cx, cy, 134, 0, Math.PI * 2);
    ctx.fill();

    // Boundary ring
    ctx.strokeStyle = '#15d17a';
    ctx.lineWidth = 2.5;
    ctx.beginPath();
    ctx.arc(cx, cy, 55 * scale, 0, Math.PI * 2);
    ctx.stroke();

    // 30 yard circle
    ctx.strokeStyle = 'rgba(255,255,255,0.45)';
    ctx.setLineDash([4, 4]);
    ctx.lineWidth = 1.2;
    ctx.beginPath();
    ctx.arc(cx, cy, 30 * scale, 0, Math.PI * 2);
    ctx.stroke();
    ctx.setLineDash([]);

    // Pitch strip
    ctx.fillStyle = '#d2b486';
    ctx.fillRect(cx - 4, cy - 11 * scale, 8, 22 * scale);

    radarHits = [];
    const preset = field3d.fieldPresets[presetName] || field3d.fieldPresets.normal;

    const plotDot = (id, x, z, color, label) => {
        const px = cx + x * scale;
        const py = cy + z * scale;
        ctx.beginPath();
        ctx.arc(px, py, 5.2, 0, Math.PI * 2);
        ctx.fillStyle = color;
        ctx.fill();
        ctx.strokeStyle = '#041118';
        ctx.lineWidth = 1.5;
        ctx.stroke();

        ctx.fillStyle = '#e2e8f0';
        ctx.font = 'bold 9px Outfit, sans-serif';
        ctx.textAlign = 'center';
        ctx.fillText(label, px, py - 8);
        radarHits.push({ id, px, py });
    };

    plotDot('striker', 0, 9.2, '#ffb703', '★');
    plotDot('nonStriker', -1.2, -9.2, '#ffb703', 'NS');
    Object.keys(preset).forEach(k => {
        const p = preset[k];
        const col = p.role === 'keeper' ? '#15d17a' : '#00d4ff';
        plotDot(k, p.x, p.z, col, p.short || k);
    });
}

function setupRadarClick() {
    const canvas = document.getElementById('groundRadarCanvas');
    if (!canvas) return;
    canvas.addEventListener('click', (e) => {
        const rect = canvas.getBoundingClientRect();
        const x = (e.clientX - rect.left) * (canvas.width / rect.width);
        const y = (e.clientY - rect.top) * (canvas.height / rect.height);
        for (const hit of radarHits) {
            if (Math.hypot(hit.px - x, hit.py - y) <= 12) {
                focusGroundPlayer(hit.id);
                break;
            }
        }
    });
}
</script>

<script src="js/voice_and_reactions.js"></script>
<script src="js/match_alerts.js"></script>
<?php if (!$isDemoMode && $canScoreLive && $hasGullyReady && !empty($liveGullyInitial)): ?>
<script>
(function () {
    const initialGully = <?= json_encode($liveGullyInitial) ?>;
    const playerMap = <?= json_encode($liveScorePlayersMap) ?>;
    const bowlCount = <?= count($liveBowlPlayers) ?>;
    const wktLimit = <?= (int)$liveWicketsLimit ?>;
    const saveUrl = <?= json_encode(url_for('live_score_board.php')) ?>;
    const csrfToken = window.CP_CSRF_TOKEN || <?= json_encode(csrf_token()) ?>;

    let gState = Object.assign({
        started: true, innings: 1, runs: 0, wickets: 0, balls: 0,
        striker_id: 0, non_striker_id: 0, bowler_id: 0, last_over_bowler_id: 0,
        is_free_hit: false, out_player_ids: [], recent_balls: [], player_stats: {}
    }, initialGully || {});
    gState.innings = Number(gState.innings) || 1;
    gState.runs = Number(gState.runs) || 0;
    gState.wickets = Number(gState.wickets) || 0;
    gState.balls = Number(gState.balls) || 0;
    gState.striker_id = Number(gState.striker_id) || 0;
    gState.non_striker_id = Number(gState.non_striker_id) || 0;
    gState.bowler_id = Number(gState.bowler_id) || 0;
    gState.last_over_bowler_id = Number(gState.last_over_bowler_id) || 0;
    gState.is_free_hit = Boolean(gState.is_free_hit);
    gState.out_player_ids = Array.isArray(gState.out_player_ids) ? gState.out_player_ids.map(Number).filter(x => x > 0) : [];
    gState.recent_balls = Array.isArray(gState.recent_balls) ? gState.recent_balls : [];
    if (!gState.player_stats || typeof gState.player_stats !== 'object' || Array.isArray(gState.player_stats)) {
        gState.player_stats = {};
    }

    const histKey = 'cp3d_hist_' + String(matchId);
    let hist = [];
    try {
        const savedHist = sessionStorage.getItem(histKey);
        if (savedHist) {
            const parsed = JSON.parse(savedHist);
            if (Array.isArray(parsed)) hist = parsed.slice(-15);
        }
    } catch (e) {}
    function pushHist() {
        hist.push(JSON.stringify(gState));
        if (hist.length > 15) hist.shift();
        try { sessionStorage.setItem(histKey, JSON.stringify(hist)); } catch (e) {}
    }
    const sSel = document.getElementById('cp3dStriker');
    const nsSel = document.getElementById('cp3dNonStriker');
    const bSel = document.getElementById('cp3dBowler');
    const noticeEl = document.getElementById('cp3dScorerNotice');
    const statusEl = document.getElementById('cp3dSaveStatus');
    const nbBox = document.getElementById('cp3dNbBox');
    const wktBox = document.getElementById('cp3dWktBox');
    const outWrap = document.getElementById('cp3dOutPlayerWrap');
    const outTypeLbl = document.getElementById('cp3dOutTypeLbl');
    const outBtns = document.getElementById('cp3dOutPlayerBtns');
    const fldWrap = document.getElementById('cp3dFielderWrap');
    const fldLbl = document.getElementById('cp3dFielderLbl');
    const fldSel = document.getElementById('cp3dFielderSel');
    const roWrap = document.getElementById('cp3dRoRunsWrap');
    const wktSummary = document.getElementById('cp3dWktSummary');
    const wktConfirm = document.getElementById('cp3dWktConfirm');

    let pWktType = '';
    let pOutId = 0;
    let pRoRuns = 0;

    function getStat(pid) {
        const k = String(pid);
        if (!gState.player_stats[k]) {
            gState.player_stats[k] = { runs: 0, balls: 0, fours: 0, sixes: 0, bowled_balls: 0, runs_conceded: 0, wickets: 0, catches: 0, runouts: 0, stumpings: 0 };
        }
        const ps = gState.player_stats[k];
        ['fours', 'sixes', 'catches', 'runouts', 'stumpings'].forEach(f => { if (ps[f] === undefined) ps[f] = 0; });
        return ps;
    }

    function setNotice(msg) {
        if (!noticeEl) return;
        if (!msg) { noticeEl.classList.add('d-none'); return; }
        noticeEl.textContent = msg;
        noticeEl.classList.remove('d-none');
    }

    function pushBall(label, type) {
        gState.recent_balls.push({ label, type });
        if (gState.recent_balls.length > 12) gState.recent_balls = gState.recent_balls.slice(-12);
    }

    function syncDropdowns() {
        const outSet = new Set(gState.out_player_ids);
        [sSel, nsSel].forEach(sel => {
            if (!sel) return;
            Array.from(sel.options).forEach(opt => {
                const pid = Number(opt.value);
                if (pid <= 0) return;
                const base = playerMap[String(pid)] || opt.textContent.replace(' (OUT)', '');
                opt.disabled = outSet.has(pid);
                opt.textContent = outSet.has(pid) ? `${base} (OUT)` : base;
            });
        });
        if (sSel) sSel.value = String(gState.striker_id || 0);
        if (nsSel) nsSel.value = String(gState.non_striker_id || 0);
        if (bSel) {
            Array.from(bSel.options).forEach(opt => {
                const pid = Number(opt.value);
                if (pid <= 0) return;
                const base = playerMap[String(pid)] || opt.textContent.replace(' (Prev Over)', '');
                const blocked = (bowlCount > 1 && gState.last_over_bowler_id > 0 && pid === gState.last_over_bowler_id);
                opt.disabled = blocked;
                opt.textContent = blocked ? `${base} (Prev Over)` : base;
            });
            bSel.value = String(gState.bowler_id || 0);
        }
    }

    function validReady() {
        const outSet = new Set(gState.out_player_ids);
        if (!gState.striker_id || !gState.non_striker_id || !gState.bowler_id) {
            setNotice('Select Striker, Non-Striker, and Bowler before adding the next ball.');
            return false;
        }
        if (gState.striker_id === gState.non_striker_id) {
            setNotice('Striker and Non-Striker must be different players.');
            return false;
        }
        if (outSet.has(gState.striker_id) || outSet.has(gState.non_striker_id)) {
            setNotice('An OUT batsman cannot continue batting.');
            return false;
        }
        if (gState.wickets >= wktLimit) {
            setNotice('All out / wickets limit reached!');
            return false;
        }
        setNotice('');
        return true;
    }

    function applyOptimisticHud() {
        const oversStr = Math.floor(gState.balls / 6) + '.' + (gState.balls % 6);
        const crrStr = gState.balls > 0 ? (gState.runs / (gState.balls / 6)).toFixed(2) : '0.00';
        const rEl = document.getElementById('hudRuns'); if (rEl) rEl.textContent = String(gState.runs);
        const wEl = document.getElementById('hudWickets'); if (wEl) wEl.textContent = String(gState.wickets);
        const oEl = document.getElementById('hudOvers'); if (oEl) oEl.textContent = oversStr;
        const cEl = document.getElementById('hudCrr'); if (cEl) cEl.textContent = crrStr;
        const fhEl = document.getElementById('freeHitBadge'); if (fhEl) fhEl.style.display = gState.is_free_hit ? 'inline-block' : 'none';
        const tlEl = document.getElementById('ballTimeline');
        if (tlEl) {
            tlEl.innerHTML = gState.recent_balls.slice(-6).map(b => {
                const lbl = b.label || '0';
                const cls = b.type === 'wicket' ? 'wicket' : (lbl === '6' ? 'runs-6' : (lbl === '4' ? 'runs-4' : (b.type === 'extra' ? 'extra' : (lbl === '0' ? 'runs-0' : 'runs-1'))));
                return `<span class="ball-dot ${cls}">${lbl}</span>`;
            }).join('');
        }
        const sSt = gState.player_stats[String(gState.striker_id)] || {};
        const nsSt = gState.player_stats[String(gState.non_striker_id)] || {};
        const bSt = gState.player_stats[String(gState.bowler_id)] || {};
        const sn = document.getElementById('hudStrikerName'); if (sn && gState.striker_id) sn.textContent = playerMap[String(gState.striker_id)] || '-';
        const ss = document.getElementById('hudStrikerScore'); if (ss) ss.textContent = `${sSt.runs || 0} (${sSt.balls || 0})`;
        const nsn = document.getElementById('hudNonStrikerName'); if (nsn && gState.non_striker_id) nsn.textContent = playerMap[String(gState.non_striker_id)] || '-';
        const nss = document.getElementById('hudNonStrikerScore'); if (nss) nss.textContent = `${nsSt.runs || 0} (${nsSt.balls || 0})`;
        const bn = document.getElementById('hudBowlerName'); if (bn && gState.bowler_id) bn.textContent = playerMap[String(gState.bowler_id)] || '-';
        const bb = Number(bSt.bowled_balls || 0);
        const bf = document.getElementById('hudBowlerFigures'); if (bf) bf.textContent = `${bSt.wickets || 0}W • ${Math.floor(bb / 6)}.${bb % 6} ov`;
    }

    async function saveAndRefresh(ballDetails, isUndo = false) {
        syncDropdowns();
        applyOptimisticHud();
        if (ballDetails) {
            gState.last_ball_details = ballDetails;
            lastRecordedBallId = ballDetails.id;
            if (field3d) field3d.triggerLiveBallSequence(ballDetails);
        }
        if (statusEl) statusEl.innerHTML = '<i class="fas fa-spinner fa-spin text-warning me-1"></i>Saving...';
        try {
            const fd = new FormData();
            fd.append('action', 'save_score');
            fd.append('ajax', '1');
            if (isUndo) fd.append('is_undo', '1');
            fd.append('match_id', String(matchId));
            fd.append('csrf_token', csrfToken);
            fd.append('gully_json', JSON.stringify(gState));
            const resp = await fetch(saveUrl, { method: 'POST', body: fd });
            const rawText = await resp.text();
            let json = null;
            try { json = JSON.parse(rawText); } catch (parseErr) {}
            if (!json) {
                throw new Error(resp.ok ? 'Server returned an invalid response.' : `Save failed (HTTP ${resp.status}).`);
            }
            if (!resp.ok || !json.success) {
                throw new Error(json.error || 'Save failed');
            }
            if (statusEl) statusEl.innerHTML = '<i class="fas fa-check-circle text-success me-1"></i>Saved &amp; synced live!';
            // Skip redundant full fetch when SSE is already connected & pushing updates
            if (!sseHealthy) {
                refreshScoreboard();
            }
        } catch (err) {
            if (statusEl) statusEl.innerHTML = `<span style="color:#fca5a5;"><i class="fas fa-triangle-exclamation me-1"></i>${err.message || 'Save error'}</span>`;
            setNotice(err.message || 'Could not save score.');
        }
    }

    function swapStrike() {
        const t = gState.striker_id;
        gState.striker_id = gState.non_striker_id;
        gState.non_striker_id = t;
    }

    function addRun(r) {
        nbBox.classList.add('d-none');
        wktBox.classList.add('d-none');
        if (!validReady()) return;
        pushHist();

        const s = getStat(gState.striker_id);
        const bw = getStat(gState.bowler_id);
        s.runs += r; s.balls += 1;
        if (r === 4) s.fours += 1;
        if (r === 6) s.sixes += 1;
        bw.bowled_balls += 1; bw.runs_conceded += r;
        gState.runs += r; gState.balls += 1; gState.is_free_hit = false;
        pushBall(String(r), r === 6 ? 'six' : (r === 4 ? 'four' : (r === 0 ? 'dot' : 'run')));

        if (r % 2 === 1) swapStrike();
        if (gState.balls > 0 && gState.balls % 6 === 0) {
            swapStrike();
            gState.last_over_bowler_id = gState.bowler_id;
            if (bowlCount > 1) { gState.bowler_id = 0; setNotice('Over complete! Pick a new Bowler above.'); }
        }
        const idx = Math.max(0, gState.balls - 1);
        const zoneSel = document.getElementById('cp3dShotZone');
        const lenSel = document.getElementById('cp3dPitchLen');
        const spAngle = (zoneSel && zoneSel.value !== '') ? Number(zoneSel.value) : null;
        const spDist = spAngle !== null ? (r >= 6 ? 96 : (r === 4 ? 90 : (r >= 2 ? 55 : 32))) : null;
        const spPy = (lenSel && lenSel.value !== '') ? Number(lenSel.value) : null;
        const spPx = spPy !== null ? 50 : null;
        if (zoneSel) zoneSel.value = '';
        if (lenSel) lenSel.value = '';
        saveAndRefresh({ id: Date.now(), over: Math.floor(idx / 6), ball: (idx % 6) + 1, runs: r, extras: 0, total_runs: r, extra_type: 'none', is_wicket: false, wicket_type: 'none', shot_angle: spAngle, shot_distance: spDist, pitch_x: spPx, pitch_y: spPy });
    }

    function addWide() {
        nbBox.classList.add('d-none');
        wktBox.classList.add('d-none');
        if (!validReady()) return;
        pushHist();
        getStat(gState.bowler_id).runs_conceded += 1;
        gState.runs += 1;
        pushBall('Wd', 'extra');
        saveAndRefresh({ id: Date.now(), over: Math.floor(gState.balls / 6), ball: (gState.balls % 6) + 1, runs: 0, extras: 1, total_runs: 1, extra_type: 'wide', is_wicket: false, wicket_type: 'none' });
    }

    function addNoBall(extraBat) {
        nbBox.classList.add('d-none');
        wktBox.classList.add('d-none');
        if (!validReady()) return;
        pushHist();
        const s = getStat(gState.striker_id);
        const bw = getStat(gState.bowler_id);
        const tot = 1 + extraBat;
        if (extraBat > 0) {
            s.runs += extraBat;
            if (extraBat === 4) s.fours += 1;
            if (extraBat === 6) s.sixes += 1;
        }
        s.balls += 1; bw.runs_conceded += tot;
        gState.runs += tot; gState.is_free_hit = true;
        pushBall(extraBat > 0 ? `Nb+${extraBat}` : 'Nb', 'extra');
        if (extraBat % 2 === 1) swapStrike();
        setNotice(`No Ball + ${extraBat} (${tot} total) — FREE HIT next ball!`);
        saveAndRefresh({ id: Date.now(), over: Math.floor(gState.balls / 6), ball: (gState.balls % 6) + 1, runs: extraBat, extras: 1, total_runs: tot, extra_type: 'no_ball', is_wicket: false, wicket_type: 'none' });
    }

    function updateWktSummary() {
        const labels = { caught: 'Caught Out', run_out: 'Run Out', stumped: 'Stumped Out', lbw: 'LBW Out', bowled: 'Bowled', hit_wicket: 'Hit Wicket' };
        if (!pWktType) { wktSummary.textContent = 'Choose a dismissal type above.'; wktConfirm.disabled = true; return; }
        const oid = pOutId || gState.striker_id;
        const oname = playerMap[String(oid)] || 'Batsman';
        const fid = Number(fldSel.value) || 0;
        const fname = fid > 0 ? (playerMap[String(fid)] || 'Fielder') : '';
        const fhProt = gState.is_free_hit && pWktType !== 'run_out';
        if (fhProt) {
            wktSummary.textContent = `FREE HIT! ${oname} (${labels[pWktType]}) is NOT OUT — continues batting!`;
            wktConfirm.textContent = 'Call Not Out (Free Hit)';
            wktConfirm.className = 'btn btn-sm btn-warning text-dark fw-bold px-4';
        } else {
            wktSummary.textContent = `${oname} — ${labels[pWktType]}${fname ? ' (by ' + fname + ')' : ''}${pWktType === 'run_out' && pRoRuns > 0 ? ' + ' + pRoRuns + 'r' : ''}`;
            wktConfirm.textContent = 'Confirm Wicket';
            wktConfirm.className = 'btn btn-sm btn-danger fw-bold px-4';
        }
        wktConfirm.disabled = false;
    }

    function recordWicket() {
        if (!pWktType || !validReady()) return;
        wktBox.classList.add('d-none');
        pushHist();

        const targetOut = (pOutId > 0 && (pOutId === gState.striker_id || pOutId === gState.non_striker_id)) ? pOutId : gState.striker_id;
        const fid = Number(fldSel.value) || 0;
        const s = getStat(gState.striker_id);
        const bw = getStat(gState.bowler_id);
        const oname = playerMap[String(targetOut)] || 'Batsman';
        const labels = { caught: 'Caught Out', run_out: 'Run Out', stumped: 'Stumped Out', lbw: 'LBW Out', bowled: 'Bowled', hit_wicket: 'Hit Wicket' };

        // Official Free Hit rule: Caught, LBW, Hit Wicket, Bowled, Stumped are NOT OUT
        if (gState.is_free_hit && pWktType !== 'run_out') {
            s.balls += 1; bw.bowled_balls += 1; gState.balls += 1; gState.is_free_hit = false;
            pushBall('FH•0', 'dot');
            if (gState.balls % 6 === 0) {
                swapStrike();
                gState.last_over_bowler_id = gState.bowler_id;
                if (bowlCount > 1) gState.bowler_id = 0;
            }
            setNotice(`FREE HIT! ${oname} (${labels[pWktType]}) is NOT OUT — continues batting!`);
            const idx = Math.max(0, gState.balls - 1);
            saveAndRefresh({ id: Date.now(), over: Math.floor(idx / 6), ball: (idx % 6) + 1, runs: 0, extras: 0, total_runs: 0, extra_type: 'none', is_wicket: false, wicket_type: 'none' });
            return;
        }

        const roExtra = pWktType === 'run_out' ? Math.max(0, pRoRuns) : 0;
        s.balls += 1;
        if (roExtra > 0) { s.runs += roExtra; bw.runs_conceded += roExtra; gState.runs += roExtra; }
        bw.bowled_balls += 1;
        if (pWktType !== 'run_out') bw.wickets += 1;
        if (fid > 0) {
            const fs = getStat(fid);
            if (pWktType === 'caught') fs.catches += 1;
            else if (pWktType === 'run_out') fs.runouts += 1;
            else if (pWktType === 'stumped') fs.stumpings += 1;
        }
        if (!gState.out_player_ids.includes(targetOut)) gState.out_player_ids.push(targetOut);
        if (!gState.dismissals || typeof gState.dismissals !== 'object' || Array.isArray(gState.dismissals)) gState.dismissals = {};
        const bwName = playerMap[String(gState.bowler_id)] || 'Bowler';
        const fNameTxt = fid > 0 ? (playerMap[String(fid)] || '') : '';
        const dismTxt = {
            caught: fNameTxt ? `c ${fNameTxt} b ${bwName}` : `c & b ${bwName}`,
            run_out: fNameTxt ? `run out (${fNameTxt})` : 'run out',
            stumped: fNameTxt ? `st ${fNameTxt} b ${bwName}` : `st b ${bwName}`,
            lbw: `lbw b ${bwName}`,
            bowled: `b ${bwName}`,
            hit_wicket: `hit wicket b ${bwName}`
        }[pWktType] || 'out';
        gState.dismissals[String(targetOut)] = dismTxt;
        gState.wickets += 1; gState.balls += 1; gState.is_free_hit = false;
        const shortTag = { caught: 'W (C)', run_out: 'W (RO)', stumped: 'W (St)', lbw: 'W (LBW)', bowled: 'W (B)', hit_wicket: 'W (HW)' }[pWktType] || 'W';
        pushBall(roExtra > 0 ? `${roExtra}+${shortTag}` : shortTag, 'wicket');

        const overDone = gState.balls % 6 === 0;
        if (overDone) {
            gState.last_over_bowler_id = gState.bowler_id;
            if (bowlCount > 1) gState.bowler_id = 0;
        }
        if (gState.wickets < wktLimit) {
            const wasNs = (targetOut === gState.non_striker_id);
            if (wasNs) gState.non_striker_id = 0; else gState.striker_id = 0;
            setNotice(`${oname} (${labels[pWktType]})! Select next ${wasNs ? 'Non-Striker' : 'Striker'}${overDone && bowlCount > 1 ? ' and new Bowler' : ''}.`);
        } else {
            setNotice(`${oname} (${labels[pWktType]})! All out!`);
        }
        const idx = Math.max(0, gState.balls - 1);
        saveAndRefresh({ id: Date.now(), over: Math.floor(idx / 6), ball: (idx % 6) + 1, runs: roExtra, extras: 0, total_runs: roExtra, extra_type: 'none', is_wicket: true, wicket_type: pWktType, out_player_id: targetOut, fielder_id: fid > 0 ? fid : null });
    }

    document.querySelectorAll('.cp3d-run-btn').forEach(b => b.addEventListener('click', () => addRun(Number(b.dataset.cp3dRun))));
    document.getElementById('cp3dWideBtn').addEventListener('click', addWide);
    document.getElementById('cp3dNbBtn').addEventListener('click', () => { wktBox.classList.add('d-none'); nbBox.classList.toggle('d-none'); });
    document.getElementById('cp3dNbCancel').addEventListener('click', () => nbBox.classList.add('d-none'));
    document.querySelectorAll('.cp3d-nb-run-btn').forEach(b => b.addEventListener('click', () => addNoBall(Number(b.dataset.cp3dNb))));

    document.getElementById('cp3dWicketBtn').addEventListener('click', () => {
        nbBox.classList.add('d-none');
        if (!validReady()) return;
        pWktType = ''; pOutId = gState.striker_id; pRoRuns = 0; fldSel.value = '0';
        document.querySelectorAll('.cp3d-wkt-type').forEach(b => { b.classList.remove('btn-danger'); b.classList.add('btn-outline-danger'); });
        outWrap.classList.add('d-none'); fldWrap.classList.add('d-none'); roWrap.classList.add('d-none');
        wktBox.classList.toggle('d-none');
        updateWktSummary();
    });
    document.getElementById('cp3dWktCancel').addEventListener('click', () => wktBox.classList.add('d-none'));
    document.querySelectorAll('.cp3d-wkt-type').forEach(b => b.addEventListener('click', () => {
        pWktType = b.dataset.wt; pOutId = gState.striker_id; pRoRuns = 0;
        document.querySelectorAll('.cp3d-wkt-type').forEach(x => {
            x.classList.toggle('btn-danger', x === b);
            x.classList.toggle('btn-outline-danger', x !== b);
        });
        if (pWktType === 'run_out' || pWktType === 'caught') {
            outTypeLbl.textContent = pWktType === 'run_out' ? 'Run Out' : 'Caught Out';
            const cands = [];
            if (gState.striker_id > 0) cands.push({ id: gState.striker_id, role: 'Striker', name: playerMap[String(gState.striker_id)] || 'Striker' });
            if (gState.non_striker_id > 0 && gState.non_striker_id !== gState.striker_id) cands.push({ id: gState.non_striker_id, role: 'Non-Striker', name: playerMap[String(gState.non_striker_id)] || 'Non-Striker' });
            outBtns.innerHTML = cands.map((c, i) => `<button type="button" class="btn btn-sm ${i === 0 ? 'btn-danger active' : 'btn-outline-light'} cp3d-out-btn" data-op="${c.id}">${c.name} (${c.role})</button>`).join('');
            outBtns.querySelectorAll('.cp3d-out-btn').forEach(ob => ob.addEventListener('click', () => {
                pOutId = Number(ob.dataset.op);
                outBtns.querySelectorAll('.cp3d-out-btn').forEach(x => {
                    x.classList.toggle('btn-danger', x === ob); x.classList.toggle('active', x === ob); x.classList.toggle('btn-outline-light', x !== ob);
                });
                updateWktSummary();
            }));
            outWrap.classList.remove('d-none');
        } else { outWrap.classList.add('d-none'); }

        if (['caught', 'run_out', 'stumped'].includes(pWktType)) {
            fldLbl.textContent = pWktType === 'caught' ? 'Caught by (Fielder)' : (pWktType === 'run_out' ? 'Run Out by (Fielder)' : 'Stumped by (Keeper / Fielder)');
            fldWrap.classList.remove('d-none');
        } else { fldWrap.classList.add('d-none'); fldSel.value = '0'; }
        roWrap.classList.toggle('d-none', pWktType !== 'run_out');
        document.querySelectorAll('.cp3d-ro-run').forEach(x => x.classList.toggle('active', x.dataset.ro === '0'));
        updateWktSummary();
    }));
    document.querySelectorAll('.cp3d-ro-run').forEach(b => b.addEventListener('click', () => {
        pRoRuns = Number(b.dataset.ro) || 0;
        document.querySelectorAll('.cp3d-ro-run').forEach(x => x.classList.toggle('active', x === b));
        updateWktSummary();
    }));
    fldSel.addEventListener('change', updateWktSummary);
    wktConfirm.addEventListener('click', recordWicket);

    document.getElementById('cp3dUndoBtn').addEventListener('click', () => {
        if (!hist.length) { setNotice('No ball from this session to undo — use Full Scorer for older balls.'); return; }
        gState = JSON.parse(hist.pop());
        try { sessionStorage.setItem(histKey, JSON.stringify(hist)); } catch (e) {}
        setNotice('Last ball undone.');
        saveAndRefresh(null, true);
    });
    const endInn1Btn = document.getElementById('cp3dEndInn1Btn');
    if (endInn1Btn) {
        endInn1Btn.addEventListener('click', () => {
            if (!confirm('End 1st Innings now and swap teams for the 2nd Innings?')) return;
            document.getElementById('cp3dEndInn1Json').value = JSON.stringify(gState);
            document.getElementById('cp3dEndInn1Form').submit();
        });
    }

    // Keyboard shortcuts for fast scoring in 3D Live (0-6, W = wicket, U = undo)
    document.addEventListener('keydown', (e) => {
        const tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
        if (['input', 'select', 'textarea'].includes(tag) || e.ctrlKey || e.metaKey || e.altKey) return;
        const k = e.key.toLowerCase();
        if (['0', '1', '2', '3', '4', '6'].includes(k)) {
            addRun(Number(k));
        } else if (k === 'w') {
            document.getElementById('cp3dWicketBtn').click();
        } else if (k === 'u') {
            document.getElementById('cp3dUndoBtn').click();
        }
    });
    document.getElementById('cp3dSwapBtn').addEventListener('click', () => { swapStrike(); saveAndRefresh(null); });
    sSel.addEventListener('change', () => { gState.striker_id = Number(sSel.value) || 0; setNotice(''); saveAndRefresh(null); });
    nsSel.addEventListener('change', () => { gState.non_striker_id = Number(nsSel.value) || 0; setNotice(''); saveAndRefresh(null); });
    bSel.addEventListener('change', () => { gState.bowler_id = Number(bSel.value) || 0; setNotice(''); saveAndRefresh(null); });

    syncDropdowns();
})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/footer.php'; ?>
