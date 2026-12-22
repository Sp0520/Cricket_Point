/* ============================================================
   CricketPoints Portfolio — Interactive Scripts
   - Hero Canvas Wagon Wheel & Shot Trajectory Simulator
   - Scroll progress, sticky nav, scroll reveal, KPI counters
   - Module Explorer filter + modal deep-dive
   - Real CricketPoints Rules Engine Live Calculator
   - Searchable 23-table schema & copyable API routes
   ============================================================ */

(function () {
  'use strict';

  /* ---------- Toast helper ---------- */
  const toastEl = document.getElementById('toast');
  let toastTimer = null;
  function showToast(msg) {
    if (!toastEl) return;
    toastEl.textContent = msg;
    toastEl.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toastEl.classList.remove('show'), 2200);
  }

  function copyText(text, label) {
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(() => showToast(label || 'Copied!')).catch(() => fallbackCopy(text, label));
    } else {
      fallbackCopy(text, label);
    }
  }
  function fallbackCopy(text, label) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); showToast(label || 'Copied!'); } catch (e) {}
    document.body.removeChild(ta);
  }

  /* ---------- Nav, Scroll Progress & Mobile Menu ---------- */
  const siteNav = document.getElementById('siteNav');
  const scrollProgress = document.getElementById('scrollProgress');
  const navToggle = document.getElementById('navToggle');
  const navLinks = document.getElementById('navLinks');
  const sections = Array.from(document.querySelectorAll('main section[id]'));
  const navAnchors = Array.from(document.querySelectorAll('.nav-links a'));

  function onScroll() {
    const y = window.scrollY;
    const h = document.documentElement.scrollHeight - window.innerHeight;
    if (scrollProgress) scrollProgress.style.width = h > 0 ? Math.min(100, (y / h) * 100) + '%' : '0%';
    if (siteNav) siteNav.classList.toggle('scrolled', y > 24);

    let activeId = '';
    for (const sec of sections) {
      const top = sec.offsetTop - 130;
      if (y >= top) activeId = sec.id;
    }
    navAnchors.forEach(a => a.classList.toggle('active', a.getAttribute('href') === '#' + activeId));
  }
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  if (navToggle && navLinks) {
    navToggle.addEventListener('click', () => navLinks.classList.toggle('open'));
    navAnchors.forEach(a => a.addEventListener('click', () => navLinks.classList.remove('open')));
  }

  /* ---------- Print PDF & Copy Summary ---------- */
  const printBtn = document.getElementById('printPortfolioBtn');
  if (printBtn) printBtn.addEventListener('click', () => window.print());

  const copySummaryBtn = document.getElementById('copySummaryBtn');
  if (copySummaryBtn) {
    copySummaryBtn.addEventListener('click', () => {
      const summary = [
        'CricketPoints (CPMS) — Full-Stack 3D Cricket Scoring, Tournament, Auction & Fantasy Platform',
        'Tech: PHP 8.2, MySQL (23 tables), Three.js (3,105-line 3D stadium), GSAP, Chart.js, SSE, PWA, Docker',
        'Live: https://cricket-point.onrender.com',
        'GitHub: https://github.com/Sp0520/Cricket_Point',
        'Author: Sneh Patel (snehptl2005@gmail.com)'
      ].join('\n');
      copyText(summary, 'Portfolio summary copied!');
    });
  }

  /* ---------- Scroll Reveal & KPI Counter Animation ---------- */
  const revealEls = document.querySelectorAll('.reveal');
  const io = new IntersectionObserver((entries) => {
    entries.forEach(entry => {
      if (entry.isIntersecting) {
        entry.target.classList.add('visible');
        entry.target.querySelectorAll('[data-count]').forEach(animateCount);
        io.unobserve(entry.target);
      }
    });
  }, { threshold: 0.14 });
  revealEls.forEach(el => io.observe(el));

  function animateCount(el) {
    if (el.dataset.done) return;
    el.dataset.done = '1';
    const target = Number(el.dataset.count) || 0;
    const duration = target > 500 ? 1150 : 850;
    const start = performance.now();
    function tick(now) {
      const p = Math.min(1, (now - start) / duration);
      const ease = 1 - Math.pow(1 - p, 3);
      el.textContent = Math.round(target * ease).toLocaleString();
      if (p < 1) requestAnimationFrame(tick);
    }
    requestAnimationFrame(tick);
  }

  /* ---------- Hero Interactive Wagon Wheel & Trajectory Canvas ---------- */
  const canvas = document.getElementById('wagonCanvas');
  if (canvas && canvas.getContext) {
    const ctx = canvas.getContext('2d');
    const W = canvas.width;
    const H = canvas.height;
    const cx = W / 2;
    const cy = H * 0.56;
    const rx = 250;
    const ry = 160;

    let lighting = 'night';
    let runs = 148;
    let wickets = 3;
    let balls = 98; // 16.2 overs
    const shots = [
      { angle: -2.15, dist: 0.96, type: '6', color: '#15d17a', progress: 1 },
      { angle: -0.62, dist: 0.88, type: '4', color: '#38bdf8', progress: 1 },
      { angle: 0.78, dist: 0.45, type: '2', color: '#facc15', progress: 1 },
      { angle: 2.38, dist: 0.87, type: '4', color: '#38bdf8', progress: 1 }
    ];
    let ripples = [];
    let shake = 0;

    const hudScore = document.getElementById('hudScore');
    const hudEvent = document.getElementById('hudEvent');

    function fmtOvers(b) {
      return Math.floor(b / 6) + '.' + (b % 6);
    }
    function updateHud(label, color) {
      if (hudScore) hudScore.textContent = `IND XI ${runs}/${wickets} · ${fmtOvers(balls)} ov`;
      if (hudEvent && label) {
        hudEvent.textContent = label;
        hudEvent.style.color = color || '#15d17a';
        hudEvent.style.borderColor = (color || '#15d17a') + '88';
      }
    }

    function palette() {
      if (lighting === 'sunset') {
        return {
          skyTop: '#241428', skyBot: '#5b2a29',
          turfA: '#1d4d2c', turfB: '#163f24',
          rope: '#f59e0b', stand: '#1e1924',
          glow: 'rgba(251,146,60,0.28)', flood: 'rgba(253,186,116,0.38)'
        };
      }
      if (lighting === 'day') {
        return {
          skyTop: '#0d3145', skyBot: '#185469',
          turfA: '#1f7036', turfB: '#185a2b',
          rope: '#38bdf8', stand: '#13242c',
          glow: 'rgba(56,189,248,0.18)', flood: 'rgba(255,255,255,0.18)'
        };
      }
      return {
        skyTop: '#04090d', skyBot: '#091820',
        turfA: '#144926', turfB: '#0f391d',
        rope: '#15d17a', stand: '#0d1920',
        glow: 'rgba(21,209,122,0.22)', flood: 'rgba(216,255,236,0.35)'
      };
    }

    function fireShot(type) {
      const angle = (Math.random() * Math.PI * 2) - Math.PI;
      balls += 1;
      if (type === 'W') {
        wickets = Math.min(10, wickets + 1);
        shake = 10;
        ripples.push({ x: cx, y: cy - 8, r: 4, max: 52, color: '#fb7185', alpha: 1 });
        updateHud('OUT! TIMBER!', '#fb7185');
        return;
      }
      const num = Number(type);
      runs += num;
      const dist = type === '6' ? 1.03 : type === '4' ? 0.89 : type === '2' ? 0.56 : 0.36;
      const color = type === '6' ? '#15d17a' : type === '4' ? '#38bdf8' : '#facc15';
      shots.push({ angle, dist, type, color, progress: 0 });
      if (shots.length > 14) shots.shift();
      if (type === '6') { shake = 7; updateHud('MASSIVE SIX! +6', '#15d17a'); }
      else if (type === '4') { shake = 3.5; updateHud('CRACKING FOUR! +4', '#38bdf8'); }
      else { updateHud(`+${num} RUN${num > 1 ? 'S' : ''}`, '#facc15'); }
    }

    function drawFrame() {
      const p = palette();
      ctx.save();
      if (shake > 0.2) {
        ctx.translate((Math.random() - 0.5) * shake, (Math.random() - 0.5) * shake);
        shake *= 0.86;
      }

      // Sky gradient
      const sky = ctx.createLinearGradient(0, 0, 0, H);
      sky.addColorStop(0, p.skyTop);
      sky.addColorStop(1, p.skyBot);
      ctx.fillStyle = sky;
      ctx.fillRect(0, 0, W, H);

      // Floodlight cones
      const towers = [[72, 42], [W - 72, 42], [170, 22], [W - 170, 22]];
      towers.forEach(([tx, ty]) => {
        const g = ctx.createRadialGradient(tx, ty, 2, tx, ty, 190);
        g.addColorStop(0, p.flood);
        g.addColorStop(1, 'transparent');
        ctx.fillStyle = g;
        ctx.beginPath();
        ctx.arc(tx, ty, 190, 0, Math.PI * 2);
        ctx.fill();

        ctx.fillStyle = '#e2fff1';
        ctx.fillRect(tx - 8, ty - 4, 16, 8);
      });

      // Outer seating bowl
      ctx.save();
      ctx.beginPath();
      ctx.ellipse(cx, cy, rx + 26, ry + 22, 0, 0, Math.PI * 2);
      ctx.fillStyle = p.stand;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = 'rgba(255,255,255,0.08)';
      ctx.stroke();

      // Stadium mowed turf clipped inside ellipse
      ctx.beginPath();
      ctx.ellipse(cx, cy, rx, ry, 0, 0, Math.PI * 2);
      ctx.fillStyle = p.turfA;
      ctx.fill();
      ctx.clip();

      for (let i = 0; i < 12; i++) {
        ctx.fillStyle = i % 2 === 0 ? p.turfA : p.turfB;
        ctx.fillRect(cx - rx + i * ((rx * 2) / 12), cy - ry, (rx * 2) / 12, ry * 2);
      }
      // Subtle center radial sheen
      const sheen = ctx.createRadialGradient(cx, cy, 10, cx, cy, rx);
      sheen.addColorStop(0, p.glow);
      sheen.addColorStop(1, 'transparent');
      ctx.fillStyle = sheen;
      ctx.fillRect(cx - rx, cy - ry, rx * 2, ry * 2);
      ctx.restore();

      // Boundary cushion rope
      ctx.beginPath();
      ctx.ellipse(cx, cy, rx - 3, ry - 3, 0, 0, Math.PI * 2);
      ctx.lineWidth = 3;
      ctx.strokeStyle = p.rope;
      ctx.shadowColor = p.rope;
      ctx.shadowBlur = 12;
      ctx.stroke();
      ctx.shadowBlur = 0;

      // 30-yard inner circle
      ctx.beginPath();
      ctx.setLineDash([6, 6]);
      ctx.ellipse(cx, cy, rx * 0.48, ry * 0.48, 0, 0, Math.PI * 2);
      ctx.lineWidth = 1.2;
      ctx.strokeStyle = 'rgba(255,255,255,0.34)';
      ctx.stroke();
      ctx.setLineDash([]);

      // Central clay pitch
      ctx.fillStyle = '#c8aa7a';
      ctx.fillRect(cx - 12, cy - 34, 24, 68);
      ctx.strokeStyle = 'rgba(255,255,255,0.65)';
      ctx.lineWidth = 1.5;
      ctx.beginPath();
      ctx.moveTo(cx - 12, cy - 26); ctx.lineTo(cx + 12, cy - 26);
      ctx.moveTo(cx - 12, cy + 26); ctx.lineTo(cx + 12, cy + 26);
      ctx.stroke();

      // Draw wagon wheel shot arcs
      shots.forEach((s, idx) => {
        if (s.progress < 1) s.progress = Math.min(1, s.progress + 0.045);
        const ex = cx + Math.cos(s.angle) * rx * s.dist;
        const ey = cy + Math.sin(s.angle) * ry * s.dist;
        const arcLift = s.type === '6' ? 95 : s.type === '4' ? 28 : 16;
        const mx = (cx + ex) / 2;
        const my = (cy + ey) / 2 - arcLift;

        const isLatest = idx === shots.length - 1;
        ctx.beginPath();
        const steps = 28;
        const maxStep = Math.floor(steps * s.progress);
        for (let i = 0; i <= maxStep; i++) {
          const t = i / steps;
          const x = (1 - t) * (1 - t) * cx + 2 * (1 - t) * t * mx + t * t * ex;
          const y = (1 - t) * (1 - t) * cy + 2 * (1 - t) * t * my + t * t * ey;
          if (i === 0) ctx.moveTo(x, y);
          else ctx.lineTo(x, y);
        }
        ctx.strokeStyle = s.color;
        ctx.globalAlpha = isLatest ? 0.96 : 0.42;
        ctx.lineWidth = isLatest ? 3.2 : 1.8;
        ctx.shadowColor = s.color;
        ctx.shadowBlur = isLatest ? 14 : 4;
        ctx.stroke();
        ctx.shadowBlur = 0;

        // Moving ball head
        const t = s.progress;
        const bx = (1 - t) * (1 - t) * cx + 2 * (1 - t) * t * mx + t * t * ex;
        const by = (1 - t) * (1 - t) * cy + 2 * (1 - t) * t * my + t * t * ey;
        ctx.beginPath();
        ctx.arc(bx, by, isLatest ? 5.5 : 3.2, 0, Math.PI * 2);
        ctx.fillStyle = s.type === '6' ? '#d7ffe8' : s.color;
        ctx.fill();
        ctx.globalAlpha = 1;
      });

      // Wicket ripples
      ripples = ripples.filter(rp => rp.alpha > 0.03);
      ripples.forEach(rp => {
        ctx.beginPath();
        ctx.arc(rp.x, rp.y, rp.r, 0, Math.PI * 2);
        ctx.strokeStyle = rp.color;
        ctx.globalAlpha = rp.alpha;
        ctx.lineWidth = 3;
        ctx.stroke();
        ctx.globalAlpha = 1;
        rp.r += 2.2;
        rp.alpha *= 0.92;
      });

      ctx.restore();
      requestAnimationFrame(drawFrame);
    }

    document.querySelectorAll('.light-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        document.querySelectorAll('.light-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        lighting = btn.dataset.mode;
      });
    });

    document.querySelectorAll('.shot-btn').forEach(btn => {
      btn.addEventListener('click', () => fireShot(btn.dataset.shot));
    });

    const resetSimBtn = document.getElementById('resetSimBtn');
    if (resetSimBtn) {
      resetSimBtn.addEventListener('click', () => {
        runs = 148; wickets = 3; balls = 98;
        shots.length = 0;
        shots.push(
          { angle: -2.15, dist: 0.96, type: '6', color: '#15d17a', progress: 0 },
          { angle: -0.62, dist: 0.88, type: '4', color: '#38bdf8', progress: 0 }
        );
        updateHud('RESET · LIVE', '#15d17a');
      });
    }

    // Periodic ambient showcase ball every 4.5s
    setInterval(() => {
      if (document.hidden) return;
      const pool = ['1', '4', '6', '2', '4'];
      fireShot(pool[Math.floor(Math.random() * pool.length)]);
    }, 4500);

    requestAnimationFrame(drawFrame);
  }

  /* ---------- Feature Module Explorer ---------- */
  const modules = [
    {
      cat: '3d', catLabel: '3D & Broadcast', icon: 'fa-vr-cardboard',
      title: '3D Live Cricket Stadium',
      desc: 'Broadcast-grade Three.js & GSAP stadium with Day/Sunset/Night lighting, animated umpires, jersey numbers, and real ball trajectory replays.',
      highlights: [
        'Checkered mowed turf with roughness map, 5-strip square & bump-mapped clay pitch',
        'Stepped seating bowl, 24 cantilevered steel roof trusses, dugouts, floodlight halos, moon & clouds',
        'Articulated batsmen, keeper, fielders & 2 umpires animating SIX, FOUR, OUT, WIDE signals',
        'Replays tapped shot_angle/shot_distance/pitch_x/pitch_y with Last 6 Reel & Web Speech commentary'
      ],
      files: ['match_scoreboard.php', 'js/cricket_field.js', 'css/scoreboard.css']
    },
    {
      cat: '3d', catLabel: '3D & Broadcast', icon: 'fa-satellite-dish',
      title: 'OBS Overlay & Shareable Cards',
      desc: 'Transparent live scorebug for YouTube/OBS streams plus 1080×1080 WhatsApp/Instagram match & career stat PNG cards.',
      highlights: [
        'Dedicated X-Frame-Options exemption in .htaccess so obs_overlay.php embeds cleanly inside OBS',
        '1080×1080 high-DPI canvas PNG generator for match results & individual player stat cards',
        'Dynamic OpenGraph/Twitter meta tags in header.php for rich WhatsApp & LinkedIn link previews',
        'Printable A4 PDF match report generator with full innings scorecard'
      ],
      files: ['obs_overlay.php', 'share_card.php', 'player_card.php', 'match_report.php']
    },
    {
      cat: 'scoring', catLabel: 'Scoring & Tournaments', icon: 'fa-keyboard',
      title: 'Unified Ball-by-Ball Scorer',
      desc: 'Rapid live scoring with keyboard shortcuts (0–6, W, U, R), one-tap wagon/pitch pad, and offline queue syncing.',
      highlights: [
        'Both live_scoring.php and live_score_board.php unify deliveries into ball_by_ball',
        'Legacy gully match converter (migrate_gully_to_bbb.php) upgrades older matches cleanly',
        'Records spatial coordinates for every shot and delivery pitch impact',
        'Queues balls locally via js/offline_queue.js whenever ground connectivity drops'
      ],
      files: ['admin/scoring/live_scoring.php', 'live_score_board.php', 'api/ball_entry.php', 'js/offline_queue.js']
    },
    {
      cat: 'scoring', catLabel: 'Scoring & Tournaments', icon: 'fa-scale-balanced',
      title: 'Ball Editor, DLS & Super Over',
      desc: 'Fix any historical delivery with instant cascade recalculation, compute rain-shortened DLS targets, or launch a 1-over Super Over.',
      highlights: [
        'Edit runs, extras, wickets, or players on any past ball with automatic stats & points rebuild',
        'Pure PHP DLS par-score helper inside lib/cricket_math.php verified by smoke tests',
        '1-over Super Over launcher handles tied knockout matches seamlessly'
      ],
      files: ['ball_editor.php', 'lib/cricket_math.php']
    },
    {
      cat: 'scoring', catLabel: 'Scoring & Tournaments', icon: 'fa-sitemap',
      title: 'Tournament Hub, Fixtures & NRR',
      desc: 'End-to-end league manager featuring auto fixture generation, multi-team squads, NRR points tables, and knockout brackets.',
      highlights: [
        'Round-robin fixture generator builds balanced schedules automatically',
        'Per-tournament squad bridge (tournament_squads) supports multi-league players',
        'Real-time Net Run Rate standings and projected knockout bracket views',
        'Public-facing Tournament Hub & player/team registration with payment flows'
      ],
      files: ['tournament.php', 'fixture_generator.php', 'points_table.php', 'tournament_squads.php']
    },
    {
      cat: 'auction', catLabel: 'Auction & Fantasy', icon: 'fa-gavel',
      title: 'Live Player Auction & TV Mode',
      desc: 'Real-time SSE-powered purse auction room with a 30s shot clock, Web Audio gavel chime, auto-squad assignment, and TV SOLD! overlay.',
      highlights: [
        'Hash-diffed SSE stream (api/auction_stream.php) syncs budgets, active lot & countdown instantly',
        'Prevents invalid bids exceeding remaining purse or max squad limits',
        'Dramatic full-screen TV broadcast view designed for projectors & livestreams',
        'Automatically assigns winning players straight into tournament_squads'
      ],
      files: ['auction_room.php', 'auction_tv.php', 'api/auction_stream.php']
    },
    {
      cat: 'auction', catLabel: 'Auction & Fantasy', icon: 'fa-gamepad',
      title: 'Fantasy XI & Private Leagues',
      desc: 'Full fantasy contest builder with Captain (2×) & Vice-Captain (1.5×) multipliers, auto-lock on live matches, and friend leagues.',
      highlights: [
        'Pick up to 11 players per match before toss/start; locks automatically on live/completed status',
        'Admin override toggle available for tournament testing or corrections',
        '6-character uppercase invite-code private friend leagues with isolated standings',
        'Real-time season leaderboard powered by the active tournament ruleset'
      ],
      files: ['fantasy.php', 'lib/cricket_math.php']
    },
    {
      cat: 'auction', catLabel: 'Auction & Fantasy', icon: 'fa-sliders',
      title: 'Configurable Points Rules Engine',
      desc: 'Four built-in presets (Classic Club, Dream11, T10 Blitz, Gully) plus per-tournament custom overrides and one-click recalculation.',
      highlights: [
        'Overrides stored as JSON in scoring_rules table scoped globally or per tournament',
        'Supports milestone bonuses (50/100/3W/5W), SR & economy slabs, and duck penalties',
        'One-click Recalculate Points replays match history whenever rules change'
      ],
      files: ['points_rules.php', 'points_system.php', 'database/points_calculator.php']
    },
    {
      cat: 'analytics', catLabel: 'Analytics & Export', icon: 'fa-chart-radar',
      title: 'Head-to-Head & Pitch Heatmaps',
      desc: 'Pro-grade batter vs bowler matchups with phase splits, dismissal modes, shot wheels, bowling pitch maps, and radar comparisons.',
      highlights: [
        'Powerplay, Middle, and Death phase splits + dismissal mode breakdown',
        'Interactive bowling pitch length heatmap derived from ball_by_ball coordinates',
        'Chart.js radar player comparison side-by-side in compare_players.php',
        'Manhattan over bars, partnership graphs, Win Probability & Fall of Wickets pills'
      ],
      files: ['head_to_head.php', 'compare_players.php', 'wagon_wheel.php', 'records.php']
    },
    {
      cat: 'analytics', catLabel: 'Analytics & Export', icon: 'fa-crown',
      title: 'Leaderboard, Caps & Demo Seeder',
      desc: 'Tournament MVP, Orange Cap, Purple Cap, Most Sixes, Best SR, formula-safe CSV exports, and a 1-click showcase seeder.',
      highlights: [
        'Filter leaderboards globally or per tournament with instant cap badges',
        'Formula-injection-safe CSV export for spreadsheet reporting',
        'admin_seed_demo.php creates 4 teams, 24 players, spatial shots, auction pool & fantasy fixtures'
      ],
      files: ['leaderboard.php', 'mom.php', 'export.php', 'admin_seed_demo.php']
    },
    {
      cat: 'security', catLabel: 'Security & PWA', icon: 'fa-shield-halved',
      title: 'Hardened Auth & CI Pipeline',
      desc: 'CSRF on all mutations, ownership RBAC, persistent login rate limiting, hashed password resets, HMAC webhooks, and GitHub Actions CI.',
      highlights: [
        'Resend / Brevo HTTPS mailer delivers single-use SHA-256 hashed reset links',
        '.htaccess blocks sensitive files (.env, .sql, .md, .yml, migrations/)',
        'Razorpay webhook endpoint verified with HMAC-SHA256 signatures',
        'PHP 8.2 lint, smoke_test.php & scheduled DB backup workflows in GitHub Actions'
      ],
      files: ['auth.php', 'access.php', 'mailer.php', '.htaccess', 'tests/smoke_test.php']
    },
    {
      cat: 'security', catLabel: 'Security & PWA', icon: 'fa-mobile-screen-button',
      title: 'Offline-First PWA & Match Alerts',
      desc: 'Installable home-screen web app with Service Worker v7 caching, mobile bottom navigation bar, and browser notifications for big moments.',
      highlights: [
        'Network-first PHP caching & stale-while-revalidate static assets (sw.js v7)',
        'Always bypasses cache for /api/ and SSE live streams with graceful offline JSON',
        'Browser alerts (js/match_alerts.js) for wickets, sixes, and fours + fan reactions/polls'
      ],
      files: ['sw.js', 'manifest.json', 'js/match_alerts.js', 'js/voice_and_reactions.js']
    }
  ];

  const featureGrid = document.getElementById('featureGrid');
  const modal = document.getElementById('moduleModal');
  const modalTitle = document.getElementById('modalTitle');
  const modalCat = document.getElementById('modalCat');
  const modalDesc = document.getElementById('modalDesc');
  const modalHighlights = document.getElementById('modalHighlights');
  const modalFiles = document.getElementById('modalFiles');
  const modalClose = document.getElementById('modalClose');

  function openModuleModal(m) {
    modalCat.textContent = m.catLabel;
    modalTitle.textContent = m.title;
    modalDesc.textContent = m.desc;
    modalHighlights.innerHTML = m.highlights.map(h => `<li><i class="fas fa-check"></i>${h}</li>`).join('');
    modalFiles.innerHTML = m.files.map(f => `<span class="file-chip">${f}</span>`).join('');
    modal.classList.add('open');
  }
  if (modalClose) modalClose.addEventListener('click', () => modal.classList.remove('open'));
  if (modal) modal.addEventListener('click', (e) => { if (e.target === modal) modal.classList.remove('open'); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && modal) modal.classList.remove('open'); });

  if (featureGrid) {
    modules.forEach(m => {
      const card = document.createElement('article');
      card.className = 'feature-card';
      card.dataset.cat = m.cat;
      card.innerHTML = `
        <div class="feature-top">
          <div class="feature-icon"><i class="fas ${m.icon}"></i></div>
          <span class="feature-cat">${m.catLabel}</span>
        </div>
        <h3>${m.title}</h3>
        <p>${m.desc}</p>
        <div class="feature-files">${m.files.slice(0, 3).map(f => `<span class="file-chip">${f}</span>`).join('')}</div>
      `;
      card.addEventListener('click', () => openModuleModal(m));
      featureGrid.appendChild(card);
    });
  }

  document.querySelectorAll('#moduleFilters .filter-pill').forEach(btn => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('#moduleFilters .filter-pill').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      const filter = btn.dataset.filter;
      document.querySelectorAll('#featureGrid .feature-card').forEach(card => {
        card.classList.toggle('hidden', filter !== 'all' && card.dataset.cat !== filter);
      });
    });
  });

  /* ---------- Interactive Points Engine Calculator (exact match to points_rules.php) ---------- */
  const PRESETS = {
    classic: { label: 'Classic Club', run: 1, four: 4, six: 8, wicket: 10, catch: 6, maiden: 12, fifty: 0, hundred: 0, w3: 0, w5: 0, sr: false, econ: false },
    dream11: { label: 'Fantasy T20 (Dream11)', run: 1, four: 1, six: 2, wicket: 25, catch: 8, maiden: 12, fifty: 8, hundred: 16, w3: 8, w5: 16, sr: true, econ: true },
    t10_blitz: { label: 'T10 Blitz', run: 1, four: 2, six: 4, wicket: 20, catch: 8, maiden: 16, fifty: 10, hundred: 20, w3: 10, w5: 20, sr: true, econ: true },
    gully: { label: 'Gully / Box Cricket', run: 1, four: 2, six: 6, wicket: 15, catch: 8, maiden: 15, fifty: 6, hundred: 12, w3: 6, w5: 12, sr: false, econ: false }
  };

  let activePreset = 'classic';
  let activeMult = 1;
  const stats = { runs: 55, balls_faced: 30, fours: 5, sixes: 3, wickets: 3, maiden_overs: 1, balls_bowled: 24, runs_conceded: 18, catches: 1 };

  function calcPoints() {
    const r = PRESETS[activePreset];
    const bat = stats.runs * r.run + stats.fours * r.four + stats.sixes * r.six;
    const bowl = stats.wickets * r.wicket + stats.maiden_overs * r.maiden;
    const field = stats.catches * r.catch;
    let bonus = 0;
    if (stats.runs >= 100) bonus += r.hundred;
    else if (stats.runs >= 50) bonus += r.fifty;
    if (stats.wickets >= 5) bonus += r.w5;
    else if (stats.wickets >= 3) bonus += r.w3;
    if (r.sr && stats.balls_faced >= 10) {
      const sr = (stats.runs / stats.balls_faced) * 100;
      if (sr > 170) bonus += 6;
      else if (sr > 150) bonus += 4;
      else if (sr >= 130) bonus += 2;
      else if (sr < 50) bonus -= 6;
      else if (sr < 60) bonus -= 4;
      else if (sr <= 70) bonus -= 2;
    }
    if (r.econ && stats.balls_bowled >= 12) {
      const econ = stats.runs_conceded / (stats.balls_bowled / 6);
      if (econ < 5) bonus += 6;
      else if (econ < 6) bonus += 4;
      else if (econ <= 7) bonus += 2;
      else if (econ > 12) bonus -= 6;
      else if (econ > 11) bonus -= 4;
      else if (econ >= 10) bonus -= 2;
    }
    const base = Math.max(0, bat + bowl + field + bonus);
    const total = +(base * activeMult).toFixed(1);
    const denom = Math.max(1, bat + bowl + field + Math.max(0, bonus));

    document.getElementById('calcPresetLabel').textContent = r.label;
    document.getElementById('calcTotal').textContent = Number.isInteger(total) ? total : total.toFixed(1);
    document.getElementById('calcSub').textContent = `Base ${base} pts × ${activeMult.toFixed(1)}`;
    document.getElementById('valBat').textContent = bat;
    document.getElementById('valBowl').textContent = bowl;
    document.getElementById('valField').textContent = field;
    document.getElementById('valBonus').textContent = (bonus >= 0 ? '+' : '') + bonus;
    document.getElementById('barBat').style.width = Math.min(100, (bat / denom) * 100) + '%';
    document.getElementById('barBowl').style.width = Math.min(100, (bowl / denom) * 100) + '%';
    document.getElementById('barField').style.width = Math.min(100, (field / denom) * 100) + '%';
    document.getElementById('barBonus').style.width = Math.min(100, (Math.max(0, bonus) / denom) * 100) + '%';
  }

  document.querySelectorAll('#presetTabs .preset-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('#presetTabs .preset-btn').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      activePreset = btn.dataset.preset;
      calcPoints();
    });
  });

  document.querySelectorAll('.calc-inputs input[type="range"]').forEach(inp => {
    inp.addEventListener('input', () => {
      const k = inp.dataset.stat;
      stats[k] = Number(inp.value);
      const lbl = document.getElementById('lbl-' + k);
      if (lbl) lbl.textContent = inp.value;
      calcPoints();
    });
  });

  document.querySelectorAll('.mult-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('.mult-btn').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      activeMult = Number(btn.dataset.mult);
      calcPoints();
    });
  });
  calcPoints();

  /* ---------- Searchable 23-Table Database Schema ---------- */
  const tables = [
    ['users', 'Auth accounts (admin, organizer, player)'],
    ['players', 'Player master profiles & photo paths'],
    ['teams', 'Teams, captains & contact metadata'],
    ['team_players', 'Core team roster assignments'],
    ['tournaments', 'League config, overs, fees & windows'],
    ['tournament_registrations', 'Player/team signup & approval status'],
    ['tournament_squads', 'Multi-tournament squad bridge table'],
    ['matches', 'Fixtures, toss, status, winner & MoM'],
    ['ball_by_ball', 'Every delivery + shot & pitch coords'],
    ['player_match_stats', 'Aggregated batting/bowling/fielding stats'],
    ['player_points', 'Breakdown points per innings & match'],
    ['scoring_rules', 'Global & per-tournament JSON rule sets'],
    ['auction_budgets', 'Team starting & remaining purse limits'],
    ['auction_lots', 'Player base/sold prices & lot status'],
    ['auction_live_state', 'Active lot, high bid & 30s shot clock'],
    ['fantasy_teams', 'User XI, Captain & Vice-Captain picks'],
    ['fantasy_team_players', 'Selected players per Fantasy XI entry'],
    ['fantasy_leagues', 'Private friend leagues with invite codes'],
    ['fantasy_league_members', 'Memberships in private fantasy leagues'],
    ['match_reactions', 'Live floating spectator emoji reactions'],
    ['match_poll_votes', 'Unique match winner prediction polls'],
    ['password_resets', 'Hashed single-use expiring reset tokens'],
    ['login_attempts', 'Persistent IP-based login rate limiting']
  ];

  const schemaGrid = document.getElementById('schemaGrid');
  const schemaSearch = document.getElementById('schemaSearch');
  const tableCountBadge = document.getElementById('tableCountBadge');
  if (schemaGrid) {
    tables.forEach(([name, desc]) => {
      const div = document.createElement('div');
      div.className = 'db-chip';
      div.dataset.search = (name + ' ' + desc).toLowerCase();
      div.innerHTML = `<div class="db-name">${name}</div><div class="db-desc">${desc}</div>`;
      schemaGrid.appendChild(div);
    });
  }
  if (schemaSearch) {
    schemaSearch.addEventListener('input', () => {
      const q = schemaSearch.value.trim().toLowerCase();
      let visible = 0;
      document.querySelectorAll('#schemaGrid .db-chip').forEach(el => {
        const hit = !q || el.dataset.search.includes(q);
        el.classList.toggle('hidden', !hit);
        if (hit) visible++;
      });
      if (tableCountBadge) tableCountBadge.textContent = `${visible} table${visible === 1 ? '' : 's'}`;
    });
  }

  /* ---------- API Endpoints Reference ---------- */
  const apis = [
    ['SSE', 'm-sse', 'api/match_stream.php?match_id=1', 'Hash-diffed live match state stream (releases session lock)'],
    ['SSE', 'm-sse', 'api/auction_stream.php?tournament_id=1', 'Live auction budgets, lots, shot clock & SOLD sync'],
    ['POST', 'm-post', 'api/ball_entry.php', 'CSRF-verified ball-by-ball recording + spatial coordinates'],
    ['GET', 'm-get', 'api/match_state.php', 'Current scoreboard, innings & partnership snapshot JSON'],
    ['GET', 'm-get', 'api/wagon_wheel.php', 'Shot angles, distances & pitch impact coordinates'],
    ['GET', 'm-get', 'api/player_stats.php', 'Aggregated player career stats & fantasy points'],
    ['GET', 'm-get', 'api/get_team_players.php', 'Squad roster lookup for scorers & organizers'],
    ['G/P', 'm-post', 'api/reactions.php', 'Live fan emoji reactions & winner prediction poll votes'],
    ['HOOK', 'm-hook', 'api/razorpay_webhook.php', 'HMAC-SHA256 verified Razorpay payment callback'],
    ['GET', 'm-get', 'api/health.php', 'Uptime probe: PHP version, DB ping & writable uploads']
  ];

  const apiList = document.getElementById('apiList');
  if (apiList) {
    apis.forEach(([badge, cls, path, desc]) => {
      const row = document.createElement('div');
      row.className = 'api-row';
      row.innerHTML = `
        <span class="api-method ${cls}">${badge}</span>
        <div class="api-info">
          <div class="api-path">${path}</div>
          <div class="api-desc">${desc}</div>
        </div>
        <button type="button" class="copy-mini" title="Copy endpoint"><i class="fas fa-copy"></i></button>
      `;
      row.querySelector('.copy-mini').addEventListener('click', () => copyText(path, 'Copied ' + path));
      apiList.appendChild(row);
    });
  }
})();
