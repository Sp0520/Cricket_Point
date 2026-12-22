# CricketPoints — Complete Project Portfolio & Case Study

> **Tagline:** Score Every Ball. Watch It Live in 3D.  
> **Author:** Sneh Patel (`snehptl2005@gmail.com`)  
> **Live Deployment:** [https://cricket-point.onrender.com](https://cricket-point.onrender.com)  
> **Source Code:** [https://github.com/Sp0520/Cricket_Point](https://github.com/Sp0520/Cricket_Point)  
> **Interactive Web Portfolio:** Open [`portfolio/index.html`](../portfolio/index.html)  
> **Development Timeline:** May 2026 – December 2026 (79+ commits)

---

## Executive Summary

**CricketPoints** (Cricket Points Management System / CPMS) is a full-stack, broadcast-grade cricket scoring, tournament management, live player auction, analytics, and fantasy points platform built for club leagues, college tournaments, and gully/box cricket organizers.

Instead of stitching together spreadsheets, chat updates, and static scorecards, CricketPoints unifies **real-time ball-by-ball scoring**, an **interactive Three.js 3D stadium**, **Server-Sent Events (SSE) live streaming**, **purse-based player auctions**, **Fantasy XI contests**, **spatial shot & pitch tracking**, **OBS broadcast overlays**, and **offline-first PWA installation** into a single production-deployed web application.

---

## Project Scale at a Glance

| Metric | Value |
|---|---|
| Source Files (excl. git/uploads) | **119 files** |
| PHP Backend & Views | **84 files** (~18,324 lines) |
| JavaScript & 3D Engine | **6 files** (~3,228 lines, incl. 3,105-line `cricket_field.js`) |
| Relational Database Schema | **23 MySQL tables** across **11 incremental migrations** |
| REST / SSE / Webhook Endpoints | **10 endpoints** under `/api/` |
| Automated CI & Verification | GitHub Actions PHP 8.2 lint + `tests/smoke_test.php` + scheduled DB backup |
| Git History | **79+ commits** (May 2026 → December 2026) |

---

## Problem, Solution & Engineering Impact

### The Problem
Local and community cricket tournaments rely on fragmented workflows: manual scorebooks, delayed WhatsApp updates, spreadsheet NRR math, chaotic auction tracking, and zero broadcast presentation for livestreams.

### The Solution
An end-to-end, mobile-first web platform where a single delivery entered on a scorer's pad simultaneously updates:
1. The **3D stadium simulation** with physics-driven ball trajectory and umpire signals
2. **SSE live viewers** across desktop and mobile without rapid polling
3. **Fantasy XI points** across Classic Club, Dream11, T10 Blitz, and Gully presets
4. **Tournament standings, NRR, and knockout brackets**
5. **Wagon wheel & pitch length heatmaps**
6. **Transparent OBS/YouTube broadcast overlays** and **shareable 1080×1080 social cards**

### Engineering Highlights
- **Zero-framework PHP 8.2 architecture** with strict typing, PDO prepared statements, and clean modular libraries (`lib/cricket_math.php`, `points_rules.php`, `access.php`)
- **Hash-diffed Server-Sent Events** (`api/match_stream.php`, `api/auction_stream.php`) that release PHP session locks and stream updates only when state hashes change
- **Offline scoring queue** (`js/offline_queue.js`) + **Service Worker** (`sw.js`) for patchy stadium connectivity
- **Production hardening**: CSRF tokens across forms & APIs, organizer ownership checks, login rate limiting with persistent DB tracking, MIME-verified uploads, single-use hashed password resets, `.htaccess` blocking sensitive artifacts, and HMAC-SHA256 Razorpay webhook verification

---

## Core Feature Modules

### 1. Broadcast 3D Live Stadium (`match_scoreboard.php`, `js/cricket_field.js`)
- Checkered mowed turf with roughness map, 5-strip central square, bump-mapped clay pitch with footmarks
- Rounded blue/white boundary cushions, 2 team dugouts, stepped seating bowl, 24 cantilevered steel roof trusses, tension canopy roof, floodlight halos, moon & clouds
- **Day / Sunset / Night** lighting cycle
- Articulated batsmen, wicketkeeper, fielders (helmets, grilles, pads, jersey numbers) and 2 animated umpires (**SIX**, **FOUR**, **OUT**, **WIDE**)
- Reads real tapped `shot_angle`, `shot_distance`, `pitch_x`, and `pitch_y` coordinates for shot replays, **Last 6 Reel**, camera shake, speed radar, stadium audio FX, and Web Speech API voice commentary

### 2. Scoring, Tournament & Auction Suite
- **Unified Ball-by-Ball Engine** (`admin/scoring/live_scoring.php`, `live_score_board.php`, `api/ball_entry.php`) with keyboard shortcuts (`0–6`, `W`, `U`, `R`), wagon/pitch tap pad, and offline queue
- **Ball Editor, DLS & Super Over** (`ball_editor.php`) — edit/delete any past delivery with automatic recalculation, rain-shortened DLS par calculator, and 1-over Super Over launcher
- **Tournament Hub** (`tournament.php`, `fixture_generator.php`, `tournament_squads.php`, `points_table.php`) — auto round-robin/knockout fixtures, multi-team rosters, NRR standings, and projected knockout bracket
- **Live Player Auction Room & TV Display** (`auction_room.php`, `auction_tv.php`, `api/auction_stream.php`) — purse-based bidding, 30s shot clock countdown, Web Audio gavel chime, auto-squad assignment, and dramatic **SOLD!** broadcast overlay
- **Fantasy XI & Private Leagues** (`fantasy.php`) — pick XI, assign Captain (`2×`) & Vice-Captain (`1.5×`), auto-lock on `live`/`completed` matches (with Admin override), 6-char invite-code friend leagues, global & league leaderboards
- **1-Click Demo Seeder** (`admin_seed_demo.php`) — populates 4 teams, 24 players, spatial shot/pitch data, auction pools, and unlocked Fantasy fixtures

### 3. Analytics, Broadcast & Exports
- **Leaderboard & Caps** (`leaderboard.php`) — MVP Points, Orange Cap, Purple Cap, Most Sixes, Best Strike Rate
- **Deep Analytics** (`records.php`, `head_to_head.php`, `compare_players.php`, `wagon_wheel.php`, `player.php`) — phase splits (Powerplay/Middle/Death), dismissal modes, shot wheels, bowling pitch heatmaps, Chart.js radar comparisons, Manhattan bars, partnership history, and Last-10 form charts
- **Broadcast & Sharing** (`obs_overlay.php`, `share_card.php`, `player_card.php`, `match_report.php`, `export.php`) — transparent OBS/YouTube overlay, 1080×1080 PNG WhatsApp/Instagram match & player stat cards, printable A4 PDF Match Report, formula-safe CSV export, and dynamic OpenGraph meta tags

### 4. Security, PWA & DevOps
- CSRF verification across forms and JSON APIs
- Organizer ownership authorization (`access.php`)
- Persistent login rate limiting (`login_attempts`) + `session_regenerate_id()`
- Hashed, single-use password reset tokens (`forgot_password.php`, `reset_password.php`) via Resend/Brevo HTTPS email APIs
- Optional Cloudinary cloud photo uploads & MIME validation
- PWA Service Worker (`sw.js`), Web Push/Browser Match Alerts (`js/match_alerts.js`), install banner, and mobile bottom navigation
- Docker containerization (`Dockerfile`), Render auto-deploy (`render.yaml`), `/api/health.php` uptime probe, GitHub Actions CI lint + smoke test, and scheduled DB backup workflow

---

## Technical Stack

| Layer | Technologies |
|---|---|
| **Backend** | PHP 8.2 (strict types), PDO / MySQLi, Server-Sent Events (SSE), Apache2 |
| **Database** | MySQL / TiDB (23 normalized tables, 11 migrations, UTF8MB4) |
| **3D & Visualization** | Three.js, GSAP, Chart.js, HTML5 Canvas, Web Audio API, Web Speech API |
| **Frontend & PWA** | Bootstrap 5.3, Outfit + Inter Typography, FontAwesome 6, Service Worker, Manifest |
| **Integrations** | Cloudinary (Uploads), Resend / Brevo (Email), Razorpay (HMAC Webhooks) |
| **DevOps & CI** | Docker, Render, GitHub Actions (PHP Lint, Smoke Tests, Daily DB Backup) |

---

## API Surface (`/api/`)

| Endpoint | Type | Purpose |
|---|---|---|
| `api/match_stream.php` | SSE | Hash-diffed real-time match state stream |
| `api/auction_stream.php` | SSE | Real-time auction budgets, lots, shot clock & SOLD sync |
| `api/ball_entry.php` | POST | Authenticated ball-by-ball recording with spatial coordinates |
| `api/match_state.php` | GET | Full live scoreboard snapshot JSON |
| `api/wagon_wheel.php` | GET | Shot angles, distances & pitch impact coordinates |
| `api/player_stats.php` | GET | Aggregated player performance metrics & points |
| `api/get_team_players.php` | GET | Roster lookup for scorers & organizers |
| `api/reactions.php` | GET/POST | Spectator live emoji reactions & match winner polls |
| `api/razorpay_webhook.php` | Webhook | HMAC-SHA256 verified payment status callback |
| `api/health.php` | GET | Uptime probe checking PHP runtime, DB & writable uploads |

---

## Development Timeline (79+ Commits)

1. **May 2026 — Foundation & Deployment:** Initial commit, Docker setup, MySQL schema & charset fixes, organizer dashboard, and match setup workflows.
2. **Dec 16–17, 2026 — 3D Scoreboard & Live Sync:** Responsive 3D scoreboard across devices, pitch running & boundary animations, live scoreboard-to-leaderboard/MoM sync.
3. **Dec 21, 2026 — Major Platform Upgrades (Rounds 1–5):** Unified scoring rules engine, SSE streaming & offline PWA, points table/NRR, OBS overlays, share cards, wagon wheel, fixture generator, ball editor/DLS, auction room, H2H & records, `.htaccess` hardening, Resend/Brevo mailer, 3D stadium overhaul (turf, bowl, roof trusses, umpires, sunset/night, jersey numbers), Razorpay webhooks, CI smoke tests, and broadcast dark UI redesign (`Outfit` + `Inter`).
4. **Dec 22, 2026 — Fantasy XI, Live Auction TV & Polish:** Fantasy XI with Captain/VC multipliers & private friend leagues, H2H pitch heatmap, SSE Auction TV with shot clock, PDF match reports, 1-click demo seeder, 1080×1080 player cards, OpenGraph tags, lightweight navbar logo & PWA cache v7.

---

## Resume-Ready Bullet Points

- Architected and deployed **CricketPoints** (`PHP 8.2`, `MySQL`, `Three.js`, `GSAP`, `Docker`, `Render`), an end-to-end live cricket scoring and tournament platform spanning **119 source files**, **23 normalized database tables**, and **10 API/SSE endpoints**.
- Built a **3,105-line Three.js 3D stadium engine** featuring Day/Sunset/Night lighting, articulated players/umpires, physics-driven shot replays from tapped pitch/wagon coordinates, and Web Speech voice commentary.
- Implemented **hash-diffed Server-Sent Events (SSE)** for real-time match scoreboards and live player auctions alongside an **offline-first PWA scoring queue** and Service Worker caching.
- Engineered a **configurable points rules engine** (`Classic`, `Dream11`, `T10 Blitz`, `Gully`) powering **Fantasy XI contests**, private invite-code leagues, DLS par targets, NRR standings, and automated **CI smoke tests** via GitHub Actions.
- Hardened production security with CSRF protection across forms/APIs, persistent login rate limiting, organizer ownership authorization, hashed single-use password reset tokens, MIME-verified cloud uploads, and HMAC-SHA256 webhook verification.
