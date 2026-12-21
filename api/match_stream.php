<?php
declare(strict_types=1);

/**
 * API: Server-Sent Events (SSE) Live Match Stream
 * Pushes match state updates only when the computed hash changes,
 * replacing rapid client polling with lightweight streaming.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../database/cricket_db.php';

@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
set_time_limit(0);

// Release session lock so concurrent requests aren't blocked while streaming
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

$match_id = (int)($_GET['match_id'] ?? 0);
$innings = (int)($_GET['innings'] ?? 1);
$maxDurationSec = 25; // Friendly for Apache/Render workers; EventSource auto-reconnects seamlessly

if ($match_id <= 0) {
    echo "event: error\n";
    echo 'data: ' . json_encode(['error' => 'Invalid match ID']) . "\n\n";
    @flush();
    exit;
}

echo "retry: 2000\n\n";
@flush();

function fetch_stream_payload(int $match_id, int $innings): ?array
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $pdo = db();

    $match = get_match_details($match_id);
    if (!$match) {
        return ['error' => 'Match not found'];
    }

    $score = get_match_score($match_id, $innings);
    $stCount = $pdo->prepare('SELECT COUNT(*) AS cnt, MAX(id) AS last_id FROM ball_by_ball WHERE match_id = :mid AND innings = :inn');
    $stCount->execute([':mid' => $match_id, ':inn' => $innings]);
    $meta = $stCount->fetch() ?: ['cnt' => 0, 'last_id' => 0];

    $stLatest = $pdo->prepare('SELECT id, runs_off_bat, extras, extra_type, is_wicket, wicket_type, total_runs FROM ball_by_ball WHERE match_id = :mid AND innings = :inn ORDER BY id DESC LIMIT 1');
    $stLatest->execute([':mid' => $match_id, ':inn' => $innings]);
    $latestBall = $stLatest->fetch() ?: null;

    $gullySig = !empty($match['gully_state']) ? md5((string)$match['gully_state']) : '';
    $signature = md5(json_encode([
        $meta['cnt'],
        $meta['last_id'],
        $score['total_runs'] ?? 0,
        $score['wickets'] ?? 0,
        $match['status'] ?? '',
        $match['current_innings'] ?? 1,
        $match['field_setup'] ?? 'normal',
        $gullySig,
    ]));

    return [
        'signature' => $signature,
        'match_id' => $match_id,
        'innings' => $innings,
        'status' => $match['status'] ?? 'setup',
        'runs' => (int)($score['total_runs'] ?? 0),
        'wickets' => (int)($score['wickets'] ?? 0),
        'ball_count' => (int)($meta['cnt'] ?? 0),
        'last_ball' => $latestBall,
        'field_setup' => $match['field_setup'] ?? 'normal',
        'ts' => time(),
    ];
}

$started = time();
$lastSig = '';

while (time() - $started < $maxDurationSec) {
    if (connection_aborted()) {
        break;
    }

    try {
        $payload = fetch_stream_payload($match_id, $innings);
        if ($payload !== null) {
            if (isset($payload['error'])) {
                echo "event: error\n";
                echo 'data: ' . json_encode($payload) . "\n\n";
                @flush();
                break;
            }
            if ($payload['signature'] !== $lastSig) {
                $lastSig = $payload['signature'];
                echo "event: update\n";
                echo 'data: ' . json_encode($payload) . "\n\n";
            } else {
                // Keep-alive comment so proxies keep the stream open
                echo ": ping\n\n";
            }
            @flush();
        }
    } catch (Throwable $e) {
        echo "event: error\n";
        echo 'data: ' . json_encode(['error' => $e->getMessage()]) . "\n\n";
        @flush();
        break;
    }

    sleep(2);
}
