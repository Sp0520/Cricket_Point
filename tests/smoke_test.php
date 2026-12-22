<?php
declare(strict_types=1);

/**
 * CLI Automated Smoke Tests for CricketPoints core math & security helpers.
 * Run: php tests/smoke_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found');
}

require_once dirname(__DIR__) . '/points_rules.php';
require_once dirname(__DIR__) . '/lib/cricket_math.php';

$passed = 0;
$failed = 0;

function assert_eq($actual, $expected, string $label): void
{
    global $passed, $failed;
    if ($actual === $expected) {
        echo "PASS: {$label}\n";
        $passed++;
    } else {
        echo "FAIL: {$label} (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
        $failed++;
    }
}

$presets = cp_scoring_presets();

// 1. Classic preset calculation
$classic = cp_calculate_points_breakdown([
    'runs' => 50, 'fours' => 4, 'sixes' => 2,
    'wickets' => 1, 'catches' => 1, 'runouts' => 0, 'stumpings' => 0, 'maiden_overs' => 0,
], $presets['classic']);
// 50*1 + 4*4 + 2*8 + 1*10 + 1*6 = 50 + 16 + 16 + 10 + 6 = 98
assert_eq($classic['total_pts'], 98, 'Classic preset points math');

// 2. Dream11 preset calculation with 50 bonus & SR bonus
$d11 = cp_calculate_points_breakdown([
    'runs' => 55, 'balls_faced' => 30, 'fours' => 5, 'sixes' => 3,
    'wickets' => 3, 'balls_bowled' => 24, 'runs_conceded' => 18,
    'catches' => 1, 'maiden_overs' => 1, 'is_out' => false,
], $presets['dream11']);
// Bat: 55 + 5 + 6 = 66; Bowl: 75 + 12 = 87; Field: 8
// Bonus: 50-bonus (8) + SR>170 (6) + 3W (8) + Econ 4.5<5 (6) = 28 -> Total 189
assert_eq($d11['batting_pts'], 66, 'Dream11 batting points');
assert_eq($d11['bowling_pts'], 87, 'Dream11 bowling points');
assert_eq($d11['fielding_pts'], 8, 'Dream11 fielding points');
assert_eq($d11['bonus_pts'], 28, 'Dream11 bonus points');
assert_eq($d11['total_pts'], 189, 'Dream11 total points');

// 3. Duck penalty floors cleanly at 0
$duck = cp_calculate_points_breakdown(['runs' => 0, 'is_out' => true], $presets['dream11']);
assert_eq($duck['total_pts'], 0, 'Duck penalty never drops below zero');

// 4. T10 Blitz & Gully presets exist and calculate
$t10 = cp_calculate_points_breakdown(['runs' => 30, 'balls_faced' => 15, 'fours' => 3, 'sixes' => 2], $presets['t10_blitz']);
assert_eq($t10['total_pts'] > 30, true, 'T10 Blitz preset calculates positive points');
$gully = cp_calculate_points_breakdown(['runs' => 20, 'sixes' => 2, 'wickets' => 1], $presets['gully']);
assert_eq($gully['total_pts'], 20 + 12 + 15, 'Gully preset points math');

// 5. Overs conversion & NRR math (lib/cricket_math.php)
assert_eq(cp_balls_to_overs_display(26), '4.2', 'Balls to overs display');
assert_eq(cp_overs_notation_to_balls(4.2), 26, 'Overs notation to balls');
assert_eq(cp_overs_notation_to_balls(1.8), 14, 'Overs notation normalizes overflow balls');
assert_eq(cp_balls_to_decimal_overs(27), 4.5, 'Balls to decimal overs');
assert_eq(cp_calculate_nrr(180, 120, 150, 120), 1.5, 'NRR positive calculation');
assert_eq(cp_calculate_nrr(100, 0, 100, 120), 0.0, 'NRR handles zero balls safely');

// 6. DLS par score math
$dlsFull = cp_calculate_dls_target(180, 20, 20, 0);
assert_eq($dlsFull['par_score'], 180, 'DLS full overs matches Team 1 score');
assert_eq($dlsFull['target'], 181, 'DLS full overs target is par + 1');
$dlsShort = cp_calculate_dls_target(180, 20, 10, 0);
assert_eq($dlsShort['par_score'] < 180 && $dlsShort['par_score'] > 80, true, 'DLS shortened target scales sensibly');
$dlsWkts = cp_calculate_dls_target(180, 20, 10, 5);
assert_eq($dlsWkts['par_score'] < $dlsShort['par_score'], true, 'DLS reduces par when wickets are lost');

// 7. Fantasy Team Captain (2x) and Vice-Captain (1.5x) scoring
$fx = cp_score_fantasy_team(
    [1 => 100, 2 => 60, 3 => 40, 4 => 20],
    [1, 2, 3, 4],
    1,
    2
);
// 100*2 + 60*1.5 + 40*1 + 20*1 = 200 + 90 + 40 + 20 = 350
assert_eq($fx['total_points'], 350.0, 'Fantasy Captain 2x & Vice-Captain 1.5x math');
assert_eq($fx['breakdown'][1]['role'], 'C', 'Fantasy captain role tagged');
assert_eq($fx['breakdown'][2]['role'], 'VC', 'Fantasy vice-captain role tagged');

// 8. Fantasy lock & private league invite code helpers
assert_eq(cp_is_fantasy_locked('scheduled'), false, 'Scheduled match allows Fantasy edits');
assert_eq(cp_is_fantasy_locked('setup'), false, 'Setup match allows Fantasy edits');
assert_eq(cp_is_fantasy_locked('live'), true, 'Live match locks Fantasy edits');
assert_eq(cp_is_fantasy_locked('completed'), true, 'Completed match locks Fantasy edits');
$lc = cp_generate_league_code(6);
assert_eq(strlen($lc), 6, 'League invite code has expected length');
assert_eq((bool)preg_match('/^[A-Z0-9]{6}$/', $lc), true, 'League invite code is uppercase alphanumeric');

// 8b. Fielding points (catches, runouts, stumpings) under Classic preset
$fielding = cp_calculate_points_breakdown([
    'runs' => 0, 'fours' => 0, 'sixes' => 0, 'wickets' => 0,
    'catches' => 2, 'runouts' => 1, 'stumpings' => 1, 'maiden_overs' => 0,
], $presets['classic']);
// 2*6 + 1*6 + 1*8 = 26
assert_eq($fielding['fielding_pts'], 26, 'Classic fielding points math (2C + 1RO + 1St)');
assert_eq($fielding['total_pts'], 26, 'Classic fielding total points');

// 9. Required core & new feature files exist
$requiredFiles = [
    'config.php', 'auth.php', 'access.php', 'points_rules.php', 'points_system.php',
    'points_table.php', 'tournament.php', 'fixture_generator.php', 'auction_room.php',
    'auction_tv.php', 'ball_editor.php', 'records.php', 'head_to_head.php',
    'compare_players.php', 'wagon_wheel.php', 'obs_overlay.php', 'share_card.php',
    'fantasy.php', 'match_report.php', 'player_card.php', 'admin_seed_demo.php',
    'lib/cricket_math.php', 'css/scoreboard.css', 'portfolio/index.html',
    'api/health.php', 'api/match_stream.php', 'api/auction_stream.php', 'api/reactions.php',
    'js/cricket_field.js', 'js/match_alerts.js', 'uploads/logo_nav.png',
];
$root = dirname(__DIR__);
foreach ($requiredFiles as $rf) {
    assert_eq(is_file($root . '/' . $rf), true, "File exists: {$rf}");
}
assert_eq(filesize($root . '/uploads/logo_nav.png') < 65536, true, 'Navbar logo is lightweight (<64KB)');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
