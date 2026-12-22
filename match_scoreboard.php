<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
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

<style>
body {
    font-family: 'Outfit', sans-serif;
    background: radial-gradient(1200px 600px at 50% -10%, rgba(21, 209, 122, 0.14), transparent 60%), #060c10 !important;
    color: #eef8f3;
    overflow-x: hidden;
}

main.cp-container {
    max-width: 1480px !important;
}

.broadcast-stage {
    position: relative;
    height: clamp(500px, 68vh, 720px);
    width: 100%;
    border-radius: 22px;
    overflow: hidden;
    background: #060b10;
    border: 1px solid rgba(21, 209, 122, 0.28);
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65), 0 0 40px rgba(21, 209, 122, 0.08);
}

.stage-viewport {
    position: relative;
    width: 100%;
    height: 100%;
}

.broadcast-stage:fullscreen {
    height: 100vh !important;
    border-radius: 0 !important;
    border: none !important;
}

.broadcast-stage:fullscreen .stage-viewport {
    height: 100vh !important;
}

#fieldContainer3d {
    width: 100%;
    height: 100%;
    position: relative;
}

/* Top Floating Broadcast Bar */
.hud-top-bar {
    position: absolute;
    top: 14px;
    left: 14px;
    right: 14px;
    z-index: 12;
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    pointer-events: none;
}

.hud-pill-group {
    pointer-events: auto;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    padding: 6px 10px;
    border-radius: 999px;
    background: rgba(7, 15, 22, 0.78);
    border: 1px solid rgba(255, 255, 255, 0.12);
    backdrop-filter: blur(12px);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.45);
}

.hud-cam-group,
.hud-util-group {
    scrollbar-width: none;
    -ms-overflow-style: none;
}
.hud-cam-group::-webkit-scrollbar,
.hud-util-group::-webkit-scrollbar {
    display: none;
}

.live-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #15d17a;
    box-shadow: 0 0 10px #15d17a;
    animation: livePulse 1.4s infinite;
    display: inline-block;
}

@keyframes livePulse {
    0%, 100% { opacity: 1; transform: scale(1); }
    50% { opacity: 0.45; transform: scale(1.3); }
}

.hud-btn {
    border: 1px solid rgba(255, 255, 255, 0.12);
    background: rgba(255, 255, 255, 0.05);
    color: #cbd5e1;
    border-radius: 999px;
    font-size: 0.74rem;
    font-weight: 700;
    letter-spacing: 0.03em;
    padding: 5px 11px;
    transition: all 0.2s ease;
    cursor: pointer;
    text-decoration: none;
    white-space: nowrap;
    flex-shrink: 0;
}

.hud-btn:hover {
    background: rgba(21, 209, 122, 0.18);
    border-color: rgba(21, 209, 122, 0.5);
    color: #ffffff;
}

.hud-btn.active {
    background: linear-gradient(135deg, #15d17a, #00d4ff);
    color: #04130c;
    border-color: transparent;
    box-shadow: 0 0 14px rgba(21, 209, 122, 0.45);
}

/* Floating Player Inspector Card inside 3D Ground */
.player-inspector-float {
    position: absolute;
    top: 72px;
    left: 16px;
    z-index: 12;
    width: 270px;
    padding: 12px 14px;
    border-radius: 16px;
    background: rgba(7, 15, 22, 0.86);
    border: 1px solid rgba(0, 212, 255, 0.35);
    backdrop-filter: blur(14px);
    box-shadow: 0 14px 36px rgba(0, 0, 0, 0.55);
    display: none;
}

/* Bottom Broadcast Scorebug */
.hud-bottom-scorebug {
    position: absolute;
    bottom: 14px;
    left: 14px;
    right: 14px;
    z-index: 12;
    display: grid;
    grid-template-columns: minmax(250px, 1.15fr) minmax(260px, 1.35fr) minmax(210px, 0.9fr);
    gap: 10px;
    align-items: stretch;
    pointer-events: none;
    transition: opacity 0.25s ease, transform 0.25s ease;
}

.broadcast-stage.cinema-hide .hud-bottom-scorebug,
.broadcast-stage.cinema-hide .player-inspector-float {
    opacity: 0;
    transform: translateY(16px);
    pointer-events: none !important;
}

.scorebug-panel {
    pointer-events: auto;
    background: rgba(7, 14, 20, 0.84);
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 16px;
    padding: 10px 14px;
    backdrop-filter: blur(14px);
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.55);
    display: flex;
    flex-direction: column;
    justify-content: center;
}

