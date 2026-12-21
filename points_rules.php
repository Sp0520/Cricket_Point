<?php
declare(strict_types=1);

if (!function_exists('db')) {
    require_once __DIR__ . '/config.php';
}

/**
 * Unified Cricket Points Rules Engine
 * Supports presets ('classic', 'dream11', 't10_blitz', 'gully') and
 * admin-configurable per-tournament overrides stored in `scoring_rules`.
 */

function cp_scoring_presets(): array
{
    return [
        'classic' => [
            'label' => 'Classic Club',
            'description' => 'Balanced club scoring used as the default CricketPoints rule set.',
            'run' => 1,
            'four_bonus' => 4,
            'six_bonus' => 8,
            'wicket' => 10,
            'catch' => 6,
            'runout' => 6,
            'stumping' => 8,
            'maiden_over' => 12,
            'fifty_bonus' => 0,
            'hundred_bonus' => 0,
            'three_wkt_bonus' => 0,
            'five_wkt_bonus' => 0,
            'duck_penalty' => 0,
            'sr_bonus_enabled' => 0,
            'econ_bonus_enabled' => 0,
        ],
        'dream11' => [
            'label' => 'Fantasy T20 (Dream11)',
            'description' => 'Wicket-heavy fantasy rules with milestone, duck, strike rate & economy bonuses.',
            'run' => 1,
            'four_bonus' => 1,
            'six_bonus' => 2,
            'wicket' => 25,
            'catch' => 8,
            'runout' => 12,
            'stumping' => 12,
            'maiden_over' => 12,
            'fifty_bonus' => 8,
            'hundred_bonus' => 16,
            'three_wkt_bonus' => 8,
            'five_wkt_bonus' => 16,
            'duck_penalty' => -2,
            'sr_bonus_enabled' => 1,
            'econ_bonus_enabled' => 1,
        ],
        't10_blitz' => [
            'label' => 'T10 Blitz',
            'description' => 'Fast-paced short-format scoring rewarding boundaries and tight economy.',
            'run' => 1,
            'four_bonus' => 2,
            'six_bonus' => 4,
            'wicket' => 20,
            'catch' => 8,
            'runout' => 10,
            'stumping' => 10,
            'maiden_over' => 16,
            'fifty_bonus' => 10,
            'hundred_bonus' => 20,
            'three_wkt_bonus' => 10,
            'five_wkt_bonus' => 20,
            'duck_penalty' => -3,
            'sr_bonus_enabled' => 1,
            'econ_bonus_enabled' => 1,
        ],
        'gully' => [
            'label' => 'Gully / Box Cricket',
            'description' => 'Simple, exciting rules tailored for local box & gully tournaments.',
            'run' => 1,
            'four_bonus' => 2,
            'six_bonus' => 6,
            'wicket' => 15,
            'catch' => 8,
            'runout' => 8,
            'stumping' => 8,
            'maiden_over' => 15,
            'fifty_bonus' => 6,
            'hundred_bonus' => 12,
            'three_wkt_bonus' => 6,
            'five_wkt_bonus' => 12,
            'duck_penalty' => -1,
            'sr_bonus_enabled' => 0,
            'econ_bonus_enabled' => 0,
        ],
    ];
}

function cp_default_rules(): array
{
    $presets = cp_scoring_presets();
    return $presets['classic'];
}

function cp_get_scoring_rules(?int $tournamentId = null): array
{
    static $cache = [];
    $key = $tournamentId === null ? 'global' : ('t_' . $tournamentId);
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $defaults = cp_default_rules();
    $result = ['preset_name' => 'classic', 'rules' => $defaults, 'source' => 'default'];

    try {
        $pdo = db();
        $row = null;
        if ($tournamentId !== null && $tournamentId > 0) {
            $st = $pdo->prepare('SELECT preset_name, rules_json FROM scoring_rules WHERE tournament_id = :tid LIMIT 1');
            $st->execute([':tid' => $tournamentId]);
            $row = $st->fetch() ?: null;
            if ($row) {
                $result['source'] = 'tournament';
            }
        }
        if (!$row) {
            $st = $pdo->query('SELECT preset_name, rules_json FROM scoring_rules WHERE tournament_id IS NULL LIMIT 1');
            $row = $st ? ($st->fetch() ?: null) : null;
            if ($row) {
                $result['source'] = 'global';
            }
        }
        if ($row) {
            $decoded = json_decode((string)$row['rules_json'], true);
            if (is_array($decoded)) {
                $result['preset_name'] = (string)$row['preset_name'];
                $result['rules'] = array_merge($defaults, $decoded);
            }
        }
    } catch (Throwable $e) {
        // Fallback silently to default rules if table hasn't been migrated yet.
    }

    $cache[$key] = $result;
    return $result;
}

