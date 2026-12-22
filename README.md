# Cricket Points Management System (CPMS)

A full-featured, broadcast-style cricket scoring, tournament management, auction, analytics, and fantasy points platform powered by PHP 8.2, MySQL, Three.js, GSAP, Chart.js, Bootstrap 5, and PWA offline support.

🔗 **Live Link:** [https://cricket-point.onrender.com](https://cricket-point.onrender.com)

---

## 🌟 Key Features

### 1. Realistic 3D Live Stadium (`match_scoreboard.php`, `js/cricket_field.js`)
* **Broadcast Stadium:** Checkered mowed turf with roughness map, 5-strip central square, bump-mapped clay pitch with footmarks, rounded blue/white Toblerone boundary cushions, 2 team dugouts, stepped seating bowl texture, 24 cantilevered steel roof trusses, tension canopy roof, floodlight bloom halos, moon & clouds.
* **Day / Sunset / Night Modes:** Cycle between bright Day, Golden Hour Sunset, and floodlit Night.
* **Articulated Players & Umpires:** Batsmen/wicketkeeper helmets with grilles, pads, jersey numbers on backs, and 2 umpires with animated signals (**SIX**, **FOUR**, **OUT**, **WIDE**).
* **Real Shot Physics & Highlights:** Reads tapped `shot_angle`, `shot_distance`, `pitch_x`, and `pitch_y` coordinates; includes **Replay Ball**, **Last 6 Reel**, camera shake on big moments, speed radar readout, Stadium Audio FX, and Web Speech API voice commentary.
* **Live Analytics & Fan Zone:** SSE live stream (`api/match_stream.php`), Win Probability bar, Powerplay/Middle/Death phase breakdown, Fall of Wickets pills, Worm & Run Rate charts, floating fan reactions, and live winner poll.

### 2. Scoring, Tournament & Auction Suite
* **Live Scoring + Wagon Pad (`admin/scoring/live_scoring.php`):** Keyboard shortcuts (`0–6`, `W`, `U`, `R`), one-tap shot & pitch coordinate pad, and offline ball queue (`js/offline_queue.js`).
* **Real-Time Unified Engine:** Both `live_scoring.php` and `live_score_board.php` sync deliveries into `ball_by_ball` (plus `migrate_gully_to_bbb.php` for older gully matches).
* **Ball Editor, DLS & Super Over (`ball_editor.php`):** Edit/delete any past delivery with automatic recalculation, rain-shortened target calculator, and 1-over Super Over launcher.
* **Tournament Management:** Auto Fixture Generator (`fixture_generator.php`), Multi-Team Squads (`tournament_squads.php`), Points Table / NRR / Projected Knockout Bracket (`points_table.php`), and Public Tournament Hub (`tournament.php`).
* **Player Auction (`auction_room.php` & `auction_tv.php`):** Purse-based bidding room with auto-squad assignment, real-time **SSE live stream** (`api/auction_stream.php`), 30s shot clock countdown, Web Audio gavel chime, and dramatic **SOLD!** broadcast overlay.
* **Fantasy XI, Season Leaderboard & Private Leagues (`fantasy.php`):** Pick up to 11 players per match, assign Captain (**2×**) and Vice-Captain (**1.5×**), auto-lock on `live`/`completed` matches (with Admin override), create/join private friend leagues via 6-char invite codes, and climb global or league standings.
* **1-Click Showcase Seeder (`admin_seed_demo.php`):** Seeds a realistic tournament with 4 teams, 24 players, spatial shots/pitch heatmaps, auction pools, and unlocked Fantasy fixtures.
* **Shareable Player Stat Card (`player_card.php`):** 1080×1080 PNG career card alongside OpenGraph preview tags in `header.php`.
* **Manhattan & Partnerships (`match_scoreboard.php`):** Color-coded runs-per-over Manhattan bars (wicket over outlines + big over highlights) and wicket-by-wicket partnership history bars.
* **Configurable Scoring Rules (`points_system.php`, `points_rules.php`):** Presets (**Classic Club**, **Dream11 Fantasy**, **T10 Blitz**, **Gully**) + per-tournament overrides + one-click **Recalculate Points**.

### 3. Analytics, Broadcast & Exports
* **Leaderboard & Caps (`leaderboard.php`):** Filter by tournament, MVP Points, Orange Cap, Purple Cap, Most Sixes, Best Strike Rate.
* **Records & Matchups:** `records.php`, `head_to_head.php` (phase splits, dismissal modes, shot wheel, bowling pitch heatmap & top rivalries), `compare_players.php` (Chart.js radar), `wagon_wheel.php`, and upgraded `player.php` (badges + Last-10 form chart).
* **Broadcast & Sharing:** Transparent **OBS/YouTube overlay** (`obs_overlay.php`), 1080×1080 **WhatsApp/Instagram PNG card** (`share_card.php`), printable A4 **PDF Match Report** (`match_report.php`), and formula-safe **CSV export** (`export.php`).

### 4. Security, PWA & CI
* CSRF tokens on forms and APIs, organizer match/tournament ownership checks, login rate limiting + `session_regenerate_id`, hashed single-use password resets (`forgot_password.php` / `reset_password.php`), MIME-verified photo uploads, `.htaccess` blocking sensitive files/folders, and CLI-only debug scripts.
* PWA service worker (`sw.js`), **Browser Match Alerts** (`js/match_alerts.js` for wickets/6s/4s), mobile bottom navigation bar, and Install App prompt.
* Shared math helpers (`lib/cricket_math.php`), health check (`api/health.php`), GitHub Actions PHP lint + expanded smoke tests (`.github/workflows/php-lint.yml`, `tests/smoke_test.php`), and optional daily DB backup workflow (`.github/workflows/db-backup.yml`). Legacy setup guides live in `docs/`.

---

## ⚙️ Environment Variables (Render / `.env`)

| Variable | Purpose |
|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` *(or `DATABASE_URL`)* | MySQL / TiDB connection |
| `CLOUDINARY_CLOUD_NAME` + `CLOUDINARY_UPLOAD_PRESET` *(or `CLOUDINARY_API_KEY` + `CLOUDINARY_API_SECRET`)* | Optional persistent cloud photo uploads |
| `RESEND_API_KEY` *(or `BREVO_API_KEY`)*, `MAIL_FROM_EMAIL`, `MAIL_FROM_NAME` | Optional HTTPS transactional email for password resets |
| `RAZORPAY_WEBHOOK_SECRET` | Optional HMAC-SHA256 verification for `api/razorpay_webhook.php` |

---

## 🚀 Setup & Verification

```bash
# Run pending DB migrations (CLI or visit /run_migration.php as Admin)
php run_migration.php

# Run automated smoke tests
php tests/smoke_test.php
```
