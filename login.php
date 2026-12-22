<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/oauth_helper.php';

if (is_logged_in()) {

    $u = current_user();

    if ($u['role'] === 'admin') {

        header('Location: admin.php');
        exit;

    }

    if ($u['role'] === 'organizer') {
        header('Location: organizer_dashboard.php');
        exit;
    }

    if (!empty($u['player_id'])) {

        header('Location: player.php?id=' . (int)$u['player_id']);
        exit;

    }

    header('Location: index.php');
    exit;
}

$err = trim((string)($_GET['oauth_error'] ?? ''));
$infoMsg = trim((string)($_GET['oauth_msg'] ?? ''));
$googleReady = cp_oauth_config('google')['configured'];
$facebookReady = cp_oauth_config('facebook')['configured'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $login = trim((string)($_POST['login'] ?? ''));
    $pass  = (string)($_POST['password'] ?? '');

    if (!verify_csrf_token()) {
        $err = 'Security token expired. Please refresh the page and try again.';
    } elseif ($login === '' || $pass === '') {
        $err = 'Email, username, or mobile and password are required.';
    } else {
        // Rate limit: max 5 failed attempts per 15 minutes per IP (DB + session fallback)
        $tooMany = false;
        $pdo = db();
        cp_oauth_ensure_columns($pdo);
        try {
            $rl = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip_address = :ip AND attempted_at >= (NOW() - INTERVAL 15 MINUTE)');
            $rl->execute([':ip' => $ip]);
            $tooMany = ((int)$rl->fetchColumn()) >= 5;
        } catch (Throwable $e) {
            $attempts = $_SESSION['login_fail_times'] ?? [];
            $attempts = array_filter($attempts, static fn($t) => (time() - (int)$t) < 900);
            $_SESSION['login_fail_times'] = $attempts;
            $tooMany = count($attempts) >= 5;
        }

        if ($tooMany) {
            $err = 'Too many failed login attempts. Please wait 15 minutes and try again.';
        } else {
            $isEmail = filter_var($login, FILTER_VALIDATE_EMAIL) !== false;
            if ($isEmail) {
                $st = $pdo->prepare('SELECT * FROM users WHERE email = :value LIMIT 1');
                $st->execute([':value' => strtolower($login)]);
            } else {
                $st = $pdo->prepare('SELECT * FROM users WHERE username = :uname OR phone = :phone LIMIT 1');
                $st->execute([':uname' => strtolower($login), ':phone' => $login]);
            }
            $u = $st->fetch();

            if (!$u || !password_verify($pass, (string)$u['password_hash'])) {
                $err = 'Invalid email, username, mobile, or password.';
                try {
                    $pdo->prepare('INSERT INTO login_attempts (ip_address, identifier) VALUES (:ip, :id)')
                        ->execute([':ip' => $ip, ':id' => substr($login, 0, 190)]);
                } catch (Throwable $e) {
                    $_SESSION['login_fail_times'][] = time();
                }
            } else {
                // Clear attempts & regenerate session ID to prevent session fixation
                try {
                    $pdo->prepare('DELETE FROM login_attempts WHERE ip_address = :ip')->execute([':ip' => $ip]);
                } catch (Throwable $e) {
                    unset($_SESSION['login_fail_times']);
                }
                session_regenerate_id(true);
                login_user($u);

                if ($u['role'] === 'admin') {
                    header('Location: admin.php');
                    exit;
                }
                if ($u['role'] === 'organizer') {
                    header('Location: organizer_dashboard.php');
                    exit;
                }
                if (!empty($u['player_id'])) {
                    header('Location: player.php?id=' . (int)$u['player_id']);
                    exit;
                }
                header('Location: index.php');
                exit;
            }
        }
    }
}

require_once __DIR__ . '/header.php';
?>
<div class="row justify-content-center">
  <div class="col-lg-6 col-xl-5">
    <div class="cp-card p-4 p-md-5">
      <div class="cp-section-label"><i class="fas fa-shield-alt me-1"></i> Account Access</div>
      <h2 class="fw-bold mb-1">Login</h2>
      <div class="cp-muted mb-4">Admin or Player login.</div>

      <?php if ($err): ?>
        <div class="alert alert-danger"><?= h($err) ?></div>
      <?php endif; ?>
      <?php if ($infoMsg): ?>
        <div class="alert alert-warning"><?= h($infoMsg) ?></div>
      <?php endif; ?>

      <div class="d-grid gap-2 mb-3">
        <a href="oauth_google.php" class="btn btn-outline-light d-flex align-items-center justify-content-center gap-2 py-2">
          <i class="fab fa-google text-danger"></i>
          <span>Continue with Google</span>
          <?php if (!$googleReady): ?><span class="badge bg-secondary ms-1" style="font-size:10px;">Setup</span><?php endif; ?>
        </a>
        <a href="oauth_facebook.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 py-2">
          <i class="fab fa-facebook"></i>
          <span>Continue with Facebook</span>
          <?php if (!$facebookReady): ?><span class="badge bg-secondary ms-1" style="font-size:10px;">Setup</span><?php endif; ?>
        </a>
      </div>

      <div class="d-flex align-items-center gap-2 my-3 cp-muted small">
        <hr class="flex-fill border-secondary m-0">
        <span>OR LOGIN WITH PASSWORD</span>
        <hr class="flex-fill border-secondary m-0">
      </div>

      <form method="post" class="row g-3">
        <?= csrf_field() ?>
        <div class="col-12">
          <label class="form-label">Email, Username, or Mobile</label>
          <input class="form-control"
                 type="text"
                 name="login"
                 value="<?= h($_POST['login'] ?? '') ?>"
                 placeholder="Enter email, username, or mobile"
                 required>
        </div>

        <div class="col-12">
          <label class="form-label">Password</label>
          <input class="form-control"
                 type="password"
                 name="password"
                 required>
        </div>

        <div class="col-12 d-grid">
          <button class="btn btn-cp btn-lg" type="submit">
            Login
          </button>
        </div>

        <div class="col-12 text-center d-flex flex-column gap-1">
          <div><a href="forgot_password.php" class="small">Forgot password?</a></div>
          <div>
            <span class="cp-muted">New player?</span>
            <a href="register.php">Register</a>
          </div>
        </div>
      </form>

    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>