.scorebug-main {
    border-left: 4px solid #15d17a;
    background: linear-gradient(135deg, rgba(13, 30, 38, 0.92), rgba(7, 14, 20, 0.86));
}

.scorebug-digits {
    font-size: clamp(1.7rem, 2.5vw, 2.35rem);
    font-weight: 900;
    line-height: 1;
    letter-spacing: -0.02em;
    background: linear-gradient(135deg, #ffffff 30%, #15d17a 100%);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
}

.hud-player-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 3px 6px;
    border-radius: 8px;
    font-size: 0.8rem;
    cursor: pointer;
    transition: background 0.15s;
}

.hud-player-row:hover {
    background: rgba(255, 255, 255, 0.08);
}

.hud-player-row.striker {
    background: rgba(255, 183, 3, 0.12);
    border-left: 3px solid #ffb703;
}

.hud-player-row.bowler {
    background: rgba(0, 212, 255, 0.1);
    border-left: 3px solid #00d4ff;
    margin-top: 3px;
}

/* Glass Cards below stage */
.glass-card {
    background: rgba(13, 23, 29, 0.65) !important;
    border: 1px solid rgba(255, 255, 255, 0.08) !important;
    backdrop-filter: blur(16px);
    border-radius: 18px !important;
    box-shadow: 0 10px 32px rgba(0, 0, 0, 0.35);
}

.neon-green-text {
    color: #15d17a;
    text-shadow: 0 0 12px rgba(21, 209, 122, 0.35);
}

.neon-cyan-text {
    color: #00d4ff;
    text-shadow: 0 0 12px rgba(0, 212, 255, 0.35);
}

.custom-stat-label {
    font-size: 0.72rem;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: #94b4a5;
}

.custom-stat-val {
    font-size: 1.1rem;
    font-weight: 700;
}

.player-highlight-card {
    border-left: 4px solid #ffb703 !important;
    background: rgba(255, 183, 3, 0.05);
}

.bowler-highlight-card {
    border-left: 4px solid #00d4ff !important;
    background: rgba(0, 212, 255, 0.05);
}

.ball-timeline-container {
    display: flex;
    gap: 0.42rem;
    justify-content: flex-start;
    align-items: center;
    overflow-x: auto;
    padding: 0.25rem 0;
}

.ball-dot {
    width: 2rem;
    height: 2rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    font-weight: 800;
    font-size: 0.76rem;
    flex-shrink: 0;
    animation: scaleIn 0.35s ease forwards;
}

@keyframes scaleIn {
    0% { transform: scale(0.3); opacity: 0; }
    100% { transform: scale(1); opacity: 1; }
}

