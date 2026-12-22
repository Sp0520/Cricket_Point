<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database/cricket_db.php';

$matchId = (int)($_GET['match_id'] ?? 0);
$innings = (int)($_GET['innings'] ?? 1);
$bgMode = (string)($_GET['bg'] ?? 'transparent'); // transparent | chroma
$match = $matchId > 0 ? get_match_details($matchId) : null;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>OBS Overlay - <?= h($match ? (string)$match['match_name'] : 'Live Match') ?></title>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    html, body {
      width: 100%;
      height: 100%;
      overflow: hidden;
      font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
      background: <?= $bgMode === 'chroma' ? '#00ff00' : 'transparent' ?>;
    }
    .overlay-wrap {
      position: fixed;
      left: 24px;
      right: 24px;
      bottom: 24px;
      display: flex;
      justify-content: center;
      pointer-events: none;
    }
    .scorebug {
      display: flex;
      align-items: stretch;
      max-width: 1200px;
      width: 100%;
      background: linear-gradient(135deg, rgba(10, 18, 24, 0.94), rgba(14, 30, 38, 0.94));
      border: 1px solid rgba(21, 209, 122, 0.45);
      border-radius: 14px;
      overflow: hidden;
      color: #f3f9f6;
      box-shadow: 0 12px 40px rgba(0, 0, 0, 0.55);
    }
    .sb-team {
      background: linear-gradient(135deg, #15d17a, #0e9f5a);
      color: #062114;
      padding: 12px 22px;
      display: flex;
      flex-direction: column;
      justify-content: center;
      min-width: 190px;
    }
    .sb-team-name { font-size: 13px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; opacity: 0.85; }
    .sb-score { font-size: 32px; font-weight: 900; line-height: 1.05; }
    .sb-overs { font-size: 13px; font-weight: 700; opacity: 0.9; }
    .sb-section {
      padding: 10px 18px;
      border-left: 1px solid rgba(255, 255, 255, 0.08);
      display: flex;
      flex-direction: column;
      justify-content: center;
      gap: 4px;
      flex: 1;
      min-width: 180px;
    }
    .sb-row { display: flex; justify-content: space-between; align-items: center; font-size: 14px; gap: 12px; }
    .sb-label { font-size: 10px; text-transform: uppercase; letter-spacing: 0.1em; color: #7ee8b4; font-weight: 700; }
    .sb-val { font-weight: 700; white-space: nowrap; }
    .sb-muted { color: #9db7ab; font-size: 12px; }
    .sb-balls { display: flex; gap: 6px; align-items: center; margin-top: 2px; }
    .b-dot {
      min-width: 28px; height: 28px; padding: 0 6px; border-radius: 999px;
      display: inline-flex; align-items: center; justify-content: center;
      font-size: 12px; font-weight: 800;
      background: rgba(255,255,255,0.12); color: #fff;
    }
    .b-4 { background: #2563eb; }
    .b-6 { background: #16a34a; }
    .b-w { background: #dc2626; }
    .b-ex { background: #d97706; color: #0b1114; }
    .event-banner {
      position: fixed;
      left: 50%;
      bottom: 120px;
      transform: translateX(-50%) scale(0.8);
      padding: 14px 44px;
      border-radius: 999px;
      font-size: 32px;
      font-weight: 900;
      letter-spacing: 0.12em;
      color: #fff;
      opacity: 0;
      transition: all 0.25s ease;
      pointer-events: none;
      text-shadow: 0 4px 18px rgba(0,0,0,0.45);
      box-shadow: 0 12px 35px rgba(0,0,0,0.5);
    }
    .event-banner.show { opacity: 1; transform: translateX(-50%) scale(1); }
    .event-four { background: linear-gradient(90deg, #1d4ed8, #38bdf8); }
    .event-six { background: linear-gradient(90deg, #15803d, #22c55e); }
    .event-wicket { background: linear-gradient(90deg, #b91c1c, #ef4444); }
    .event-freehit { background: linear-gradient(90deg, #b45309, #f59e0b); color: #111827; }
    .fh-pill {
      display: none;
      margin-left: 8px;
      padding: 2px 10px;
      border-radius: 999px;
      background: #facc15;
      color: #111827;
      font-size: 10px;
      font-weight: 900;
      letter-spacing: 0.08em;
      vertical-align: middle;
    }
  </style>
</head>
<body>
  <div id="eventBanner" class="event-banner">SIX!</div>

  <div class="overlay-wrap">
    <div class="scorebug">
      <div class="sb-team">
        <div class="sb-team-name"><span id="ovTeam"><?= h($match ? (string)($match['batting_team_name'] ?? 'TEAM') : 'TEAM') ?></span><span class="fh-pill" id="ovFreeHit">FREE HIT</span></div>
        <div class="sb-score" id="ovScore">0/0</div>
        <div class="sb-overs" id="ovOvers">OV 0.0 · CRR 0.00</div>
      </div>

      <div class="sb-section">
        <div class="sb-label">Batters</div>
        <div class="sb-row">
          <span class="sb-val" id="ovStriker">— *</span>
          <span class="sb-muted" id="ovStrikerScore">0 (0)</span>
        </div>
        <div class="sb-row">
          <span class="sb-val" id="ovNonStriker">—</span>
          <span class="sb-muted" id="ovNonStrikerScore">0 (0)</span>
        </div>
      </div>

      <div class="sb-section">
        <div class="sb-label">Bowler</div>
        <div class="sb-row">
          <span class="sb-val" id="ovBowler">—</span>
          <span class="sb-muted" id="ovBowlerFig">0-0 (0.0)</span>
        </div>
        <div class="sb-muted" id="ovTarget"></div>
      </div>

      <div class="sb-section" style="flex:0 0 auto;min-width:220px;">
        <div class="sb-label">This Over / Last 6</div>
        <div class="sb-balls" id="ovBalls"></div>
      </div>
    </div>
  </div>

  <script>
    const matchId = <?= (int)$matchId ?>;
    const innings = <?= (int)$innings ?>;
    let lastBallSignature = '';
    let bannerTimer = null;

    function triggerBanner(label, cls) {
      const el = document.getElementById('eventBanner');
      el.textContent = label;
      el.className = 'event-banner show ' + cls;
      clearTimeout(bannerTimer);
      bannerTimer = setTimeout(() => el.classList.remove('show'), 2600);
    }

    function applyState(d) {
      if (!d || d.error || d.setup_complete === false) return;
      const sc = d.score || {};
      document.getElementById('ovTeam').textContent = (d.batting_team && d.batting_team.name) ? d.batting_team.name : 'TEAM';
      document.getElementById('ovScore').textContent = `${sc.total_runs ?? sc.runs ?? 0}/${sc.wickets ?? 0}`;
      document.getElementById('ovOvers').textContent = `OV ${sc.overs ?? '0.0'} · CRR ${Number(sc.run_rate ?? 0).toFixed(2)}`;
      const isFH = Boolean(d.is_free_hit) || (d.last_ball_details && d.last_ball_details.extra_type === 'no_ball');
      document.getElementById('ovFreeHit').style.display = isFH ? 'inline-block' : 'none';

      const st = d.next_striker || d.striker || {};
      const ns = d.non_striker || {};
      const bw = d.bowler || {};
      document.getElementById('ovStriker').textContent = (st.name || '—') + ' *';
      document.getElementById('ovStrikerScore').textContent = `${st.runs ?? 0} (${st.balls ?? 0})`;
      document.getElementById('ovNonStriker').textContent = ns.name || '—';
      document.getElementById('ovNonStrikerScore').textContent = `${ns.runs ?? 0} (${ns.balls ?? 0})`;
      document.getElementById('ovBowler').textContent = bw.name || '—';
      document.getElementById('ovBowlerFig').textContent = `${bw.wickets ?? 0}-${bw.runs_conceded ?? 0} (${bw.overs ?? '0.0'})`;

      const targetEl = document.getElementById('ovTarget');
      const tgt = sc.target ?? d.target;
      const needed = sc.runs_needed ?? d.runs_needed;
      const rrr = sc.required_run_rate ?? d.rrr ?? 0;
      if (tgt && needed !== null && needed !== undefined) {
        targetEl.textContent = `Target ${tgt} · Need ${needed} (RRR ${Number(rrr).toFixed(2)})`;
      } else {
        targetEl.textContent = d.match_name || '';
      }

      const balls = Array.isArray(d.last_six_balls) ? d.last_six_balls : [];
      const wrap = document.getElementById('ovBalls');
      wrap.innerHTML = '';
      balls.forEach((b) => {
        const span = document.createElement('span');
        const disp = String(b.display ?? b.runs ?? '0');
        let cls = 'b-dot';
        if (b.is_wicket || disp === 'W' || disp.startsWith('W ')) cls += ' b-w';
        else if (disp === '4') cls += ' b-4';
        else if (disp === '6') cls += ' b-6';
        else if (disp.toLowerCase().includes('wd') || disp.toLowerCase().includes('nb')) cls += ' b-ex';
        span.className = cls;
        span.textContent = disp;
        wrap.appendChild(span);
      });

      if (balls.length) {
        const latest = balls[balls.length - 1];
        const sig = JSON.stringify([sc.total_runs ?? sc.runs, sc.wickets, sc.overs, latest.display, latest.is_wicket, isFH]);
        if (lastBallSignature && sig !== lastBallSignature) {
          const disp = String(latest.display ?? '');
          if (latest.is_wicket || disp === 'W' || disp.startsWith('W ')) {
            const wt = (d.last_ball_details && d.last_ball_details.wicket_type)
              ? String(d.last_ball_details.wicket_type).replace('_', ' ').toUpperCase()
              : 'WICKET';
            triggerBanner(`OUT! ${wt}`, 'event-wicket');
          } else if (isFH) {
            triggerBanner('FREE HIT!', 'event-freehit');
          } else if (disp === '6') triggerBanner('SIX!', 'event-six');
          else if (disp === '4') triggerBanner('FOUR!', 'event-four');
        }
        lastBallSignature = sig;
      }
    }

    function pullState() {
      if (matchId <= 0) return;
      fetch(`api/match_state.php?match_id=${matchId}&innings=${innings}`)
        .then(r => r.json())
        .then(applyState)
        .catch(() => {});
    }

    pullState();
    let pollTimer = null;
    if (window.EventSource && matchId > 0) {
      const es = new EventSource(`api/match_stream.php?match_id=${matchId}&innings=${innings}`);
      es.addEventListener('open', () => {
        if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
      });
      es.addEventListener('update', () => pullState());
      es.onerror = () => {
        if (!pollTimer) pollTimer = setInterval(pullState, 8000);
      };
    } else if (matchId > 0) {
      pollTimer = setInterval(pullState, 8000);
    }
  </script>
</body>
</html>
