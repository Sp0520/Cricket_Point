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

// 4. Required core files exist
$requiredFiles = [
    'config.php', 'auth.php', 'access.php', 'points_rules.php', 'points_system.php',
    'points_table.php', 'tournament.php', 'fixture_generator.php', 'auction_room.php',
    'auction_tv.php', 'ball_editor.php', 'records.php', 'head_to_head.php',
    'compare_players.php', 'wagon_wheel.php', 'obs_overlay.php', 'share_card.php',
    'api/health.php', 'api/match_stream.php', 'api/reactions.php', 'js/cricket_field.js',
];
$root = dirname(__DIR__);
foreach ($requiredFiles as $rf) {
    assert_eq(is_file($root . '/' . $rf), true, "File exists: {$rf}");
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
