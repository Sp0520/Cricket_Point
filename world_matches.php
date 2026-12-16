<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/services/live_cricket_api.php';

$u = current_user();
$isStaff = $u && in_array($u['role'] ?? '', ['admin', 'organizer'], true);
$initialFeed = fetch_world_live_matches(false);

require_once __DIR__ . '/header.php';
?>

<style>
.world-live-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #15d17a;
    box-shadow: 0 0 0 0 rgba(21, 209, 122, 0.7);
    animation: worldPulse 1.5s infinite;
}
@keyframes worldPulse {
    0% { box-shadow: 0 0 0 0 rgba(21, 209, 122, 0.7); }
    70% { box-shadow: 0 0 0 8px rgba(21, 209, 122, 0); }
    100% { box-shadow: 0 0 0 0 rgba(21, 209, 122, 0); }
}
.world-match-card {
    background: linear-gradient(160deg, rgba(17, 29, 36, 0.96), rgba(9, 16, 21, 0.98));
    border: 1px solid rgba(255, 255, 255, 0.1);
    border-radius: 16px;
    padding: 1.15rem 1.25rem;
    height: 100%;
    transition: transform 0.18s ease, border-color 0.2s ease, box-shadow 0.2s ease;
    cursor: pointer;
}
.world-match-card:hover {
    transform: translateY(-2px);
    border-color: rgba(21, 209, 122, 0.5);
    box-shadow: 0 14px 32px rgba(0, 0, 0, 0.4);
}
.world-match-card.is-live {
    border-color: rgba(21, 209, 122, 0.42);
}
.world-team-badge {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    object-fit: cover;
    background: rgba(21, 209, 122, 0.14);
    border: 1px solid rgba(21, 209, 122, 0.35);
    color: #4ade80;
    font-weight: 800;
    font-size: 0.72rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.world-filter-btn {
    border-radius: 999px;
}
</style>

<div class="cp-card p-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-2">
                <span class="badge rounded-pill px-3 py-1" style="background: rgba(21,209,122,0.16); border: 1px solid rgba(21,209,122,0.45); color: #4ade80;">
                    <span class="world-live-dot me-1"></span> REAL-TIME CRICKET CENTRE
                </span>
                <span id="feedModeBadge" class="badge bg-dark border border-secondary text-info">
                    <?= !empty($initialFeed['is_demo']) ? 'SHOWCASE FEED' : 'LIVE API FEED' ?>
                </span>
            </div>
            <h2 class="fw-bold mb-1">International, IPL &amp; League Live Scores</h2>
            <div class="cp-muted small">
                Live scores, overs, and match status updated automatically every <span id="refreshCountdown">30</span>s.
            </div>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <button type="button" id="manualRefreshBtn" class="btn btn-cp px-3">
                <i class="fas fa-rotate me-1"></i> Refresh Now
            </button>
            <a href="matches.php" class="btn btn-outline-light px-3">
                <i class="fas fa-trophy me-1"></i> Local Matches
            </a>
        </div>
    </div>

    <?php if (!empty($initialFeed['is_demo']) && $isStaff): ?>
        <div class="alert alert-warning mt-3 mb-0 py-2 small">
            <i class="fas fa-key me-1"></i>
            <strong>Admin Setup Note:</strong> Showing showcase International &amp; IPL matches because <code>CRICKET_API_KEY</code> is not set yet. Add a free API key from <strong>cricketdata.org</strong> as <code>CRICKET_API_KEY</code> in your Render Environment Variables to stream live real-world matches.
        </div>
    <?php endif; ?>
</div>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
    <div class="d-flex flex-wrap gap-2" id="worldFilterGroup">
        <button type="button" class="btn btn-sm btn-cp world-filter-btn active" data-filter="all">All Matches</button>
        <button type="button" class="btn btn-sm btn-outline-light world-filter-btn" data-filter="live">Live Now</button>
        <button type="button" class="btn btn-sm btn-outline-light world-filter-btn" data-filter="international">International</button>
        <button type="button" class="btn btn-sm btn-outline-light world-filter-btn" data-filter="league">IPL &amp; Leagues</button>
        <button type="button" class="btn btn-sm btn-outline-light world-filter-btn" data-filter="completed">Completed</button>
    </div>

    <div class="input-group" style="max-width: 280px;">
        <span class="input-group-text bg-dark border-secondary text-secondary"><i class="fas fa-search"></i></span>
        <input type="text" id="worldSearchInput" class="form-control form-control-sm" placeholder="Search team, IPL, India...">
    </div>
</div>

<div class="row g-3" id="worldMatchesGrid"></div>

<!-- Live Scorecard Modal -->
<div class="modal fade" id="worldScorecardModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content bg-dark text-light border border-secondary">
            <div class="modal-header border-secondary">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="scModalTitle">Live Scorecard</h5>
                    <div class="small cp-muted" id="scModalMeta"></div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="scModalBody">
                <div class="text-center py-4 cp-muted">Loading scorecard...</div>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    const apiUrl = <?= json_encode(url_for('api/world_live_scores.php')) ?>;
    const isStaff = <?= $isStaff ? 'true' : 'false' ?>;
    let currentFeed = <?= json_encode($initialFeed) ?>;
    let activeFilter = 'all';
    let searchQuery = '';
    let countdown = 30;
    let scorecardModal = null;

    const gridEl = document.getElementById('worldMatchesGrid');
    const searchInput = document.getElementById('worldSearchInput');
    const countdownEl = document.getElementById('refreshCountdown');
    const manualRefreshBtn = document.getElementById('manualRefreshBtn');
    const feedModeBadge = document.getElementById('feedModeBadge');

    function esc(str) {
        const div = document.createElement('div');
        div.textContent = String(str ?? '');
        return div.innerHTML;
    }

    function shortCode(name) {
        const words = String(name || 'TM').trim().split(/\s+/);
        if (words.length >= 2) {
            return words.slice(0, 3).map(w => w[0]).join('').toUpperCase();
        }
        return String(name || 'TM').slice(0, 3).toUpperCase();
    }

    function filterMatches(matches) {
        return (matches || []).filter(m => {
            if (activeFilter === 'live' && !m.is_live) return false;
            if (activeFilter === 'international' && m.category !== 'international') return false;
            if (activeFilter === 'league' && m.category !== 'league') return false;
            if (activeFilter === 'completed' && !m.is_completed) return false;

            if (searchQuery) {
                const text = [m.name, m.series, m.venue, m.status, ...(m.teams || [])].join(' ').toLowerCase();
                if (!text.includes(searchQuery)) return false;
            }
            return true;
        });
    }

    function findScoreForTeam(scores, teamName, fallbackIdx) {
        if (!Array.isArray(scores) || scores.length === 0) return '';
        const lower = String(teamName || '').toLowerCase();
        const found = scores.find(s => String(s.inning || '').toLowerCase().includes(lower));
        const sc = found || scores[fallbackIdx] || null;
        if (!sc) return '';
        return `${sc.r}/${sc.w} <span class="cp-muted small fw-normal">(${sc.o} Ov)</span>`;
    }

    function renderMatches() {
        const matches = filterMatches(currentFeed.matches || []);
        feedModeBadge.textContent = currentFeed.is_demo ? 'SHOWCASE FEED' : 'LIVE API FEED';

        if (matches.length === 0) {
            gridEl.innerHTML = `
                <div class="col-12">
                    <div class="cp-card p-4 text-center cp-muted">
                        No matches match your filter right now.
                    </div>
                </div>
            `;
            return;
        }

        gridEl.innerHTML = matches.map(m => {
            const teams = Array.isArray(m.teams) && m.teams.length >= 2
                ? m.teams
                : ['Team A', 'Team B'];
            const tInfo = Array.isArray(m.team_info) ? m.team_info : [];

            const statusBadge = m.is_live
                ? '<span class="badge bg-success bg-opacity-25 text-success border border-success border-opacity-50"><span class="world-live-dot me-1"></span>LIVE</span>'
                : (m.is_completed
                    ? '<span class="badge bg-secondary">RESULT</span>'
                    : '<span class="badge bg-info bg-opacity-25 text-info">UPCOMING</span>');

            const catLabel = m.category === 'league'
                ? 'IPL / LEAGUE'
                : (m.category === 'international' ? 'INTERNATIONAL' : 'CRICKET');

            const teamRowsHtml = [0, 1].map(idx => {
                const name = teams[idx] || `Team ${idx + 1}`;
                const info = tInfo[idx] || {};
                const code = info.shortname || shortCode(name);
                const imgHtml = info.img
                    ? `<img class="world-team-badge" src="${esc(info.img)}" alt="${esc(code)}">`
                    : `<span class="world-team-badge">${esc(code)}</span>`;
                const scoreHtml = findScoreForTeam(m.scores, name, idx) || '<span class="cp-muted small">Yet to bat</span>';

                return `
                    <div class="d-flex justify-content-between align-items-center gap-2 py-1">
                        <div class="d-flex align-items-center gap-2 min-w-0">
                            ${imgHtml}
                            <span class="fw-semibold text-white text-truncate">${esc(name)}</span>
                        </div>
                        <div class="fw-bold text-white text-nowrap">${scoreHtml}</div>
                    </div>
                `;
            }).join('');

            return `
                <div class="col-md-6">
                    <div class="world-match-card ${m.is_live ? 'is-live' : ''}" data-match-id="${esc(m.id)}">
                        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                            <div class="d-flex align-items-center gap-2">
                                ${statusBadge}
                                <span class="badge bg-dark border border-secondary text-light">${esc(m.match_type || 'T20')}</span>
                                <span class="small cp-muted fw-semibold">${esc(catLabel)}</span>
                            </div>
                            <span class="small cp-muted">${esc(m.date || '')}</span>
                        </div>

                        <div class="small cp-muted mb-2 text-truncate">${esc(m.series || m.name)}</div>

                        <div class="my-2">
                            ${teamRowsHtml}
                        </div>

                        <div class="mt-2 pt-2 border-top border-secondary border-opacity-50 d-flex justify-content-between align-items-center gap-2">
                            <div class="small text-info fw-semibold text-truncate">${esc(m.status)}</div>
                            <span class="btn btn-sm btn-outline-success py-0 px-2 text-nowrap">Scorecard</span>
                        </div>
                        ${m.venue ? `<div class="small cp-muted mt-1 text-truncate"><i class="fas fa-location-dot me-1"></i>${esc(m.venue)}</div>` : ''}
                    </div>
                </div>
            `;
        }).join('');
    }

    function openScorecard(matchId) {
        if (!scorecardModal) {
            scorecardModal = new bootstrap.Modal(document.getElementById('worldScorecardModal'));
        }
        const titleEl = document.getElementById('scModalTitle');
        const metaEl = document.getElementById('scModalMeta');
        const bodyEl = document.getElementById('scModalBody');

        titleEl.textContent = 'Loading Scorecard...';
        metaEl.textContent = '';
        bodyEl.innerHTML = '<div class="text-center py-4 cp-muted"><i class="fas fa-spinner fa-spin me-2"></i>Fetching live scorecard...</div>';
        scorecardModal.show();

        fetch(`${apiUrl}?action=scorecard&id=${encodeURIComponent(matchId)}`)
            .then(r => r.json())
            .then(res => {
                if (!res || !res.success || !res.match) {
                    bodyEl.innerHTML = `<div class="alert alert-warning mb-0">${esc(res?.error || 'Scorecard not available yet for this match.')}</div>`;
                    return;
                }

                const m = res.match;
                titleEl.textContent = m.name;
                metaEl.textContent = [m.status, m.venue].filter(Boolean).join(' • ');

                const cards = Array.isArray(res.innings_cards) ? res.innings_cards : [];
                if (cards.length === 0) {
                    bodyEl.innerHTML = `<div class="alert alert-info mb-0">${esc(m.status || 'Detailed scorecard will appear once play starts.')}</div>`;
                    return;
                }

                bodyEl.innerHTML = cards.map(inn => {
                    const batRows = (inn.batting || []).map(b => `
                        <tr>
                            <td>
                                <div class="fw-semibold text-white">${esc(b.batsman?.name || 'Batter')}</div>
                                <div class="small cp-muted">${esc(b['dismissal-text'] || '')}</div>
                            </td>
                            <td class="text-end fw-bold">${esc(b.r ?? 0)}</td>
                            <td class="text-end cp-muted">${esc(b.b ?? 0)}</td>
                            <td class="text-end cp-muted">${esc(b['4s'] ?? 0)}</td>
                            <td class="text-end cp-muted">${esc(b['6s'] ?? 0)}</td>
                            <td class="text-end cp-muted">${esc(b.sr ?? 0)}</td>
                        </tr>
                    `).join('');

                    const bowlRows = (inn.bowling || []).map(bw => `
                        <tr>
                            <td class="fw-semibold text-white">${esc(bw.bowler?.name || 'Bowler')}</td>
                            <td class="text-end">${esc(bw.o ?? 0)}</td>
                            <td class="text-end cp-muted">${esc(bw.m ?? 0)}</td>
                            <td class="text-end">${esc(bw.r ?? 0)}</td>
                            <td class="text-end fw-bold text-success">${esc(bw.w ?? 0)}</td>
                            <td class="text-end cp-muted">${esc(bw.eco ?? 0)}</td>
                        </tr>
                    `).join('');

                    return `
                        <div class="mb-4">
                            <h6 class="fw-bold text-success mb-2">${esc(inn.inning || 'Innings')}</h6>
                            <div class="table-responsive mb-2">
                                <table class="table table-dark table-sm align-middle mb-0">
                                    <thead>
                                        <tr class="small cp-muted">
                                            <th>Batter</th>
                                            <th class="text-end">R</th>
                                            <th class="text-end">B</th>
                                            <th class="text-end">4s</th>
                                            <th class="text-end">6s</th>
                                            <th class="text-end">SR</th>
                                        </tr>
                                    </thead>
                                    <tbody>${batRows || '<tr><td colspan="6" class="cp-muted">No batting entries yet.</td></tr>'}</tbody>
                                </table>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-dark table-sm align-middle mb-0">
                                    <thead>
                                        <tr class="small cp-muted">
                                            <th>Bowler</th>
                                            <th class="text-end">O</th>
                                            <th class="text-end">M</th>
                                            <th class="text-end">R</th>
                                            <th class="text-end">W</th>
                                            <th class="text-end">Econ</th>
                                        </tr>
                                    </thead>
                                    <tbody>${bowlRows || '<tr><td colspan="6" class="cp-muted">No bowling entries yet.</td></tr>'}</tbody>
                                </table>
                            </div>
                        </div>
                    `;
                }).join('');
            })
            .catch(() => {
                bodyEl.innerHTML = '<div class="alert alert-danger mb-0">Failed to load scorecard.</div>';
            });
    }

    function refreshFeed(force = false) {
        const suffix = (force && isStaff) ? '&refresh=1' : '';
        fetch(`${apiUrl}?action=list${suffix}`)
            .then(r => r.json())
            .then(res => {
                if (res && res.success) {
                    currentFeed = res;
                    renderMatches();
                }
            })
            .catch(() => {});
    }

    document.getElementById('worldFilterGroup').addEventListener('click', e => {
        const btn = e.target.closest('button[data-filter]');
        if (!btn) return;
        activeFilter = btn.dataset.filter;
        document.querySelectorAll('#worldFilterGroup button').forEach(b => {
            const active = b === btn;
            b.classList.toggle('btn-cp', active);
            b.classList.toggle('active', active);
            b.classList.toggle('btn-outline-light', !active);
        });
        renderMatches();
    });

    searchInput.addEventListener('input', () => {
        searchQuery = searchInput.value.trim().toLowerCase();
        renderMatches();
    });

    gridEl.addEventListener('click', e => {
        const card = e.target.closest('.world-match-card[data-match-id]');
        if (!card) return;
        openScorecard(card.dataset.matchId);
    });

    manualRefreshBtn.addEventListener('click', () => {
        countdown = 30;
        countdownEl.textContent = String(countdown);
        refreshFeed(true);
    });

    setInterval(() => {
        countdown -= 1;
        if (countdown <= 0) {
            countdown = 30;
            refreshFeed(false);
        }
        countdownEl.textContent = String(countdown);
    }, 1000);

    renderMatches();
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