.ball-dot.runs-0 { background: rgba(255, 255, 255, 0.1); color: #e2e8f0; border: 1px solid rgba(255, 255, 255, 0.2); }
.ball-dot.runs-1, .ball-dot.runs-3 { background: rgba(0, 212, 255, 0.22); color: #38bdf8; border: 1px solid rgba(0, 212, 255, 0.45); }
.ball-dot.runs-2 { background: rgba(0, 212, 255, 0.32); color: #ffffff; border: 1px solid rgba(0, 212, 255, 0.65); }
.ball-dot.runs-4 { background: rgba(255, 183, 3, 0.25); color: #fbbf24; border: 1px solid rgba(255, 183, 3, 0.65); box-shadow: 0 0 12px rgba(255, 183, 3, 0.35); }
.ball-dot.runs-6 { background: rgba(236, 72, 153, 0.28); color: #f472b6; border: 1px solid rgba(236, 72, 153, 0.7); box-shadow: 0 0 14px rgba(236, 72, 153, 0.45); }
.ball-dot.wicket { background: #ef4444; color: #fff; border: 1px solid #fecaca; box-shadow: 0 0 15px rgba(239, 68, 68, 0.65); }
.ball-dot.wide, .ball-dot.no-ball { background: rgba(21, 209, 122, 0.22); color: #4ade80; border: 1px solid rgba(21, 209, 122, 0.5); }

.commentary-box {
    max-height: 220px;
    overflow-y: auto;
    font-size: 0.86rem;
    line-height: 1.6;
}

.commentary-item {
    border-left: 3px solid rgba(255, 255, 255, 0.16);
    padding: 6px 10px;
    border-radius: 0 8px 8px 0;
    margin-bottom: 8px;
    background: rgba(255, 255, 255, 0.02);
}

.commentary-item.wicket { border-color: #ef4444; background: rgba(239, 68, 68, 0.08); }
.commentary-item.boundary { border-color: #ffb703; background: rgba(255, 183, 3, 0.08); }

.nav-tabs .nav-link {
    color: #94b4a5;
    border: none;
    font-size: 0.86rem;
    font-weight: 600;
}

.nav-tabs .nav-link.active {
    background: transparent !important;
    color: #15d17a !important;
    border-bottom: 2px solid #15d17a !important;
}

.accordion-item { background: transparent !important; border: none !important; }
.accordion-button {
    background: rgba(255, 255, 255, 0.03) !important;
    color: #eef8f3 !important;
    font-size: 0.9rem;
    font-weight: 600;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06) !important;
}
.accordion-button:not(.collapsed) {
    box-shadow: none !important;
    color: #15d17a !important;
}

#freeHitBadge {
    animation: freeHitPulse 1s infinite;
}
@keyframes freeHitPulse {
    0% { transform: scale(1); box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.5); }
    70% { transform: scale(1.06); box-shadow: 0 0 0 8px rgba(239, 68, 68, 0); }
    100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
}

.score-summary-divider {
    border-bottom: 1px solid rgba(255, 255, 255, 0.14);
    padding-bottom: 1rem;
}

@media (min-width: 768px) {
    .score-summary-divider {
        border-bottom: none;
        padding-bottom: 0;
        border-right: 1px solid rgba(255, 255, 255, 0.14);
    }
}

.match-select-control {
    width: auto;
    min-width: 210px;
}

.stage-nav-tabs {
    flex-wrap: nowrap;
    overflow-x: auto;
    scrollbar-width: none;
    -ms-overflow-style: none;
}
.stage-nav-tabs::-webkit-scrollbar {
    display: none;
}
.stage-nav-tabs .nav-link {
    white-space: nowrap;
    flex-shrink: 0;
}

/* Tablet & Mobile Responsive Broadcast Stage */
@media (max-width: 991px) {
    .broadcast-stage {
        height: auto;
        border-radius: 18px;
    }
    .stage-viewport {
        height: clamp(360px, 48vh, 460px);
    }
    .hud-top-bar {
        top: 10px;
        left: 10px;
        right: 10px;
        flex-wrap: nowrap;
        gap: 8px;
    }
    .hud-cam-group {
        flex: 1 1 auto;
        min-width: 0;
        flex-wrap: nowrap;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        padding: 5px 8px;
    }
    .hud-util-group {
        flex-shrink: 0;
        flex-wrap: nowrap;
        padding: 5px 8px;
    }
    .hud-bottom-scorebug {
        position: static;
        width: 100%;
        padding: 10px;
        gap: 8px;
        grid-template-columns: minmax(195px, 1fr) minmax(230px, 1.35fr) minmax(175px, 0.95fr);
        background: rgba(7, 14, 20, 0.96);
        border-top: 1px solid rgba(21, 209, 122, 0.22);
        pointer-events: auto;
    }
    .broadcast-stage.cinema-hide .hud-cam-group,
    .broadcast-stage.cinema-hide .player-inspector-float {
        opacity: 0;
        transform: translateY(-8px);
        pointer-events: none !important;
    }
    .broadcast-stage.cinema-hide .hud-bottom-scorebug {
        opacity: 1;
        transform: none;
        pointer-events: auto !important;
    }
    .broadcast-stage:fullscreen .hud-bottom-scorebug {
        position: absolute;
        bottom: 10px;
        left: 10px;
        right: 10px;
        width: auto;
        padding: 0;
        background: transparent;
        border-top: none;
    }
    .broadcast-stage:fullscreen.cinema-hide .hud-bottom-scorebug {
        opacity: 0;
        transform: translateY(16px);
        pointer-events: none !important;
    }
}

/* Large Phones / Small Tablets */
@media (max-width: 767px) {
    .match-select-control {
        width: 100%;
        min-width: 0;
        flex: 1 1 100%;
    }
    .stage-viewport {
        height: clamp(275px, 42vh, 340px);
    }
    .hud-top-bar {
        top: 8px;
        bottom: 8px;
        left: 8px;
        right: 8px;
        flex-direction: column;
        justify-content: space-between;
        align-items: stretch;
        gap: 6px;
    }
    .hud-cam-group {
        flex: 0 0 auto;
        align-self: flex-start;
        max-width: 100%;
        padding: 4px 7px;
        gap: 5px;
    }
    .hud-util-group {
        align-self: flex-end;
        max-width: 100%;
        padding: 4px 7px;
        gap: 5px;
    }
    .hud-btn {
        font-size: 0.7rem;
        padding: 4px 9px;
    }
    .player-inspector-float {
        top: 52px;
        left: 8px;
        width: min(240px, calc(100% - 16px));
        padding: 10px 12px;
    }
    .hud-bottom-scorebug {
        grid-template-columns: 1fr 1.25fr;
        padding: 8px;
        gap: 8px;
    }
    .hud-bottom-scorebug .scorebug-balls-panel {
        grid-column: 1 / -1;
    }
    .scorebug-panel {
        padding: 9px 11px;
        border-radius: 13px;
    }
    .scorebug-digits {
        font-size: 1.6rem;
    }
    .hud-player-row {
        font-size: 0.76rem;
        padding: 3px 5px;
    }
}

/* Portrait Phones */
@media (max-width: 575px) {
    .stage-viewport {
        height: clamp(265px, 41vh, 320px);
    }
    .hud-bottom-scorebug {
        grid-template-columns: 1fr;
        gap: 7px;
    }
    .scorebug-main {
        padding: 9px 12px;
    }
    .scorebug-main-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .scorebug-main-bottom {
        display: flex;
        justify-content: space-between;
        align-items: baseline;
        gap: 8px;
        flex-wrap: wrap;
        margin-top: 2px;
    }
    .toolbar-group-box {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 6px;
        width: 100%;
    }
    .toolbar-btn-wrap {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        width: 100%;
    }
    .toolbar-field-group {
        width: 100%;
        display: flex;
    }
    .toolbar-field-group .btn {
        flex: 1 1 0;
        padding-left: 6px;
        padding-right: 6px;
        font-size: 0.76rem;
    }
}

/* Phone Landscape */
@media (max-width: 950px) and (max-height: 500px) {
    .stage-viewport {
        height: clamp(230px, 66vh, 320px);
    }
}
</style>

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
                    <button class="hud-btn" onclick="switchCamera('top', this)">Top Radar</button>
                    <button class="hud-btn" onclick="switchCamera('free', this)">Free Orbit</button>
                </div>

                <div class="hud-pill-group hud-util-group">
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
                <span class="custom-stat-label me-1"><i class="fas fa-bolt text-warning me-1"></i>3D Replay / Shot Preview:</span>
                <div class="toolbar-btn-wrap d-flex flex-wrap align-items-center gap-2">
                    <button class="btn btn-sm btn-outline-light rounded-pill px-3" onclick="replayLastBall()">
                        <i class="fas fa-rotate-right me-1"></i>Replay Ball
                    </button>
                    <button class="btn btn-sm btn-outline-info rounded-pill px-3" onclick="replayLastSix()">
                        <i class="fas fa-film me-1"></i>Last 6 Reel
                    </button>
                    <button class="btn btn-sm btn-outline-secondary rounded-pill" onclick="previewShot(0, false)">Dot</button>
                    <button class="btn btn-sm btn-outline-info rounded-pill" onclick="previewShot(1, false)">1 Run</button>
                    <button class="btn btn-sm btn-outline-info rounded-pill" onclick="previewShot(2, false)">2 Runs</button>
                    <button class="btn btn-sm btn-outline-info rounded-pill" onclick="previewShot(3, false)">3 Runs</button>
                    <button class="btn btn-sm btn-outline-warning rounded-pill fw-bold" onclick="previewShot(4, false)">FOUR</button>
                    <button class="btn btn-sm btn-outline-danger rounded-pill fw-bold" onclick="previewShot(6, false)">SIX!</button>
                    <button class="btn btn-sm btn-outline-warning rounded-pill fw-bold" onclick="previewShot(6, false, 'no_ball')">NB+6 (7)</button>
                    <button class="btn btn-sm btn-outline-secondary rounded-pill" onclick="previewShot(0, false, 'wide')">Wide</button>
                    <button class="btn btn-sm btn-danger rounded-pill fw-bold" onclick="previewShot(0, true)">WICKET</button>
                </div>
            </div>

            <div class="toolbar-group-box d-flex flex-sm-row flex-wrap align-items-sm-center gap-2">
                <span class="custom-stat-label me-1"><i class="fas fa-chess-board text-info me-1"></i>Field Placement:</span>
                <div class="btn-group btn-group-sm toolbar-field-group" role="group">
                    <button class="btn btn-outline-success active" onclick="setPreviewField('normal', this)">Normal</button>
                    <button class="btn btn-outline-success" onclick="setPreviewField('powerplay', this)">Powerplay</button>
                    <button class="btn btn-outline-success" onclick="setPreviewField('defensive', this)">Defensive</button>
                    <button class="btn btn-outline-success" onclick="setPreviewField('attacking', this)">Attacking</button>
                </div>
            </div>
        </div>
    </div>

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
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right Column: 2D Ground Tactical Radar & Lineups -->
        <div class="col-12 col-xl-4">
            <div class="row g-3">
                <!-- Live Fan Reactions & Winner Poll -->
                <?php if (!$isDemoMode && $match_id > 0): ?>
                <div class="col-12 col-md-6 col-xl-12">
                    <div class="card glass-card p-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold mb-0 text-white"><i class="fas fa-fire text-warning me-1"></i> Fan Zone</h6>
                            <div class="d-flex gap-1">
                                <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="CPFanBar.react(<?= $match_id ?>, 'four')">4️⃣</button>
                                <button type="button" class="btn btn-sm btn-outline-success py-0 px-2" onclick="CPFanBar.react(<?= $match_id ?>, 'six')">6️⃣</button>
                                <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="CPFanBar.react(<?= $match_id ?>, 'wicket')">💥</button>
                                <button type="button" class="btn btn-sm btn-outline-warning py-0 px-2" onclick="CPFanBar.react(<?= $match_id ?>, 'fire')">🔥</button>
                                <button type="button" class="btn btn-sm btn-outline-light py-0 px-2" onclick="CPFanBar.react(<?= $match_id ?>, 'clap')">👏</button>
                            </div>
                        </div>
                        <div class="small cp-muted mb-2">Who wins this match?</div>
                        <div class="d-flex gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-success flex-fill" onclick="CPFanBar.vote(<?= $match_id ?>, 'team_a')">Team A</button>
                            <button type="button" class="btn btn-sm btn-outline-info flex-fill" onclick="CPFanBar.vote(<?= $match_id ?>, 'team_b')">Team B</button>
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
        { display: '1', runs: 1, is_wicket: false, strike: 'Rohan Verma', bowler: 'Vikram Patel' },
        { display: '6', runs: 6, is_wicket: false, strike: 'Aarav Sharma', bowler: 'Vikram Patel' },
        { display: '0', runs: 0, is_wicket: false, strike: 'Aarav Sharma', bowler: 'Vikram Patel' },
        { display: 'W', runs: 0, is_wicket: true, strike: 'Kabir Mehta', bowler: 'Vikram Patel' },
        { display: '2', runs: 2, is_wicket: false, strike: 'Aarav Sharma', bowler: 'Vikram Patel' },
        { display: '4', runs: 4, is_wicket: false, strike: 'Aarav Sharma', bowler: 'Vikram Patel' }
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
    }

    setupRadarClick();

    if (isDemoMode) {
        applyMatchData(demoState);
        // Play an opening showcase shot shortly after load
        setTimeout(() => {
            if (field3d) previewShot(6, false);
        }, 1200);
        return;
    }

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
        const osc = cpAudioCtx.createOscillator();
        const gain = cpAudioCtx.createGain();
        osc.connect(gain);
        gain.connect(cpAudioCtx.destination);
        const now = cpAudioCtx.currentTime;
        if (kind === 'wicket') {
            osc.type = 'sawtooth';
            osc.frequency.setValueAtTime(220, now);
            osc.frequency.exponentialRampToValueAtTime(80, now + 0.45);
            gain.gain.setValueAtTime(0.18, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.5);
            osc.start(now); osc.stop(now + 0.5);
        } else if (kind === 'six') {
            osc.type = 'triangle';
            osc.frequency.setValueAtTime(523, now);
            osc.frequency.exponentialRampToValueAtTime(880, now + 0.25);
            gain.gain.setValueAtTime(0.15, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.4);
            osc.start(now); osc.stop(now + 0.4);
        } else if (kind === 'four') {
            osc.type = 'sine';
            osc.frequency.setValueAtTime(440, now);
            osc.frequency.exponentialRampToValueAtTime(660, now + 0.2);
            gain.gain.setValueAtTime(0.12, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.3);
            osc.start(now); osc.stop(now + 0.3);
        } else {
            osc.type = 'sine';
            osc.frequency.setValueAtTime(620, now);
            gain.gain.setValueAtTime(0.05, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.08);
            osc.start(now); osc.stop(now + 0.08);
        }
    } catch (e) {}
}

function initScoreboardRefresh() {
    refreshScoreboard();
    // Use SSE live stream when available; keep light 6s safety fallback poll
    if (window.EventSource && !isDemoMode && matchId > 0) {
        try {
            const es = new EventSource(`api/match_stream.php?match_id=${matchId}&innings=${innings}`);
            es.addEventListener('update', () => refreshScoreboard());
        } catch (e) {}
    }
    setInterval(refreshScoreboard, 6000);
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

    const isFreeHit = data.last_ball_details && data.last_ball_details.extra_type === 'no_ball';
    document.getElementById('freeHitBadge').style.display = isFreeHit ? 'inline-block' : 'none';

    if (field3d) {
        field3d.updateState(data);
        drawGroundRadar(presetVal);
    }

    if (data.last_ball_details && data.last_ball_details.id !== lastRecordedBallId) {
        const isNewBall = (lastRecordedBallId !== null);
        lastRecordedBallId = data.last_ball_details.id;
        if (isNewBall) {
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
        text = commentaries.wicket[Math.floor(Math.random() * commentaries.wicket.length)];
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

function replayLastBall() {
    if (!field3d) return;
    const ball = latestData?.last_ball_details || { id: Date.now(), runs: 4, extra_type: 'none', total_runs: 4, is_wicket: false, wicket_type: 'none' };
    field3d.triggerLiveBallSequence(ball);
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
    if (!field3d) return;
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
            strike: demoState.next_striker.name,
            bowler: demoState.bowler.name
        });
        demoState.last_ball_details = simBall;
        field3d.lastBallId = simBall.id;
        applyMatchData(demoState);
        triggerCommentaryLog(simBall, demoState.next_striker, demoState.bowler);
    }
}

function setPreviewField(preset, btn) {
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
<?php require_once __DIR__ . '/footer.php'; ?>
