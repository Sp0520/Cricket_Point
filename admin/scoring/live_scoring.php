<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../access.php';
require_once __DIR__ . '/../../database/cricket_db.php';

require_admin_or_organizer();

$pdo = db();
$match_id = (int)($_GET['match_id'] ?? 0);
$innings = (int)($_GET['innings'] ?? 1);

if ($match_id <= 0) {
    header("Location: setup.php");
    exit;
}

$match = get_match_details($match_id);
if (!$match) {
    die("Match not found");
}
if (!can_access_match_row($match)) {
    http_response_code(403);
    die("Access Denied: You do not own this match.");
}

$battingTeamId = (int)$match['batting_team_id'];
$bowlingTeamId = (int)$match['bowling_team_id'];

if (!$battingTeamId || !$bowlingTeamId) {
    header("Location: setup.php?match_id={$match_id}");
    exit;
}

$battingPlayers = get_team_players($battingTeamId);
$bowlingPlayers = get_team_players($bowlingTeamId);
$score = get_match_score($match_id, $innings);

require_once __DIR__ . '/../../header.php';
?>

<div class="container-fluid p-2 p-md-3">
    <div class="row g-2 g-md-3">
        <!-- Left Column: Scoreboard -->
        <div class="col-12 col-lg-4">
            <div class="cp-card p-3 mb-3">
                <h4 class="fw-bold mb-3">
                    <i class="fas fa-tachometer-alt"></i> Live Scoreboard
                </h4>

                <div id="scoreboard" class="scoreboard-display">
                    <div class="score-main mb-3">
                        <div class="team-score">
                            <h2 id="totalRuns" class="fw-bold">0</h2>
                            <p class="small cp-muted" id="gameStatus">Setup...</p>
                        </div>
                        <div class="score-details">
                            <div class="stat-item">
                                <span class="label">Wickets</span>
                                <span id="wickets" class="value fw-bold">0</span>
                            </div>
                            <div class="stat-item">
                                <span class="label">Overs</span>
                                <span id="overs" class="value fw-bold">0.0</span>
                            </div>
                            <div class="stat-item">
                                <span class="label">Run Rate</span>
                                <span id="runRate" class="value fw-bold">0.00</span>
                            </div>
                        </div>
                    </div>

                    <!-- Batsmen Info -->
                    <div class="batsmen-info mb-3">
                        <div class="batsman">
                            <strong>Striker</strong>
                            <p id="strikerInfo" class="small">-</p>
                        </div>
                        <div class="batsman">
                            <strong>Non-Striker</strong>
                            <p id="nonStrikerInfo" class="small">-</p>
                        </div>
                    </div>

                    <!-- Bowler Info -->
                    <div class="bowler-info mb-3">
                        <strong>Bowler</strong>
                        <p id="bowlerInfo" class="small">-</p>
                    </div>

                    <!-- Last 6 Balls -->
                    <div class="last-balls">
                        <strong class="d-block mb-2">Last 6 Balls</strong>
                        <div id="ballTimeline" class="ball-timeline">
                            <span class="ball-dot">-</span>
                            <span class="ball-dot">-</span>
                            <span class="ball-dot">-</span>
                            <span class="ball-dot">-</span>
                            <span class="ball-dot">-</span>
                            <span class="ball-dot">-</span>
                        </div>
                    </div>
                </div>

                <hr class="my-3">

                <!-- Controls -->
                <div class="controls">
                    <button class="btn btn-sm btn-info w-100 mb-2" onclick="refreshScoreboard()">
                        <i class="fas fa-sync"></i> Refresh
                    </button>
                    <a href="setup.php?match_id=<?= $match_id ?>" class="btn btn-sm btn-warning w-100 mb-2">
                        <i class="fas fa-cog"></i> Configure
                    </a>
                    <a href="../../live_score_board.php" class="btn btn-sm btn-secondary w-100 mb-2">
                        <i class="fas fa-eye"></i> View Scoreboard
                    </a>
                    <a href="../../ball_editor.php?match_id=<?= $match_id ?>&innings=<?= $innings ?>" class="btn btn-sm btn-outline-warning w-100 mb-2">
                        <i class="fas fa-edit"></i> Edit Past Balls / DLS
                    </a>
                    <a href="../../wagon_wheel.php?match_id=<?= $match_id ?>&innings=<?= $innings ?>" class="btn btn-sm btn-outline-success w-100">
                        <i class="fas fa-crosshairs"></i> View Wagon Wheel
                    </a>
                    <div id="syncStatusBadge" class="mt-2 small text-center py-1 rounded bg-success bg-opacity-10 text-success border border-success border-opacity-25">
                        <i class="fas fa-wifi me-1"></i> Online · Ready
                    </div>
                    <div class="small cp-muted text-center mt-2">
                        Shortcuts: <code>0-6</code> runs · <code>W</code> wicket · <code>U</code> undo
                    </div>
                </div>
            </div>
        </div>

        <!-- Center Column: Ball Entry -->
        <div class="col-12 col-lg-4">
            <div class="cp-card p-3 mb-3">
                <h4 class="fw-bold mb-3">
                    <i class="fas fa-cricket"></i> Ball Entry
                </h4>

                <!-- Player Selection -->
                <div class="mb-3">
                    <label class="form-label small">Striker</label>
                    <select id="striker" class="form-select form-select-sm">
                        <option value="">-- Select --</option>
                        <?php foreach ($battingPlayers as $p): ?>
                            <option value="<?= $p['id'] ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label small">Non-Striker</label>
                    <select id="nonStriker" class="form-select form-select-sm">
                        <option value="">-- Select --</option>
                        <?php foreach ($battingPlayers as $p): ?>
                            <option value="<?= $p['id'] ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label small">Bowler</label>
                    <select id="bowler" class="form-select form-select-sm">
                        <option value="">-- Select --</option>
                        <?php foreach ($bowlingPlayers as $p): ?>
                            <option value="<?= $p['id'] ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <hr class="my-3">

                <!-- Optional One-Tap Wagon Wheel & Pitch Map Pad -->
                <div class="mb-3 p-2 rounded border border-secondary bg-dark bg-opacity-50">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="small fw-semibold text-success"><i class="fas fa-crosshairs me-1"></i>Tap Shot & Pitch (Optional)</span>
                        <button type="button" class="btn btn-link btn-sm text-secondary p-0 text-decoration-none" onclick="clearSpatialPad()">Clear</button>
                    </div>
                    <div class="d-flex justify-content-around align-items-center gap-2">
                        <div class="text-center">
                            <canvas id="scorerWagonPad" width="110" height="110" style="border-radius:50%;cursor:crosshair;border:1px solid rgba(255,255,255,0.2);"></canvas>
                            <div id="wagonCoordLabel" class="small cp-muted" style="font-size:10px;">Shot: none</div>
                        </div>
                        <div class="text-center">
                            <canvas id="scorerPitchPad" width="84" height="110" style="border-radius:8px;cursor:crosshair;border:1px solid rgba(255,255,255,0.2);"></canvas>
                            <div id="pitchCoordLabel" class="small cp-muted" style="font-size:10px;">Pitch: none</div>
                        </div>
                    </div>
                    <input type="text" id="ballCommentary" class="form-control form-control-sm mt-2" maxlength="255" placeholder="Optional commentary note...">
                </div>

                <!-- Scoring Buttons -->
                <div class="scoring-buttons mb-3">
                    <div class="button-group mb-2">
                        <button onclick="recordBall(0)" class="btn btn-outline-secondary btn-sm flex-fill">0</button>
                        <button onclick="recordBall(1)" class="btn btn-outline-secondary btn-sm flex-fill">1</button>
                        <button onclick="recordBall(2)" class="btn btn-outline-secondary btn-sm flex-fill">2</button>
                        <button onclick="recordBall(3)" class="btn btn-outline-secondary btn-sm flex-fill">3</button>
                    </div>
                    <div class="button-group mb-2">
                        <button onclick="recordBall(4)" class="btn btn-outline-warning btn-sm flex-fill fw-bold">4</button>
                        <button onclick="recordBall(6)" class="btn btn-outline-danger btn-sm flex-fill fw-bold">6</button>
                        <button onclick="recordBall(0, 'wide')" class="btn btn-outline-info btn-sm flex-fill">Wide</button>
                        <button onclick="recordBall(0, 'no_ball')" class="btn btn-outline-info btn-sm flex-fill">No Ball</button>
                    </div>
                    <div class="button-group mb-2">
                        <button onclick="recordBall(0, 'bye')" class="btn btn-outline-info btn-sm flex-fill">Bye</button>
                        <button onclick="recordBall(0, 'leg_bye')" class="btn btn-outline-info btn-sm flex-fill">Leg Bye</button>
                        <button onclick="recordWicket()" class="btn btn-outline-danger btn-sm flex-fill fw-bold">Wicket</button>
                    </div>
                    <div class="button-group">
                        <button onclick="undoLastBall()" class="btn btn-warning btn-sm flex-fill">
                            <i class="fas fa-undo"></i> Undo
                        </button>
                        <button onclick="endOver()" class="btn btn-info btn-sm flex-fill">
                            <i class="fas fa-forward"></i> End Over
                        </button>
                    </div>
                </div>

                <div class="button-group">
                    <button onclick="endInnings()" class="btn btn-danger btn-sm w-100 mb-2">
                        <i class="fas fa-stop"></i> End Innings
                    </button>
                </div>

                <div id="ballMessage" class="alert alert-info small d-none" role="alert"></div>
                <div id="ballError" class="alert alert-danger small d-none" role="alert"></div>
            </div>

            <!-- Field Setup Card -->
            <div class="cp-card p-3 mb-3">
                <h4 class="fw-bold mb-3">
                    <i class="fas fa-users-cog"></i> Live Field Setup
                </h4>
                <div class="mb-3">
                    <label class="form-label small d-block">Current Fielder Preset</label>
                    <div class="btn-group w-100" role="group">
                        <input type="radio" class="btn-check" name="fieldSetup" id="setupNormal" value="normal" checked autocomplete="off" onchange="changeFieldSetup('normal')">
                        <label class="btn btn-outline-success btn-sm px-1" for="setupNormal">Normal</label>

                        <input type="radio" class="btn-check" name="fieldSetup" id="setupPowerplay" value="powerplay" autocomplete="off" onchange="changeFieldSetup('powerplay')">
                        <label class="btn btn-outline-success btn-sm px-1" for="setupPowerplay">P-play</label>

                        <input type="radio" class="btn-check" name="fieldSetup" id="setupDefensive" value="defensive" autocomplete="off" onchange="changeFieldSetup('defensive')">
                        <label class="btn btn-outline-success btn-sm px-1" for="setupDefensive">Defend</label>

                        <input type="radio" class="btn-check" name="fieldSetup" id="setupAttacking" value="attacking" autocomplete="off" onchange="changeFieldSetup('attacking')">
                        <label class="btn btn-outline-success btn-sm px-1" for="setupAttacking">Attack</label>

                        <input type="radio" class="btn-check" name="fieldSetup" id="setupCustom" value="custom" autocomplete="off" onchange="changeFieldSetup('custom')">
                        <label class="btn btn-outline-success btn-sm px-1" for="setupCustom">Custom</label>
                    </div>
                </div>
                <!-- 3D Mini Preview -->
                <div class="field-preview-container position-relative rounded bg-dark border border-secondary" style="height: 250px; overflow: hidden; background-color: #05070a !important;">
                    <div id="fieldPreview3d" style="width: 100%; height: 100%;"></div>
                    <div class="position-absolute top-0 start-0 m-2 p-1 bg-dark bg-opacity-75 rounded text-white small" style="pointer-events: none; font-size: 0.75rem;">
                        Field Preview (3D View)
                    </div>
                </div>
            </div>
        </div>

        <!-- Right Column: Stats -->
        <div class="col-12 col-lg-4">
            <div class="cp-card p-3 mb-3">
                <h4 class="fw-bold mb-3">
                    <i class="fas fa-chart-bar"></i> Recent Activity
                </h4>
                <div id="activityLog" class="activity-log" style="height: 500px; overflow-y: auto; font-size: 0.85rem;">
                    <p class="cp-muted small">Waiting for first ball...</p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Wicket Modal -->
