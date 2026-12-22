<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/contact_util.php';
require_once __DIR__ . '/upload.php';
require_once __DIR__ . '/lib/oauth_helper.php';

if (is_logged_in()) {
    header('Location: ' . url_for('index.php'));
    exit;
}

$err = '';
$ok = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_token();
    $name = trim((string)($_POST['name'] ?? ''));
    $username = strtolower(trim((string)($_POST['username'] ?? '')));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $phoneRaw = trim((string)($_POST['phone'] ?? ''));
    $phone = normalized_contact_phone($phoneRaw);
    $pass = (string)($_POST['password'] ?? '');
    $pass2 = (string)($_POST['password2'] ?? '');

    if ($name === '' || $pass === '' || $pass2 === '') {
        $err = 'Please fill all required fields.';
    } elseif ($username !== '' && !preg_match('/^[a-z0-9._-]{3,30}$/', $username)) {
        $err = 'Username must be 3–30 characters (letters, numbers, dot, underscore, hyphen).';
    } elseif ($email === '' && $phone === null && $username === '') {
        $err = 'Provide email, username, or mobile number.';
    } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err = 'Please enter a valid email.';
    } elseif ($phoneRaw !== '' && $phone === null) {
        $err = 'Please enter a valid mobile number (at least 8 digits).';
    } elseif ($pass !== $pass2) {
        $err = 'Passwords do not match.';
    } elseif (strlen($pass) < 8) {
        $err = 'Password must be at least 8 characters.';
    } elseif (!preg_match('/[A-Z]/', $pass)) {
        $err = 'Password must contain at least one uppercase letter.';
    } else {
        $pdo = db();
        cp_oauth_ensure_columns($pdo);
        $pdo->beginTransaction();
        try {
            if ($username !== '') {
                $st = $pdo->prepare('SELECT id FROM users WHERE username = :u LIMIT 1');
                $st->execute([':u' => $username]);
                if ($st->fetch()) {
                    throw new RuntimeException('Username is already taken.');
                }
            }
            if ($email !== '') {
                $st = $pdo->prepare('SELECT id FROM users WHERE email = :e LIMIT 1');
                $st->execute([':e' => $email]);
                if ($st->fetch()) {
                    throw new RuntimeException('Email is already registered.');
                }
            }

            if ($phone !== null) {
                $st = $pdo->prepare('SELECT id FROM users WHERE phone = :p LIMIT 1');
                $st->execute([':p' => $phone]);
                if ($st->fetch()) {
                    throw new RuntimeException('Mobile number is already registered.');
                }
            }

            $photoPath = save_player_photo($_FILES['photo'] ?? []);

            $st = $pdo->prepare('SELECT id FROM players WHERE full_name = :n LIMIT 1');
            $st->execute([':n' => $name]);
            $playerRow = $st->fetch();
            if ($playerRow) {
                $playerId = (int)$playerRow['id'];
            } else {
                $st = $pdo->prepare('INSERT INTO players (full_name, photo_path) VALUES (:n, :p)');
                $st->execute([':n' => $name, ':p' => $photoPath]);
                $playerId = (int)$pdo->lastInsertId();
            }

            $hash = password_hash($pass, PASSWORD_DEFAULT);
            $st = $pdo->prepare('INSERT INTO users (name, username, email, phone, password_hash, role, player_id) VALUES (:n, :u, :e, :p, :h, :r, :pid)');
            $st->execute([
                ':n' => $name,
                ':u' => $username !== '' ? $username : null,
                ':e' => $email !== '' ? $email : null,
                ':p' => $phone,
                ':h' => $hash,
                ':r' => 'player',
                ':pid' => $playerId,
            ]);

            $userId = (int)$pdo->lastInsertId();
            $pdo->commit();

            login_user([
                'id' => $userId,
                'name' => $name,
                'username' => $username,
                'email' => $email !== '' ? $email : '',
                'phone' => $phone,
                'role' => 'player',
                'player_id' => $playerId,
                'is_paid_member' => false,
            ]);
            header('Location: ' . url_for('player.php?id=' . $playerId));
            exit;
        } catch (Throwable $e) {
          if ($pdo->inTransaction()) {
            $pdo->rollBack();
          }
          $err = $e->getMessage();
        }
    }
}

require_once __DIR__ . '/header.php';
?>

<div class="row justify-content-center">
  <div class="col-lg-7 col-xl-6">
    <div class="cp-card p-4 p-md-5">
      <div class="cp-section-label"><i class="fas fa-user-plus me-1"></i> Join the League</div>
      <h2 class="fw-bold mb-1">Player Registration</h2>
      <div class="cp-muted mb-4">Create your account to track points & ranking.</div>

      <?php if ($err): ?>
        <div class="alert alert-danger"><?= h($err) ?></div>
      <?php endif; ?>

      <div class="d-grid gap-2 mb-3">
        <a href="oauth_google.php" class="btn btn-outline-light d-flex align-items-center justify-content-center gap-2 py-2">
          <i class="fab fa-google text-danger"></i>
          <span>Sign up with Google</span>
        </a>
        <a href="oauth_facebook.php" class="btn btn-outline-primary d-flex align-items-center justify-content-center gap-2 py-2">
          <i class="fab fa-facebook"></i>
          <span>Sign up with Facebook</span>
        </a>
      </div>

      <div class="d-flex align-items-center gap-2 my-3 cp-muted small">
        <hr class="flex-fill border-secondary m-0">
        <span>OR REGISTER MANUALLY</span>
        <hr class="flex-fill border-secondary m-0">
      </div>

      <form method="post" enctype="multipart/form-data" class="row g-3">
        <?= csrf_field() ?>
        <div class="col-12">
          <label class="form-label">Full Name *</label>
          <input data-autofocus class="form-control" name="name" value="<?= h($_POST['name'] ?? '') ?>" required>
        </div>
        <div class="col-12">
          <label class="form-label">Username</label>
          <input class="form-control" name="username" value="<?= h($_POST['username'] ?? '') ?>" placeholder="e.g. rohit_45">
          <div class="form-text cp-muted">3–30 chars (letters, numbers, dot, underscore, hyphen). Use it to log in anytime.</div>
        </div>
        <div class="col-12">
          <label class="form-label">Email</label>
          <input class="form-control" type="email" name="email" value="<?= h($_POST['email'] ?? '') ?>" placeholder="you@example.com">
        </div>
        <div class="col-12">
          <label class="form-label">Mobile Number</label>
          <input class="form-control" type="tel" name="phone" value="<?= h($_POST['phone'] ?? '') ?>" placeholder="e.g. +91 98765 43210">
          <div class="form-text cp-muted">Enter at least 8 digits. Either email or mobile is required.</div>
        </div>
        <div class="col-md-6">
          <label class="form-label">Password *</label>
          <input class="form-control" type="password" name="password" required>
        </div>
        <div class="col-md-6">
          <label class="form-label">Confirm Password *</label>
          <input class="form-control" type="password" name="password2" required>
        </div>
        <div class="col-12">
          <label class="form-label">Player Photo (optional)</label>
          <input class="form-control" type="file" name="photo" accept=".jpg,.jpeg,.png,.webp">
          <div class="form-text cp-muted">Max 5MB. JPG/PNG/WebP.</div>
        </div>
        <div class="col-12 d-grid">
          <button class="btn btn-cp btn-lg" type="submit">Create Account</button>
        </div>
        <div class="col-12 text-center">
          <span class="cp-muted">Already have an account?</span>
          <a href="<?= h(url_for('login.php')) ?>">Login</a>
        </div>
      </form>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>

