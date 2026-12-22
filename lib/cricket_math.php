<?php
declare(strict_types=1);

/**
 * Pure, framework-free cricket calculation helpers.
 * Used by fantasy scoring, points table / NRR, DLS par score, and automated tests.
 */

/**
 * Convert balls bowled/faced into cricket over notation (e.g. 26 balls -> "4.2").
 */
function cp_balls_to_overs_display(int $balls): string
{
    $b = max(0, $balls);
    return intdiv($b, 6) . '.' . ($b % 6);
}

/**
 * Convert cricket over notation (e.g. 4.2 = 4 overs 2 balls) into total balls.
 */
function cp_overs_notation_to_balls(float $overs): int
{
    $safe = max(0.0, $overs);
    $whole = (int)floor($safe);
    $rem = (int)round(($safe - $whole) * 10);
    if ($rem >= 6) {
        $whole += intdiv($rem, 6);
        $rem = $rem % 6;
    }
    return ($whole * 6) + $rem;
}

/**
 * Convert total balls to decimal overs (e.g. 27 balls -> 4.5 overs).
 */
function cp_balls_to_decimal_overs(int $balls): float
{
    return max(0, $balls) / 6.0;
}

/**
 * Calculate Net Run Rate (NRR) from total runs/balls for and against.
 */
function cp_calculate_nrr(int $runsFor, int $ballsFor, int $runsAgainst, int $ballsAgainst): float
{
    if ($ballsFor <= 0 || $ballsAgainst <= 0) {
        return 0.0;
    }
    $forRate = $runsFor / ($ballsFor / 6.0);
    $againstRate = $runsAgainst / ($ballsAgainst / 6.0);
    return round($forRate - $againstRate, 3);
}

/**
 * Simplified DLS / Resource-curve par score for rain-shortened chases.
 * Returns target score (par + 1) and resource percentages.
 */
function cp_calculate_dls_target(
    int $team1Runs,
    int $team1MaxOvers,
    int $team2RevisedOvers,
    int $wicketsLost = 0
): array {
    $t1Overs = max(1, $team1MaxOvers);
    $t2Overs = max(1, min($t1Overs, $team2RevisedOvers));
    $w = max(0, min(9, $wicketsLost));

    // Exponential resource curve approximating standard DLS decay by overs & wickets in hand
    $oversRatio = $t2Overs / $t1Overs;
    $wicketsInHand = 10 - $w;
    $wicketFactor = pow($wicketsInHand / 10.0, 0.45);
    $t2Resource = min(1.0, pow($oversRatio, 0.78) * $wicketFactor);
    $par = (int)floor(max(0, $team1Runs) * $t2Resource);

    return [
        'par_score' => $par,
        'target' => $par + 1,
        'resource_pct' => round($t2Resource * 100.0, 1),
    ];
}

/**
 * Calculate Fantasy Team score with Captain (2x) and Vice-Captain (1.5x) multipliers.
 *
 * @param array<int,int|float> $playerPointsMap Map of player_id => base match points
 * @param array<int,int>       $squadPlayerIds  Selected player IDs in fantasy XI
 */
function cp_score_fantasy_team(
    array $playerPointsMap,
    array $squadPlayerIds,
    int $captainId,
    int $viceCaptainId
): array {
    $uniqueIds = array_values(array_unique(array_map('intval', $squadPlayerIds)));
    $total = 0.0;
    $breakdown = [];

    foreach ($uniqueIds as $pid) {
        $base = (float)($playerPointsMap[$pid] ?? 0.0);
        $mult = 1.0;
        $role = '';
        if ($pid === $captainId) {
            $mult = 2.0;
            $role = 'C';
        } elseif ($pid === $viceCaptainId) {
            $mult = 1.5;
            $role = 'VC';
        }
        $effective = round($base * $mult, 1);
        $total += $effective;
        $breakdown[$pid] = [
            'base' => $base,
            'multiplier' => $mult,
            'role' => $role,
            'points' => $effective,
        ];
    }

    return [
        'total_points' => round($total, 1),
        'breakdown' => $breakdown,
    ];
}

/**
 * Determine whether Fantasy XI edits should be locked for a match.
 * Locked once match status is live, completed, finished, or abandoned.
 */
function cp_is_fantasy_locked(string $matchStatus): bool
{
    $s = strtolower(trim($matchStatus));
    return in_array($s, ['live', 'in_progress', 'completed', 'finished', 'abandoned'], true);
}

/**
 * Generate a readable 6-character uppercase invite code for private Fantasy leagues.
 */
function cp_generate_league_code(int $length = 6): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < max(4, $length); $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}
