<?php
declare(strict_types=1);

/**
 * Razorpay Webhook Endpoint (HMAC-SHA256 verified)
 * Configure RAZORPAY_WEBHOOK_SECRET in Render Environment Variables to activate.
 */

require_once __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=utf-8');

$secret = (string)env('RAZORPAY_WEBHOOK_SECRET', '');
if ($secret === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Webhook secret not configured.']);
    exit;
}

$rawBody = (string)file_get_contents('php://input');
$signature = (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
$expected = hash_hmac('sha256', $rawBody, $secret);

if ($signature === '' || !hash_equals($expected, $signature)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid signature.']);
    exit;
}

$event = json_decode($rawBody, true);
if (!is_array($event)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON payload.']);
    exit;
}

$eventType = (string)($event['event'] ?? '');
if ($eventType === 'payment.captured') {
    $payment = $event['payload']['payment']['entity'] ?? [];
    $notes = is_array($payment['notes'] ?? null) ? $payment['notes'] : [];
    $txId = (string)($payment['id'] ?? '');
    $purpose = (string)($notes['purpose'] ?? '');

    try {
        $pdo = db();
        if ($purpose === 'organizer_membership' && !empty($notes['user_id'])) {
            $pdo->prepare('UPDATE users SET is_paid_member = 1 WHERE id = :id')
                ->execute([':id' => (int)$notes['user_id']]);
        } elseif ($purpose === 'tournament_registration' && !empty($notes['registration_id'])) {
            $pdo->prepare("UPDATE tournament_registrations SET status = 'approved', payment_status = 'paid', payment_method = 'razorpay', payment_tx_id = :tx WHERE id = :id")
                ->execute([':tx' => $txId, ':id' => (int)$notes['registration_id']]);
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Database update failed.']);
        exit;
    }
}

echo json_encode(['ok' => true]);