function cp_save_scoring_rules(?int $tournamentId, string $presetName, array $rules, ?int $userId = null): bool
{
    $pdo = db();
    $defaults = cp_default_rules();
    $clean = [];
    foreach ($defaults as $k => $defaultVal) {
        if (in_array($k, ['label', 'description'], true)) {
            continue;
        }
        $clean[$k] = isset($rules[$k]) ? (int)$rules[$k] : (int)$defaultVal;
    }

    $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
    if ($tournamentId === null || $tournamentId <= 0) {
        $st = $pdo->query('SELECT id FROM scoring_rules WHERE tournament_id IS NULL LIMIT 1');
        $existingId = $st ? $st->fetchColumn() : false;
        if ($existingId) {
            $upd = $pdo->prepare('UPDATE scoring_rules SET preset_name = :preset, rules_json = :json, updated_by_user_id = :uid WHERE id = :id');
            return $upd->execute([':preset' => $presetName, ':json' => $json, ':uid' => $userId, ':id' => (int)$existingId]);
        }
        $ins = $pdo->prepare('INSERT INTO scoring_rules (tournament_id, preset_name, rules_json, updated_by_user_id) VALUES (NULL, :preset, :json, :uid)');
        return $ins->execute([':preset' => $presetName, ':json' => $json, ':uid' => $userId]);
    }

    $st = $pdo->prepare('
        INSERT INTO scoring_rules (tournament_id, preset_name, rules_json, updated_by_user_id)
        VALUES (:tid, :preset, :json, :uid)
        ON DUPLICATE KEY UPDATE
            preset_name = VALUES(preset_name),
            rules_json = VALUES(rules_json),
            updated_by_user_id = VALUES(updated_by_user_id)
    ');
    return $st->execute([
        ':tid' => $tournamentId,
        ':preset' => $presetName,
        ':json' => $json,
        ':uid' => $userId,
    ]);
}

function cp_calculate_points_breakdown(array $stats, ?array $rules = null): array
{
    $r = $rules ?? cp_get_scoring_rules(null)['rules'];

    $runs = max(0, (int)($stats['runs'] ?? 0));
    $fours = max(0, (int)($stats['fours'] ?? 0));
    $sixes = max(0, (int)($stats['sixes'] ?? 0));
    $wickets = max(0, (int)($stats['wickets'] ?? 0));
    $catches = max(0, (int)($stats['catches'] ?? 0));
    $runouts = max(0, (int)($stats['runouts'] ?? 0));
    $stumpings = max(0, (int)($stats['stumpings'] ?? 0));
    $maidenOvers = max(0, (int)($stats['maiden_overs'] ?? 0));
    $ballsFaced = max(0, (int)($stats['balls_faced'] ?? 0));
    $ballsBowled = max(0, (int)($stats['balls_bowled'] ?? 0));
    $runsConceded = max(0, (int)($stats['runs_conceded'] ?? 0));
    $isOut = !empty($stats['is_out']);

    $batting = ($runs * (int)($r['run'] ?? 1))
        + ($fours * (int)($r['four_bonus'] ?? 4))
        + ($sixes * (int)($r['six_bonus'] ?? 8));

    $bonus = 0;
    if ($runs >= 100) {
        $bonus += (int)($r['hundred_bonus'] ?? 0);
    } elseif ($runs >= 50) {
        $bonus += (int)($r['fifty_bonus'] ?? 0);
    }
    if ($isOut && $runs === 0) {
        $bonus += (int)($r['duck_penalty'] ?? 0);
    }
    if (!empty($r['sr_bonus_enabled']) && $ballsFaced >= 15) {
        $sr = ($runs / $ballsFaced) * 100;
        if ($sr > 170) {
            $bonus += 6;
        } elseif ($sr >= 150) {
            $bonus += 4;
        } elseif ($sr >= 130) {
            $bonus += 2;
        }
    }

    $bowling = ($wickets * (int)($r['wicket'] ?? 10))
        + ($maidenOvers * (int)($r['maiden_over'] ?? 12));
    if ($wickets >= 5) {
        $bonus += (int)($r['five_wkt_bonus'] ?? 0);
    } elseif ($wickets >= 3) {
        $bonus += (int)($r['three_wkt_bonus'] ?? 0);
    }
    if (!empty($r['econ_bonus_enabled']) && $ballsBowled >= 6) {
        $econ = $runsConceded / ($ballsBowled / 6);
        if ($econ < 5) {
            $bonus += 6;
        } elseif ($econ < 6) {
            $bonus += 4;
        } elseif ($econ < 7) {
            $bonus += 2;
        }
    }

    $fielding = ($catches * (int)($r['catch'] ?? 6))
        + ($runouts * (int)($r['runout'] ?? 6))
        + ($stumpings * (int)($r['stumping'] ?? 8));

    $total = max(0, $batting + $bowling + $fielding + $bonus);

    return [
        'batting_pts' => $batting,
        'bowling_pts' => $bowling,
        'fielding_pts' => $fielding,
        'bonus_pts' => $bonus,
        'total_pts' => $total,
    ];
}
