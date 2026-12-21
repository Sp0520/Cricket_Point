<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        $err = 'Invalid CSRF token. Please refresh and try again.';
    } else {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = 'Please enter a valid email address.';
        } else {
            try {
                $pdo = db();
                $st = $pdo->prepare('SELECT id, email FROM users WHERE email = :e LIMIT 1');
                $st->execute([':e' => $email]);
                $u = $st->fetch();
                if ($u) {
                    $rawToken = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $rawToken);
                    $expires = gmdate('Y-m-d H:i:s', time() + 3600);
                    $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (:uid, :hash, :exp)')
                        ->execute([':uid' => (int)$u['id'], ':hash' => $tokenHash, ':exp' => $expires]);

                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                    $resetUrl = "{$scheme}://{$host}/" . ltrim(url_for("reset_password.php?token={$rawToken}"), '/');
                    // Send via Resend/Brevo HTTP API if configured, otherwise native mail().
                    cp_send_email($email, APP_NAME . ' Password Reset', "Reset your password within 1 hour:\n{$resetUrl}");
                }
                $msg = 'If an account matches that email, a password reset link has been generated and sent (expires in 1 hour).';
            } catch (Throwable $e) {
                $err = 'Password reset service requires running the latest DB migration (run_migration.php).';
            }
        }
    }
}

require_once __DIR__ . '/header.php';
?>
<div class="row justify-content-center">
  <div class="col-lg-6 col-xl-5">
    <div class="cp-card p-4 p-md-5">
      <h2 class="fw-bold mb-1">Forgot Password</h2>
      <div class="cp-muted mb-4">Enter your registered email to receive a single-use reset link.</div>
      <?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
      <?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>
      <form method="post" class="row g-3">
        <?= csrf_field() ?>
        <div class="col-12">
          <label class="form-label">Email Address</label>
          <input class="form-control" type="email" name="email" required placeholder="you@example.com">
        </div>
        <div class="col-12 d-grid">
          <button class="btn btn-cp btn-lg" type="submit">Send Reset Link</button>
        </div>
        <div class="col-12 text-center"><a href="login.php">Back to Login</a></div>
      </form>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/footer.php'; ?>
