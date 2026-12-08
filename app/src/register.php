<?php
require 'auth.php';
require 'layout.php';

if (current_user()) { header('Location: index.php'); exit; }

$email = '';
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $email = strtolower(trim($_POST['email'] ?? ''));
    $pass = $_POST['password'] ?? '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
    } elseif (strlen($pass) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($pass !== ($_POST['confirm'] ?? '')) {
        $error = 'Passwords do not match.';
    } else {
        try {
            // Passwords are stored only as a bcrypt hash; the account starts unverified
            $s = $pdo->prepare('INSERT INTO users (email, password_hash, verified) VALUES (?, ?, false) RETURNING id');
            $s->execute([$email, password_hash($pass, PASSWORD_DEFAULT)]);
            $result = send_verification_code((int) $s->fetchColumn(), $email);
            flash($result === 'failed' ? 'danger' : 'success', $result === 'failed'
                ? 'Account created, but the verification email could not be sent. Use "Send a new code".'
                : "We sent a 6-digit code to $email.");
            header('Location: verify.php');
            exit;
        } catch (PDOException $ex) {
            $error = $ex->getCode() === '23505'
                ? 'An account with that email already exists. Sign in instead (unverified accounts get a new code).'
                : 'Could not create the account. Try again.';
        }
    }
}

page_start('Create account', null);
?>
<div class="sheet auth-card mx-auto">
  <h1 class="h3 fw-bold mb-1">Create account</h1>
  <p class="text-body-secondary small mb-4">We'll email you a code to confirm it's really you.</p>
  <?php if ($error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endif; ?>
  <form method="POST">
    <?= csrf_field() ?>
    <div class="mb-3">
      <label class="form-label" for="email">Email</label>
      <input class="form-control" type="email" id="email" name="email" value="<?= e($email) ?>" required autofocus>
    </div>
    <div class="mb-3">
      <label class="form-label" for="password">Password</label>
      <input class="form-control" type="password" id="password" name="password" minlength="8" required>
      <div class="form-text">At least 8 characters.</div>
    </div>
    <div class="mb-4">
      <label class="form-label" for="confirm">Confirm password</label>
      <input class="form-control" type="password" id="confirm" name="confirm" minlength="8" required>
    </div>
    <button class="btn btn-sa w-100">Create account</button>
  </form>
  <p class="small text-center mt-3 mb-0">Already have an account? <a href="login.php">Sign in</a></p>
</div>
<?php page_end();