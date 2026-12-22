<?php
declare(strict_types=1);

/**
 * API: Server-Sent Events (SSE) Live Auction Stream
 * Pushes budgets, sold list, and pending lots whenever the DB state changes.
 */

require_once __DIR__ . '/../config.php';

@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', '0');
set_time_limit(0);

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

$tid = (int)($_GET['tournament_id'] ?? 0);
$maxDurationSec = 25;

if ($tid <= 0) {
    echo "event: error\n";
    echo 'data: ' . json_encode(['error' => 'Invalid tournament ID']) . "\n\n";
    @flush();
    exit;
}

echo "retry: 2500\n\n";
@flush();

function fetch_auction_payload(int $tid): array
{
    $pdo = db();
    $budgets = [];
    $sold = [];
    $pending = [];
    $liveState = null;

    $stB = $pdo->prepare('
        SELECT t.id AS team_id, t.team_name, ab.starting_purse, ab.remaining_purse, ab.max_players
        FROM auction_budgets ab
        JOIN teams t ON t.id = ab.team_id
        WHERE ab.tournament_id = :tid
        ORDER BY ab.remaining_purse DESC
    ');
    $stB->execute([':tid' => $tid]);
    $budgets = $stB->fetchAll() ?: [];

    $stS = $pdo->prepare("
        SELECT al.id AS lot_id, p.full_name, t.team_name, al.sold_price, al.updated_at
        FROM auction_lots al
        JOIN players p ON p.id = al.player_id
        LEFT JOIN teams t ON t.id = al.sold_team_id
        WHERE al.tournament_id = :tid AND al.status = 'sold'
        ORDER BY al.updated_at DESC, al.id DESC
        LIMIT 12
    ");
    $stS->execute([':tid' => $tid]);
    $sold = $stS->fetchAll() ?: [];

    $stP = $pdo->prepare("
        SELECT al.id AS lot_id, p.full_name, al.base_price
        FROM auction_lots al
        JOIN players p ON p.id = al.player_id
        WHERE al.tournament_id = :tid AND al.status = 'pending'
        ORDER BY al.id ASC
        LIMIT 12
    ");
    $stP->execute([':tid' => $tid]);
    $pending = $stP->fetchAll() ?: [];

    try {
        $stLs = $pdo->prepare('
            SELECT als.active_lot_id, als.current_bid, als.timer_ends_at,
                   t.team_name AS leading_team_name,
                   p.full_name AS active_player_name,
                   al.base_price AS active_base_price
            FROM auction_live_state als
            LEFT JOIN teams t ON t.id = als.leading_team_id
            LEFT JOIN auction_lots al ON al.id = als.active_lot_id
            LEFT JOIN players p ON p.id = al.player_id
            WHERE als.tournament_id = :tid
            LIMIT 1
        ');
        $stLs->execute([':tid' => $tid]);
        $liveState = $stLs->fetch() ?: null;
        if ($liveState && !empty($liveState['timer_ends_at'])) {
            $liveState['timer_remaining_sec'] = max(0, strtotime((string)$liveState['timer_ends_at']) - time());
        }
    } catch (Throwable $e) {
        $liveState = null;
    }

    $sig = md5(json_encode([$budgets, $sold, $pending, $liveState]));
    return [
        'signature' => $sig,
        'budgets' => $budgets,
        'sold' => $sold,
        'pending' => $pending,
        'live_state' => $liveState,
        'ts' => date('H:i:s'),
    ];
}

$started = time();
$lastSig = '';

while (time() - $started < $maxDurationSec) {
    if (connection_aborted()) {
        break;
    }

    try {
        $payload = fetch_auction_payload($tid);
        if ($payload['signature'] !== $lastSig) {
            $lastSig = $payload['signature'];
            echo "event: update\n";
            echo 'data: ' . json_encode($payload) . "\n\n";
        } else {
            echo ": ping\n\n";
        }
        @flush();
    } catch (Throwable $e) {
        echo "event: error\n";
        echo 'data: ' . json_encode(['error' => $e->getMessage()]) . "\n\n";
        @flush();
        break;
    }

    sleep(2);
}
