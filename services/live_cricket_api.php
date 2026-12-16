<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';

/**
 * External Real-World Cricket Live Scores Service (CricketData.org / CricAPI)
 * Uses DB caching so client auto-refresh stays within API rate limits.
 */

function ensure_external_cache_table(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS external_api_cache (
                cache_key VARCHAR(120) NOT NULL,
                payload LONGTEXT NOT NULL,
                expires_at DATETIME NOT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (cache_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Throwable $e) {
        // Ignore if permissions prevent DDL
    }
}

function get_cached_api_payload(PDO $pdo, string $cacheKey, bool $allowExpired = false): ?array
{
    try {
        ensure_external_cache_table($pdo);
        $sql = $allowExpired
            ? "SELECT payload, expires_at FROM external_api_cache WHERE cache_key = :k LIMIT 1"
            : "SELECT payload, expires_at FROM external_api_cache WHERE cache_key = :k AND expires_at > NOW() LIMIT 1";
        $st = $pdo->prepare($sql);
        $st->execute([':k' => $cacheKey]);
        $row = $st->fetch();
        if (!$row || empty($row['payload'])) {
            return null;
        }
        $decoded = json_decode((string)$row['payload'], true);
        return is_array($decoded) ? $decoded : null;
    } catch (Throwable $e) {
        return null;
    }
}

function save_cached_api_payload(PDO $pdo, string $cacheKey, array $payload, int $ttlSeconds): void
{
    try {
        ensure_external_cache_table($pdo);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + max(5, $ttlSeconds));
        $st = $pdo->prepare("
            INSERT INTO external_api_cache (cache_key, payload, expires_at)
            VALUES (:k, :p, :exp)
            ON DUPLICATE KEY UPDATE
                payload = VALUES(payload),
                expires_at = VALUES(expires_at)
        ");
        $st->execute([
            ':k' => $cacheKey,
            ':p' => json_encode($payload),
            ':exp' => $expiresAt,
        ]);
    } catch (Throwable $e) {
        // Non-fatal
    }
}

function http_get_json(string $url, int $timeoutSeconds = 10): ?array
{
    $raw = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (is_string($res) && $code >= 200 && $code < 300) {
                $raw = $res;
            }
        }
    }

    if ($raw === null && ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeoutSeconds,
                'header' => "Accept: application/json\r\n",
            ],
        ]);
        $res = @file_get_contents($url, false, $ctx);
        if (is_string($res)) {
            $raw = $res;
        }
    }

    if ($raw === null) {
        return null;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function classify_cricket_league(string $name, string $series = ''): string
{
    $haystack = strtolower($name . ' ' . $series);
    if (
        strpos($haystack, 'ipl') !== false ||
        strpos($haystack, 'indian premier league') !== false ||
        strpos($haystack, 'bbl') !== false ||
        strpos($haystack, 'big bash') !== false ||
        strpos($haystack, 'psl') !== false ||
        strpos($haystack, 'cpl') !== false ||
        strpos($haystack, 'sa20') !== false ||
        strpos($haystack, 'ilt20') !== false ||
        strpos($haystack, 'the hundred') !== false ||
        strpos($haystack, 'mlc') !== false ||
        strpos($haystack, 'wpl') !== false
    ) {
        return 'league';
    }

    $intlTeams = [
        'india', 'australia', 'england', 'pakistan', 'south africa', 'new zealand',
        'sri lanka', 'bangladesh', 'west indies', 'afghanistan', 'ireland', 'zimbabwe',
        'icc', 'world cup', 'champions trophy', 'ashes', 'border-gavaskar'
    ];
    foreach ($intlTeams as $kw) {
        if (strpos($haystack, $kw) !== false) {
            return 'international';
        }
    }

    return 'other';
}

function normalize_cricapi_match(array $m): array
{
    $name = (string)($m['name'] ?? 'Cricket Match');
    $series = (string)($m['series'] ?? ($m['series_id'] ?? ''));
    $matchType = strtoupper((string)($m['matchType'] ?? 'T20'));
    $started = (bool)($m['matchStarted'] ?? false);
    $ended = (bool)($m['matchEnded'] ?? false);

    $teamInfo = [];
    if (is_array($m['teamInfo'] ?? null)) {
        foreach ($m['teamInfo'] as $ti) {
            if (!is_array($ti)) continue;
            $teamInfo[] = [
                'name' => (string)($ti['name'] ?? ''),
                'shortname' => (string)($ti['shortname'] ?? ''),
                'img' => (string)($ti['img'] ?? ''),
            ];
        }
    }

    $teams = is_array($m['teams'] ?? null) ? array_values($m['teams']) : [];
    $scores = [];
    if (is_array($m['score'] ?? null)) {
        foreach ($m['score'] as $sc) {
            if (!is_array($sc)) continue;
            $scores[] = [
                'inning' => (string)($sc['inning'] ?? 'Innings'),
                'r' => (int)($sc['r'] ?? 0),
                'w' => (int)($sc['w'] ?? 0),
                'o' => (string)($sc['o'] ?? '0'),
            ];
        }
    }

    return [
        'id' => (string)($m['id'] ?? ''),
        'name' => $name,
        'series' => $series,
        'category' => classify_cricket_league($name, $series),
        'match_type' => $matchType,
        'status' => (string)($m['status'] ?? ($started ? 'In Progress' : 'Scheduled')),
        'venue' => (string)($m['venue'] ?? ''),
        'date' => (string)($m['date'] ?? date('Y-m-d')),
        'is_live' => ($started && !$ended),
        'is_completed' => $ended,
        'teams' => $teams,
        'team_info' => $teamInfo,
        'scores' => $scores,
    ];
}

function get_demo_world_matches(): array
{
    $today = date('Y-m-d');
    return [
        [
            'id' => 'demo-ind-aus',
            'name' => 'India vs Australia, 3rd T20I',
            'series' => 'Australia Tour of India (Showcase)',
            'category' => 'international',
            'match_type' => 'T20',
            'status' => 'India need 24 runs in 12 balls',
            'venue' => 'Wankhede Stadium, Mumbai',
            'date' => $today,
            'is_live' => true,
            'is_completed' => false,
            'teams' => ['India', 'Australia'],
            'team_info' => [
                ['name' => 'India', 'shortname' => 'IND', 'img' => ''],
                ['name' => 'Australia', 'shortname' => 'AUS', 'img' => ''],
            ],
            'scores' => [
                ['inning' => 'Australia Inning 1', 'r' => 196, 'w' => 5, 'o' => '20'],
                ['inning' => 'India Inning 1', 'r' => 173, 'w' => 4, 'o' => '18'],
            ],
        ],
        [
            'id' => 'demo-ipl-rcb-csk',
            'name' => 'Royal Challengers Bengaluru vs Chennai Super Kings',
            'series' => 'Indian Premier League (IPL Showcase)',
            'category' => 'league',
            'match_type' => 'T20',
            'status' => 'RCB opt to bat • 14.3 Ov',
            'venue' => 'M.Chinnaswamy Stadium, Bengaluru',
            'date' => $today,
            'is_live' => true,
            'is_completed' => false,
            'teams' => ['Royal Challengers Bengaluru', 'Chennai Super Kings'],
            'team_info' => [
                ['name' => 'Royal Challengers Bengaluru', 'shortname' => 'RCB', 'img' => ''],
                ['name' => 'Chennai Super Kings', 'shortname' => 'CSK', 'img' => ''],
            ],
            'scores' => [
                ['inning' => 'RCB Inning 1', 'r' => 148, 'w' => 3, 'o' => '14.3'],
            ],
        ],
        [
            'id' => 'demo-eng-sa',
            'name' => 'England vs South Africa, 2nd ODI',
            'series' => 'ICC ODI Series (Showcase)',
            'category' => 'international',
            'match_type' => 'ODI',
            'status' => 'England won by 4 wickets',
            'venue' => 'Lord\'s, London',
            'date' => $today,
            'is_live' => false,
            'is_completed' => true,
            'teams' => ['England', 'South Africa'],
            'team_info' => [
                ['name' => 'England', 'shortname' => 'ENG', 'img' => ''],
                ['name' => 'South Africa', 'shortname' => 'SA', 'img' => ''],
            ],
            'scores' => [
                ['inning' => 'South Africa Inning 1', 'r' => 274, 'w' => 8, 'o' => '50'],
                ['inning' => 'England Inning 1', 'r' => 278, 'w' => 6, 'o' => '48.2'],
            ],
        ],
        [
            'id' => 'demo-ipl-mi-kkr',
            'name' => 'Mumbai Indians vs Kolkata Knight Riders',
            'series' => 'Indian Premier League (IPL Showcase)',
            'category' => 'league',
            'match_type' => 'T20',
            'status' => 'Match starts at 19:30 IST',
            'venue' => 'Eden Gardens, Kolkata',
            'date' => $today,
            'is_live' => false,
            'is_completed' => false,
            'teams' => ['Mumbai Indians', 'Kolkata Knight Riders'],
            'team_info' => [
                ['name' => 'Mumbai Indians', 'shortname' => 'MI', 'img' => ''],
                ['name' => 'Kolkata Knight Riders', 'shortname' => 'KKR', 'img' => ''],
            ],
            'scores' => [],
        ],
    ];
}

function get_demo_world_scorecard(string $matchId): array
{
    $matches = get_demo_world_matches();
    $selected = $matches[0];
    foreach ($matches as $m) {
        if ($m['id'] === $matchId) {
            $selected = $m;
            break;
        }
    }

    return [
        'is_demo' => true,
        'match' => $selected,
        'innings_cards' => [
            [
                'inning' => $selected['scores'][0]['inning'] ?? 'Innings 1',
                'batting' => [
                    ['batsman' => ['name' => 'Opening Batter 1'], 'r' => 64, 'b' => 38, '4s' => 7, '6s' => 3, 'sr' => 168.42, 'dismissal-text' => 'c Fielder b Bowler'],
                    ['batsman' => ['name' => 'Opening Batter 2'], 'r' => 48, 'b' => 31, '4s' => 5, '6s' => 2, 'sr' => 154.84, 'dismissal-text' => 'not out'],
                    ['batsman' => ['name' => 'Middle Order 3'], 'r' => 36, 'b' => 19, '4s' => 3, '6s' => 2, 'sr' => 189.47, 'dismissal-text' => 'not out'],
                ],
                'bowling' => [
                    ['bowler' => ['name' => 'Strike Bowler 1'], 'o' => '4', 'm' => 0, 'r' => 31, 'w' => 2, 'eco' => 7.75],
                    ['bowler' => ['name' => 'Spinner 2'], 'o' => '4', 'm' => 0, 'r' => 28, 'w' => 1, 'eco' => 7.00],
                ],
            ],
        ],
    ];
}

function fetch_world_live_matches(bool $forceRefresh = false): array
{
    $apiKey = trim((string)env_any(['CRICKET_API_KEY', 'CRICAPI_KEY', 'CRICKETDATA_API_KEY'], ''));
    if ($apiKey === '') {
        return [
            'ok' => true,
            'is_demo' => true,
            'is_stale' => false,
            'provider' => 'showcase',
            'updated_at' => gmdate('c'),
            'matches' => get_demo_world_matches(),
        ];
    }

    $pdo = db();
    $cacheKey = 'world_current_matches_v1';

    if (!$forceRefresh) {
        $cached = get_cached_api_payload($pdo, $cacheKey, false);
        if ($cached !== null) {
            return $cached;
        }
    }

    $url = 'https://api.cricapi.com/v1/currentMatches?apikey=' . urlencode($apiKey) . '&offset=0';
    $resp = http_get_json($url, 10);

    if ($resp && (($resp['status'] ?? '') === 'success') && is_array($resp['data'] ?? null)) {
        $normalized = array_map('normalize_cricapi_match', $resp['data']);
        usort($normalized, static function (array $a, array $b): int {
            if ($a['is_live'] !== $b['is_live']) {
                return $a['is_live'] ? -1 : 1;
            }
            return strcmp($b['date'], $a['date']);
        });

        $payload = [
            'ok' => true,
            'is_demo' => false,
            'is_stale' => false,
            'provider' => 'cricketdata',
            'updated_at' => gmdate('c'),
            'matches' => $normalized,
        ];
        save_cached_api_payload($pdo, $cacheKey, $payload, 45);
        return $payload;
    }

    $stale = get_cached_api_payload($pdo, $cacheKey, true);
    if ($stale !== null) {
        $stale['is_stale'] = true;
        return $stale;
    }

    return [
        'ok' => false,
        'is_demo' => true,
        'is_stale' => false,
        'provider' => 'showcase',
        'error' => is_array($resp) ? (string)($resp['reason'] ?? 'Unable to fetch live cricket feed.') : 'Live cricket feed temporarily unreachable.',
        'updated_at' => gmdate('c'),
        'matches' => get_demo_world_matches(),
    ];
}

function fetch_world_match_scorecard(string $matchId): array
{
    $matchId = trim($matchId);
    $apiKey = trim((string)env_any(['CRICKET_API_KEY', 'CRICAPI_KEY', 'CRICKETDATA_API_KEY'], ''));

    if ($apiKey === '' || strpos($matchId, 'demo-') === 0) {
        return get_demo_world_scorecard($matchId);
    }

    $pdo = db();
    $cacheKey = 'world_scorecard_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $matchId);
    $cached = get_cached_api_payload($pdo, $cacheKey, false);
    if ($cached !== null) {
        return $cached;
    }

    $url = 'https://api.cricapi.com/v1/match_scorecard?apikey=' . urlencode($apiKey) . '&id=' . urlencode($matchId);
    $resp = http_get_json($url, 10);

    if ($resp && (($resp['status'] ?? '') === 'success') && is_array($resp['data'] ?? null)) {
        $d = $resp['data'];
        $payload = [
            'is_demo' => false,
            'match' => normalize_cricapi_match($d),
            'innings_cards' => is_array($d['scorecard'] ?? null) ? $d['scorecard'] : [],
        ];
        save_cached_api_payload($pdo, $cacheKey, $payload, 20);
        return $payload;
    }

    $stale = get_cached_api_payload($pdo, $cacheKey, true);
    if ($stale !== null) {
        return $stale;
    }

    return [
        'is_demo' => false,
        'error' => is_array($resp) ? (string)($resp['reason'] ?? 'Scorecard unavailable right now.') : 'Scorecard request failed.',
        'match' => null,
        'innings_cards' => [],
    ];
}
