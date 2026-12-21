<?php
declare(strict_types=1);

/**
 * API: Live Spectator Reactions & Match Winner Polls
 */

require_once __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=utf-8');

$allowedReactions = ['four', 'six', 'wicket', 'fire', 'clap'];
$allowedChoices = ['team_a', 'team_b'];

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $matchId = (int)($_GET['match_id'] ?? $_POST['match_id'] ?? 0);
    if ($matchId <= 0) {
        throw new Exception('Invalid match ID');
    }

    if ($method === 'POST') {
        $action = (string)($_POST['action'] ?? 'react');
        if ($action === 'react') {
            $reaction = (string)($_POST['reaction'] ?? '');
            if (!in_array($reaction, $allowedReactions, true)) {
                throw new Exception('Invalid reaction');
            }
            $pdo->prepare('INSERT INTO match_reactions (match_id, reaction) VALUES (:mid, :r)')
                ->execute([':mid' => $matchId, ':r' => $reaction]);
            echo json_encode(['ok' => true, 'reaction' => $reaction]);
            exit;
        }
        if ($action === 'vote') {
            $choice = (string)($_POST['choice'] ?? '');
            if (!in_array($choice, $allowedChoices, true)) {
                throw new Exception('Invalid poll choice');
            }
            $voterKey = hash('sha256', session_id() . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
            $pdo->prepare('
                INSERT INTO match_poll_votes (match_id, voter_key, choice)
                VALUES (:mid, :vk, :ch)
                ON DUPLICATE KEY UPDATE choice = VALUES(choice)
            ')->execute([':mid' => $matchId, ':vk' => $voterKey, ':ch' => $choice]);
        }
    }

    // Return recent reaction counts & poll totals
    $sinceId = (int)($_GET['since_id'] ?? 0);
    $stR = $pdo->prepare('SELECT id, reaction FROM match_reactions WHERE match_id = :mid AND id > :sid ORDER BY id DESC LIMIT 25');
    $stR->execute([':mid' => $matchId, ':sid' => $sinceId]);
    $recent = $stR->fetchAll() ?: [];
    $latestId = $recent ? (int)$recent[0]['id'] : $sinceId;

    $stP = $pdo->prepare('SELECT choice, COUNT(*) AS cnt FROM match_poll_votes WHERE match_id = :mid GROUP BY choice');
    $stP->execute([':mid' => $matchId]);
    $poll = ['team_a' => 0, 'team_b' => 0];
    foreach ($stP->fetchAll() ?: [] as $row) {
        if (isset($poll[$row['choice']])) {
            $poll[$row['choice']] = (int)$row['cnt'];
        }
    }

    echo json_encode([
        'ok' => true,
        'latest_id' => $latestId,
        'reactions' => array_reverse($recent),
        'poll' => $poll,
    ]);
} catch (Throwable $e) {
    // Gracefully report empty if migration not yet run
    echo json_encode([
        'ok' => false,
        'latest_id' => 0,
        'reactions' => [],
        'poll' => ['team_a' => 0, 'team_b' => 0],
        'error' => $e->getMessage(),
    ]);
}
