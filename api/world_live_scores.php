<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../services/live_cricket_api.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $action = (string)($_GET['action'] ?? 'list');

    if ($action === 'scorecard') {
        $matchId = trim((string)($_GET['id'] ?? ''));
        if ($matchId === '') {
            throw new InvalidArgumentException('Missing match ID.');
        }
        $data = fetch_world_match_scorecard($matchId);
        echo json_encode(['success' => true] + $data);
        exit;
    }

    $u = current_user();
    $isStaff = $u && in_array($u['role'] ?? '', ['admin', 'organizer'], true);
    $forceRefresh = $isStaff && (($_GET['refresh'] ?? '') === '1');

    $data = fetch_world_live_matches($forceRefresh);
    echo json_encode(['success' => true] + $data);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
    ]);
}
