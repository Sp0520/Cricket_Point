<?php
declare(strict_types=1);

if (!function_exists('env')) {
    require_once __DIR__ . '/config.php';
}

/**
 * Transactional Email Helper
 * Supports Resend API (RESEND_API_KEY), Brevo API (BREVO_API_KEY),
 * and falls back cleanly to PHP's native mail() for local environments.
 */
function cp_send_email(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): bool
{
    $toEmail = trim($toEmail);
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $fromEmail = (string)env('MAIL_FROM_EMAIL', 'no-reply@cricketpoints.local');
    $fromName = (string)env('MAIL_FROM_NAME', APP_NAME);
    $html = $htmlBody ?? ('<pre style="font-family:system-ui,sans-serif;white-space:pre-wrap;">' . htmlspecialchars($textBody, ENT_QUOTES, 'UTF-8') . '</pre>');

    // 1. Resend HTTP API (recommended on Render where SMTP port 25 is blocked)
    $resendKey = (string)env('RESEND_API_KEY', '');
    if ($resendKey !== '') {
        $payload = json_encode([
            'from' => "{$fromName} <{$fromEmail}>",
            'to' => [$toEmail],
            'subject' => $subject,
            'text' => $textBody,
            'html' => $html,
        ]);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Authorization: Bearer {$resendKey}\r\nContent-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => 8,
                'ignore_errors' => true,
            ],
        ]);
        $resp = @file_get_contents('https://api.resend.com/emails', false, $ctx);
        return $resp !== false && strpos($resp, '"id"') !== false;
    }

    // 2. Brevo (Sendinblue) HTTP API
    $brevoKey = (string)env('BREVO_API_KEY', '');
    if ($brevoKey !== '') {
        $payload = json_encode([
            'sender' => ['name' => $fromName, 'email' => $fromEmail],
            'to' => [['email' => $toEmail]],
            'subject' => $subject,
            'textContent' => $textBody,
            'htmlContent' => $html,
        ]);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "api-key: {$brevoKey}\r\nContent-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => 8,
                'ignore_errors' => true,
            ],
        ]);
        $resp = @file_get_contents('https://api.brevo.com/v3/smtp/email', false, $ctx);
        return $resp !== false && strpos($resp, 'messageId') !== false;
    }

    // 3. Native PHP mail() fallback
    $headers = "From: {$fromName} <{$fromEmail}>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    return @mail($toEmail, $subject, $textBody, $headers);
}
