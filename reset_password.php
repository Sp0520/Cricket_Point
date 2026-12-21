<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        $err = 'Invalid CSRF token.';
    } else {
        $pass = (string)($_POST['password'] ?? '');
        $pass2 = (string)($_POST['password2'] ?? '');
        if ($token === '') {
            $err = 'Missing reset token.';
        } elseif ($pass !== $pass2) {
            $err = 'Passwords do not match.';
        } elseif (strlen($pass) < 8 || !preg_match('/[A-Z]/', $pass)) {
            $err = 'Password must be at least 8 characters and include an uppercase letter.';
        } else {
            try {
                $pdo = db();
                $hash = hash('sha256', $token);
                $st = $pdo->prepare('SELECT * FROM password_resets WHERE token_hash = :h AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() LIMIT 1');
                $st->execute([':h' => $hash]);
                $row = $st->fetch();
                if (!$row) {
                    $err = 'This reset link is invalid or has expired.';
                } else {
                    $newHash = password_hash($pass, PASSWORD_DEFAULT);
                    $pdo->beginTransaction();
                    $pdo->prepare('UPDATE users SET password_hash = :ph WHERE id = :uid')
                        ->execute([':ph' => $newHash, ':uid' => (int)$row['user_id']]);
                    $pdo->prepare('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE id = :id')
                        ->execute([':id' => (int)$row['id']]);
                    $pdo->commit();
                    $msg = 'Your password has been updated! You can now log in.';
                }
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
                $err = 'Unable to reset password right now.';
            }
        }
    }
}

require_once __DIR__ . '/header.php';
?>
<div class="row justify-content-center">
  <div class="col-lg-6 col-xl-5">
    <div class="cp-card p-4 p-md-5">
      <h2 class="fw-bold mb-1">Reset Password</h2>
      <div class="cp-muted mb-4">Choose a strong new password (8+ characters, 1 uppercase).</div>
      <?php if ($msg): ?>
        <div class="alert alert-success"><?= h($msg) ?> <a href="login.php" class="alert-link">Login now</a></div>
      <?php endif; ?>
      <?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>
      <?php if (!$msg): ?>
        <form method="post" class="row g-3">
          <?= csrf_field() ?>
          <input type="hidden" name="token" value="<?= h($token) ?>">
          <div class="col-12">
            <label class="form-label">New Password</label>
            <input class="form-control" type="password" name="password" minlength="8" required>
          </div>
          <div class="col-12">
            <label class="form-label">Confirm Password</label>
            <input class="form-control" type="password" name="password2" minlength="8" required>
          </div>
          <div class="col-12 d-grid">
            <button class="btn btn-cp btn-lg" type="submit">Update Password</button>
          </div>
        </form>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/footer.php'; ?>
