<?php
require 'auth.php';
require 'layout.php';

if (current_user()) { header('Location: index.php'); exit; }

$email = '';
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $email = strtolower(trim($_POST['email'] ?? ''));
    $s = $pdo->prepare('SELECT id, password_hash, verified FROM users WHERE email = ?');
    $s->execute([$email]);
    $u = $s->fetch();
    // Same message whether the email or the password was wrong
    if ($u && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
        if (!$u['verified']) {
            // Right password but email never confirmed: send a code first
            $result = send_verification_code($u['id'], $email);
            flash($result === 'failed' ? 'danger' : 'warning', $result === 'failed'
                ? 'Please verify your email first. The code could not be sent; use "Send a new code".'
                : "Please verify your email first. A code was sent to $email.");
            header('Location: verify.php');
            exit;
        }
        start_mfa($u['id']);      // password is right: now the authenticator code
    }
    $error = 'Incorrect email or password.';
}

page_start('Sign in', null, take_flash());
?>
<div class="sheet auth-card mx-auto">
  <h1 class="h3 fw-bold mb-1">Sign in</h1>
  <p class="text-body-secondary small mb-4">Sign in to upload and view your assets.</p>
  <?php if ($error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endif; ?>
  <form method="POST">
    <?= csrf_field() ?>
    <div class="mb-3">
      <label class="form-label" for="email">Email</label>
      <input class="form-control" type="email" id="email" name="email" value="<?= e($email) ?>" required autofocus>
    </div>
    <div class="mb-4">
      <label class="form-label" for="password">Password</label>
      <input class="form-control" type="password" id="password" name="password" required>
    </div>
    <button class="btn btn-sa w-100">Sign in</button>
  </form>
  <p class="small text-center mt-3 mb-0">No account yet? <a href="register.php">Create one</a></p>
</div>
<?php page_end();