<div class="modal fade" id="wicketModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Record Wicket</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Wicket Type</label>
                    <div class="d-flex flex-wrap gap-1 mb-2" id="wicketQuickBtns">
                        <button type="button" class="btn btn-sm btn-outline-danger wkt-quick-btn" data-type="caught">Caught Out</button>
                        <button type="button" class="btn btn-sm btn-outline-danger wkt-quick-btn" data-type="run_out">Run Out</button>
                        <button type="button" class="btn btn-sm btn-outline-danger wkt-quick-btn" data-type="stumped">Stumped Out</button>
                        <button type="button" class="btn btn-sm btn-outline-danger wkt-quick-btn" data-type="lbw">LBW Out</button>
                        <button type="button" class="btn btn-sm btn-outline-danger wkt-quick-btn" data-type="bowled">Bowled</button>
                        <button type="button" class="btn btn-sm btn-outline-danger wkt-quick-btn" data-type="hit_wicket">Hit Wicket</button>
                    </div>
                    <select id="wicketType" class="form-select">
                        <option value="bowled">Bowled</option>
                        <option value="caught">Caught Out</option>
                        <option value="lbw">LBW Out</option>
                        <option value="run_out">Run Out</option>
                        <option value="stumped">Stumped Out</option>
                        <option value="hit_wicket">Hit Wicket</option>
                    </select>
                </div>
                <div class="mb-3" id="outPlayerDiv" style="display:none;">
                    <label class="form-label" id="outPlayerLabel">Which Player Got Out?</label>
                    <select id="outPlayerSelect" class="form-select"></select>
                </div>
                <div class="mb-3" id="fielderDiv" style="display:none;">
                    <label class="form-label" id="fielderLabel">Fielder</label>
                    <select id="fielder" class="form-select">
                        <option value="0">-- Select --</option>
                        <?php foreach ($bowlingPlayers as $p): ?>
                            <option value="<?= $p['id'] ?>"><?= h($p['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Extra Runs (if any)</label>
                    <input type="number" id="wicketExtraRuns" class="form-control" value="0" min="0">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" onclick="submitWicket()">Record Wicket</button>
            </div>
        </div>
    </div>
</div>

<style>
.scoreboard-display {
    background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
    padding: 1rem;
    border-radius: 0.5rem;
}

.score-main {
    display: flex;
    gap: 1rem;
    margin-bottom: 1rem;
}

.team-score h2 {
    font-size: 2.5rem;
    color: #28a745;
}

.score-details {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    flex: 1;
}

.stat-item {
    display: flex;
    justify-content: space-between;
    font-size: 0.9rem;
}

.stat-item .label {
    color: #666;
}

.stat-item .value {
    color: #28a745;
}

.batsmen-info,
.bowler-info {
    background: white;
    padding: 0.75rem;
    border-radius: 0.375rem;
    border-left: 4px solid #0d6efd;
}

.batsman {
    margin-bottom: 0.5rem;
}

.batsman:last-child {
    margin-bottom: 0;
}

.scoring-buttons .button-group {
    display: flex;
    gap: 0.5rem;
}

.scoring-buttons .btn {
    flex: 1 !important;
    padding: 0.75rem 0.5rem !important;
    font-size: 0.9rem !important;
    font-weight: 600;
    border-radius: 0.375rem;
}

.last-balls .ball-timeline {
    display: flex;
    gap: 0.5rem;
    justify-content: space-around;
}

.ball-dot {
    width: 2rem;
    height: 2rem;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: #f0f0f0;
    font-weight: bold;
    font-size: 0.85rem;
}

.ball-dot.runs-0 { background: #dee2e6; }
.ball-dot.runs-1,
.ball-dot.runs-3 { background: #cfe2ff; color: #084298; }
.ball-dot.runs-2 { background: #cff4fc; color: #055160; }
.ball-dot.runs-4 { background: #fff3cd; color: #664d03; }
.ball-dot.runs-6 { background: #f8d7da; color: #7d2e2e; }
.ball-dot.wicket { background: #842029; color: white; }
.ball-dot.wide,
.ball-dot.no-ball { background: #d1e7dd; color: #0f5132; }

.activity-log {
    background: white;
    border: 1px solid #dee2e6;
    border-radius: 0.375rem;
    padding: 0.75rem;
}

.activity-log .log-item {
    padding: 0.5rem 0;
    border-bottom: 1px solid #f0f0f0;
}

.activity-log .log-item:last-child {
    border-bottom: none;
}

@media (max-width: 768px) {
    .scoring-buttons .btn {
        padding: 0.5rem 0.25rem !important;
        font-size: 0.8rem !important;
    }

    .team-score h2 {
        font-size: 2rem;
    }
}
</style>

<script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/three@0.128.0/examples/js/controls/OrbitControls.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.2/gsap.min.js"></script>
<script src="<?= h(url_for('js/cricket_field.js')) ?>?v=<?= @filemtime(__DIR__ . '/../../js/cricket_field.js') ?: '2' ?>"></script>

<script>
const matchId = <?= $match_id ?>;
const innings = <?= $innings ?>;
let wicketModal;
let field3d;

document.addEventListener('DOMContentLoaded', function() {
    wicketModal = new bootstrap.Modal(document.getElementById('wicketModal'));
    
    try {
        field3d = new CricketField3D('fieldPreview3d', { isInteractive: true, isMini: true });
    } catch(e) {
        console.error("Three.js Init failed:", e);
    }
    
    refreshScoreboard();
    setInterval(refreshScoreboard, 2000); // Refresh every 2 seconds

    // Show out-player & fielder inputs based on wicket type
    const syncWicketModalFields = (wType) => {
        const fielderDiv = document.getElementById('fielderDiv');
        const fielderLabel = document.getElementById('fielderLabel');
        const outPlayerDiv = document.getElementById('outPlayerDiv');
        const outPlayerLabel = document.getElementById('outPlayerLabel');
        const outPlayerSelect = document.getElementById('outPlayerSelect');

        document.querySelectorAll('.wkt-quick-btn').forEach(b => {
            const active = b.dataset.type === wType;
            b.classList.toggle('btn-danger', active);
            b.classList.toggle('btn-outline-danger', !active);
        });

        const fielderRequired = ['caught', 'stumped', 'run_out'].includes(wType);
        fielderDiv.style.display = fielderRequired ? 'block' : 'none';
        if (fielderLabel) {
            fielderLabel.textContent = wType === 'caught'
                ? 'Caught By (Fielder)'
                : (wType === 'run_out' ? 'Run Out By (Fielder)' : (wType === 'stumped' ? 'Stumped By (Keeper / Fielder)' : 'Fielder'));
        }

        const showOutPlayer = ['run_out', 'caught'].includes(wType);
        if (outPlayerDiv && outPlayerSelect) {
            outPlayerDiv.style.display = showOutPlayer ? 'block' : 'none';
            if (showOutPlayer) {
                if (outPlayerLabel) {
                    outPlayerLabel.textContent = wType === 'run_out' ? 'Which Player Got Run Out?' : 'Which Player Got Caught Out?';
                }
                const sSel = document.getElementById('striker');
                const nsSel = document.getElementById('nonStriker');
                const opts = [];
                if (sSel && sSel.value) {
                    opts.push(`<option value="${sSel.value}">${sSel.options[sSel.selectedIndex].text} (Striker)</option>`);
                }
                if (nsSel && nsSel.value && nsSel.value !== (sSel ? sSel.value : '')) {
                    opts.push(`<option value="${nsSel.value}">${nsSel.options[nsSel.selectedIndex].text} (Non-Striker)</option>`);
                }
                outPlayerSelect.innerHTML = opts.join('');
            }
        }
    };

    document.getElementById('wicketType').addEventListener('change', function() {
        syncWicketModalFields(this.value);
    });
    document.querySelectorAll('.wkt-quick-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            const sel = document.getElementById('wicketType');
            sel.value = this.dataset.type;
            syncWicketModalFields(this.dataset.type);
        });
    });
    window.syncWicketModalFields = syncWicketModalFields;

    // Update online/offline sync badge
    const updateSyncBadge = (pending, online) => {
        const badge = document.getElementById('syncStatusBadge');
        if (!badge) return;
        if (!online) {
            badge.className = 'mt-2 small text-center py-1 rounded bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25';
            badge.innerHTML = `<i class="fas fa-plane me-1"></i> Offline · ${pending} queued`;
        } else if (pending > 0) {
            badge.className = 'mt-2 small text-center py-1 rounded bg-info bg-opacity-10 text-info border border-info border-opacity-25';
            badge.innerHTML = `<i class="fas fa-sync fa-spin me-1"></i> Syncing ${pending} ball(s)...`;
        } else {
            badge.className = 'mt-2 small text-center py-1 rounded bg-success bg-opacity-10 text-success border border-success border-opacity-25';
            badge.innerHTML = '<i class="fas fa-wifi me-1"></i> Online · Synced';
        }
    };
    window.addEventListener('cp-queue-change', (e) => updateSyncBadge(e.detail.pending, e.detail.online));
    window.addEventListener('cp-queue-synced', (e) => {
        showMessage(`Synced ${e.detail.synced} queued ball(s)!`);
        updateSyncBadge(e.detail.remaining, navigator.onLine);
        refreshScoreboard();
    });
    if (window.CPOfflineQueue) {
        updateSyncBadge(window.CPOfflineQueue.pendingCount(), navigator.onLine);
        window.CPOfflineQueue.flush(window.CP_CSRF_TOKEN || '');
    }

    // Fast scorer keyboard shortcuts (ignored when typing in inputs/selects)
    document.addEventListener('keydown', (e) => {
        const tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
        if (['input', 'select', 'textarea'].includes(tag) || e.ctrlKey || e.metaKey || e.altKey) return;
        if (['0', '1', '2', '3', '4', '6'].includes(e.key)) {
            recordBall(parseInt(e.key, 10));
        } else if (e.key.toLowerCase() === 'w') {
            recordWicket();
        } else if (e.key.toLowerCase() === 'u') {
            undoLastBall();
        } else if (e.key.toLowerCase() === 'r') {
            refreshScoreboard();
        }
    });
});

let selectedShotAngle = null;
let selectedShotDistance = null;
let selectedPitchX = null;
let selectedPitchY = null;

function drawScorerPads() {
    const wc = document.getElementById('scorerWagonPad');
    if (wc) {
        const ctx = wc.getContext('2d');
        const cx = wc.width / 2, cy = wc.height / 2, r = wc.width * 0.48;
        ctx.clearRect(0, 0, wc.width, wc.height);
        ctx.fillStyle = '#114429';
        ctx.beginPath(); ctx.arc(cx, cy, r, 0, Math.PI * 2); ctx.fill();
        ctx.strokeStyle = 'rgba(255,255,255,0.45)';
        ctx.lineWidth = 1.5;
        ctx.beginPath(); ctx.arc(cx, cy, r - 3, 0, Math.PI * 2); ctx.stroke();
        ctx.setLineDash([3, 3]);
        ctx.beginPath(); ctx.arc(cx, cy, r * 0.5, 0, Math.PI * 2); ctx.stroke();
        ctx.setLineDash([]);
        ctx.fillStyle = '#c8a97e';
        ctx.fillRect(cx - 3, cy - 10, 6, 20);
        if (selectedShotAngle !== null && selectedShotDistance !== null) {
            const rad = (selectedShotAngle - 90) * Math.PI / 180;
            const d = (selectedShotDistance / 100) * (r - 4);
            const tx = cx + Math.cos(rad) * d;
            const ty = cy + Math.sin(rad) * d;
            ctx.strokeStyle = '#facc15';
            ctx.lineWidth = 2.5;
            ctx.beginPath(); ctx.moveTo(cx, cy); ctx.lineTo(tx, ty); ctx.stroke();
            ctx.fillStyle = '#facc15';
            ctx.beginPath(); ctx.arc(tx, ty, 4, 0, Math.PI * 2); ctx.fill();
        }
    }
    const pc = document.getElementById('scorerPitchPad');
    if (pc) {
        const ctx = pc.getContext('2d');
        ctx.clearRect(0, 0, pc.width, pc.height);
        ctx.fillStyle = '#0e331f';
        ctx.fillRect(0, 0, pc.width, pc.height);
        ctx.fillStyle = '#c8a97e';
        ctx.fillRect(pc.width * 0.18, 6, pc.width * 0.64, pc.height - 12);
        ctx.strokeStyle = 'rgba(255,255,255,0.6)';
        ctx.lineWidth = 1;
        ctx.beginPath(); ctx.moveTo(pc.width * 0.18, 18); ctx.lineTo(pc.width * 0.82, 18); ctx.stroke();
        ctx.beginPath(); ctx.moveTo(pc.width * 0.18, pc.height - 18); ctx.lineTo(pc.width * 0.82, pc.height - 18); ctx.stroke();
        if (selectedPitchX !== null && selectedPitchY !== null) {
            const px = pc.width * 0.18 + (selectedPitchX / 100) * (pc.width * 0.64);
            const py = 6 + (selectedPitchY / 100) * (pc.height - 12);
            ctx.fillStyle = '#38bdf8';
            ctx.beginPath(); ctx.arc(px, py, 5, 0, Math.PI * 2); ctx.fill();
            ctx.strokeStyle = '#0b1114'; ctx.lineWidth = 1.5; ctx.stroke();
        }
    }
}

function clearSpatialPad() {
    selectedShotAngle = null;
    selectedShotDistance = null;
    selectedPitchX = null;
    selectedPitchY = null;
    const wl = document.getElementById('wagonCoordLabel');
    const pl = document.getElementById('pitchCoordLabel');
    if (wl) wl.textContent = 'Shot: none';
    if (pl) pl.textContent = 'Pitch: none';
    drawScorerPads();
}

document.addEventListener('DOMContentLoaded', () => {
    const wc = document.getElementById('scorerWagonPad');
    if (wc) {
        wc.addEventListener('click', (e) => {
            const rect = wc.getBoundingClientRect();
            const x = (e.clientX - rect.left) * (wc.width / rect.width);
            const y = (e.clientY - rect.top) * (wc.height / rect.height);
            const cx = wc.width / 2, cy = wc.height / 2, r = wc.width * 0.48 - 4;
            const dx = x - cx, dy = y - cy;
            const angle = ((Math.atan2(dy, dx) * 180 / Math.PI) + 90 + 360) % 360;
            const dist = Math.min(100, Math.round((Math.sqrt(dx * dx + dy * dy) / r) * 100));
            selectedShotAngle = Math.round(angle * 10) / 10;
            selectedShotDistance = dist;
            const wl = document.getElementById('wagonCoordLabel');
            if (wl) wl.textContent = `${selectedShotAngle}° · ${dist}%`;
            drawScorerPads();
        });
    }
    const pc = document.getElementById('scorerPitchPad');
    if (pc) {
        pc.addEventListener('click', (e) => {
            const rect = pc.getBoundingClientRect();
            const x = (e.clientX - rect.left) * (pc.width / rect.width);
            const y = (e.clientY - rect.top) * (pc.height / rect.height);
            const px = Math.min(100, Math.max(0, Math.round(((x - pc.width * 0.18) / (pc.width * 0.64)) * 100)));
            const py = Math.min(100, Math.max(0, Math.round(((y - 6) / (pc.height - 12)) * 100)));
            selectedPitchX = px;
            selectedPitchY = py;
            const pl = document.getElementById('pitchCoordLabel');
            if (pl) pl.textContent = `x:${px} y:${py}`;
            drawScorerPads();
        });
    }
    drawScorerPads();
});

const CP_API_BASE = '../../api';

function postBallEntry(formData, onSuccess) {
    const token = window.CP_CSRF_TOKEN || '';
    const runner = window.CPOfflineQueue
        ? window.CPOfflineQueue.post(`${CP_API_BASE}/ball_entry.php`, formData, token)
        : fetch(`${CP_API_BASE}/ball_entry.php`, {
            method: 'POST',
            body: formData,
            headers: token ? { 'X-CSRF-Token': token } : {}
        }).then(r => r.json());

    runner
        .then(data => {
            if (data.success) {
                if (typeof onSuccess === 'function') onSuccess(data);
            } else {
                showError(data.error || 'Action failed');
            }
        })
        .catch(() => showError('Network error'));
}

function recordBall(runs, extraType = 'none') {
    const striker = document.getElementById('striker').value;
    const nonStriker = document.getElementById('nonStriker').value;
    const bowler = document.getElementById('bowler').value;

    if (!striker || !nonStriker || !bowler) {
        showError('Please select all players');
        return;
    }

    const formData = new FormData();
    formData.append('action', 'record_ball');
    formData.append('match_id', matchId);
    formData.append('innings', innings);
    formData.append('striker_id', striker);
    formData.append('non_striker_id', nonStriker);
    formData.append('bowler_id', bowler);
    formData.append('runs', runs);
    formData.append('extra_type', extraType);
    formData.append('extra_runs', extraType !== 'none' ? (runs || 1) : 0);
    if (selectedShotAngle !== null && selectedShotDistance !== null) {
        formData.append('shot_angle', selectedShotAngle);
        formData.append('shot_distance', selectedShotDistance);
    }
    if (selectedPitchX !== null && selectedPitchY !== null) {
        formData.append('pitch_x', selectedPitchX);
        formData.append('pitch_y', selectedPitchY);
    }
    const commEl = document.getElementById('ballCommentary');
    if (commEl && commEl.value.trim() !== '') {
        formData.append('commentary', commEl.value.trim());
    }

    postBallEntry(formData, (data) => {
        clearSpatialPad();
        if (commEl) commEl.value = '';
        showMessage(data.queued ? data.message : 'Ball recorded!');
        if (!data.queued) refreshScoreboard();
    });
}

function recordWicket() {
    if (window.syncWicketModalFields) {
        window.syncWicketModalFields(document.getElementById('wicketType').value);
    }
    wicketModal.show();
}

function submitWicket() {
    const striker = document.getElementById('striker').value;
    const nonStriker = document.getElementById('nonStriker').value;
    const bowler = document.getElementById('bowler').value;
    const wicketType = document.getElementById('wicketType').value;
    const fielder = document.getElementById('fielder').value || 0;
    const outPlayerEl = document.getElementById('outPlayerSelect');
    const outPlayerId = (['run_out', 'caught'].includes(wicketType) && outPlayerEl && outPlayerEl.value)
        ? outPlayerEl.value
        : striker;
    const extraRuns = parseInt(document.getElementById('wicketExtraRuns').value) || 0;

    if (!striker || !nonStriker || !bowler) {
        showError('Please select all players');
        return;
    }

    const formData = new FormData();
    formData.append('action', 'wicket_details');
    formData.append('match_id', matchId);
    formData.append('innings', innings);
    formData.append('striker_id', striker);
    formData.append('non_striker_id', nonStriker);
    formData.append('bowler_id', bowler);
    formData.append('wicket_type', wicketType);
    formData.append('out_player_id', outPlayerId);
    formData.append('fielder_id', fielder);
    formData.append('extra_runs', extraRuns);

    postBallEntry(formData, (data) => {
        wicketModal.hide();
        if (data && data.free_hit_not_out) {
            showMessage(data.message || 'FREE HIT! Not Out — batsman continues batting.');
        } else {
            showMessage(data.queued ? data.message : 'Wicket recorded!');
        }
        if (!data.queued) refreshScoreboard();
    });
}

function undoLastBall() {
    if (!confirm('Undo last ball?')) return;

    const formData = new FormData();
    formData.append('action', 'undo_last_ball');
    formData.append('match_id', matchId);
    formData.append('innings', innings);

    postBallEntry(formData, (data) => {
        showMessage(data.queued ? data.message : 'Ball undone!');
        if (!data.queued) refreshScoreboard();
    });
}

function endOver() {
    const formData = new FormData();
    formData.append('action', 'end_over');
    formData.append('match_id', matchId);
    formData.append('innings', innings);

    postBallEntry(formData, (data) => {
        showMessage(data.queued ? data.message : 'Over ended!');
        if (!data.queued) refreshScoreboard();
    });
}

function endInnings() {
    if (!confirm('End current innings?')) return;

    const formData = new FormData();
    formData.append('action', 'end_innings');
    formData.append('match_id', matchId);
    formData.append('innings', innings);

    postBallEntry(formData, () => {
        showMessage('Innings ended!');
        location.href = `setup.php?match_id=${matchId}&innings=2`;
    });
}

function refreshScoreboard() {
    fetch(`${CP_API_BASE}/match_state.php?match_id=${matchId}&innings=${innings}`)
        .then(r => r.json())
        .then(data => {
            if (data.error) {
                showError(data.error);
                return;
            }

            // Update score
            document.getElementById('totalRuns').textContent = data.score.total_runs;
            document.getElementById('wickets').textContent = data.score.wickets;
            document.getElementById('overs').textContent = data.score.overs;
            document.getElementById('runRate').textContent = data.score.run_rate.toFixed(2);

            // Update batsmen
            const striker = data.next_striker;
            const nonStriker = data.non_striker;
            if (striker && striker.id) {
                document.getElementById('strikerInfo').innerHTML = `<strong>${striker.name}</strong><br>${striker.runs}(${striker.balls})`;
            }
            if (nonStriker && nonStriker.id) {
                document.getElementById('nonStrikerInfo').innerHTML = `<strong>${nonStriker.name}</strong><br>${nonStriker.runs}(${nonStriker.balls})`;
            }

            // Update bowler
            const bowler = data.bowler;
            if (bowler && bowler.id) {
                document.getElementById('bowlerInfo').innerHTML = `<strong>${bowler.name}</strong><br>${bowler.overs} overs, ${bowler.wickets} wickets`;
            }

            // Update timeline
            const timeline = document.getElementById('ballTimeline');
            timeline.innerHTML = '';
            data.last_six_balls.forEach(ball => {
                const dot = document.createElement('span');
                dot.className = 'ball-dot';
                if (ball.is_wicket) {
                    dot.className += ' wicket';
                    dot.textContent = 'W';
                } else {
                    dot.className += ` runs-${ball.runs}`;
                    dot.textContent = ball.display;
                }
                dot.title = `${ball.striker} vs ${ball.bowler}`;
                timeline.appendChild(dot);
            });

            // Update 3D preview
            if (field3d) {
                field3d.updateState(data);
            }

            // Sync Field Setup preset selector
            const setupVal = data.field_setup || 'normal';
            const radio = document.querySelector(`input[name="fieldSetup"][value="${setupVal}"]`);
            if (radio) {
                radio.checked = true;
            }

            // Update activity log
            updateActivityLog(data);
        })
        .catch(e => console.error('Refresh error:', e));
}

function changeFieldSetup(setup) {
    const formData = new FormData();
    formData.append('action', 'update_field_setup');
    formData.append('match_id', matchId);
    formData.append('innings', innings);
    formData.append('field_setup', setup);

    postBallEntry(formData, () => {
        showMessage('Field setup updated to ' + setup);
        refreshScoreboard();
    });
}

function updateActivityLog(data) {
    const log = document.getElementById('activityLog');
    let html = '';

    data.last_six_balls.forEach((ball, idx) => {
        html += `<div class="log-item">
            <strong>Ball ${data.last_six_balls.length - idx}:</strong> ${ball.striker} vs ${ball.bowler}<br>
            <small>${ball.display} (${ball.runs} runs)</small>
        </div>`;
    });

    if (!html) {
        html = '<p class="cp-muted small">No balls bowled yet...</p>';
    }

    log.innerHTML = html;
}

function showMessage(msg) {
    const el = document.getElementById('ballMessage');
    el.textContent = msg;
    el.classList.remove('d-none');
    setTimeout(() => el.classList.add('d-none'), 3000);
}

function showError(msg) {
    const el = document.getElementById('ballError');
    el.textContent = msg;
    el.classList.remove('d-none');
    setTimeout(() => el.classList.add('d-none'), 4000);
}

function h(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}
</script>
<script src="../../js/offline_queue.js"></script>

<?php require_once __DIR__ . '/../../footer.php'; ?>
