<?php
require 'auth.php';
require 'layout.php';

if (current_user()) { header('Location: index.php'); exit; }

$userId = $_SESSION['verify_user_id'] ?? null;
if (!$userId) { header('Location: login.php'); exit; }

$s = $pdo->prepare('SELECT id, email, verified, verify_code_hash, verify_attempts,
                           verify_expires > now() AS fresh
                    FROM users WHERE id = ?');
$s->execute([$userId]);
$u = $s->fetch();
if (!$u) { unset($_SESSION['verify_user_id']); header('Location: login.php'); exit; }

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();

    if (($_POST['action'] ?? '') === 'resend') {
        $result = send_verification_code($u['id'], $u['email']);
        flash(...match ($result) {
            'sent' => ['success', "A new code was sent to {$u['email']}."],
            'wait' => ['warning', 'A code was sent less than a minute ago. Check your inbox, or wait a moment.'],
            default => ['danger', 'The email could not be sent. Try again shortly.'],
        });
        header('Location: verify.php');
        exit;
    }

    $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
    if (!$u['verify_code_hash'] || !$u['fresh']) {
        $error = 'This code has expired. Send a new code.';
    } elseif ($u['verify_attempts'] >= CODE_MAX_ATTEMPTS) {
        $error = 'Too many wrong tries. Send a new code.';
    } elseif (!hash_equals($u['verify_code_hash'], hash('sha256', $code))) {
        $pdo->prepare('UPDATE users SET verify_attempts = verify_attempts + 1 WHERE id = ?')->execute([$u['id']]);
        $left = CODE_MAX_ATTEMPTS - $u['verify_attempts'] - 1;
        $error = $left > 0 ? "That code is not right. $left tries left." : 'Too many wrong tries. Send a new code.';
    } else {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET verified = true, verify_code_hash = NULL, verify_expires = NULL,
                              verify_attempts = 0 WHERE id = ?')
            ->execute([$u['id']]);
        // The very first verified account takes over files uploaded before logins existed
        if ((int) $pdo->query('SELECT count(*) FROM users WHERE verified')->fetchColumn() === 1) {
            $pdo->prepare('UPDATE assets SET user_id = ? WHERE user_id IS NULL')->execute([$u['id']]);
        }
        $pdo->commit();
        flash('success', 'Email verified. Last step: set up your authenticator app.');
        start_mfa($u['id']);
    }
}

page_start('Verify email', null, take_flash());
?>
<div class="sheet auth-card mx-auto">
  <h1 class="h3 fw-bold mb-1">Check your email</h1>
  <p class="text-body-secondary small mb-4">
    Enter the 6-digit code we sent to <strong><?= e($u['email']) ?></strong>. It expires in <?= CODE_TTL_MINUTES ?> minutes.
  </p>
  <?php if ($error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endif; ?>
  <form method="POST">
    <?= csrf_field() ?>
    <label class="form-label" for="code">Verification code</label>
    <input class="form-control form-control-lg text-center mb-4" id="code" name="code"
           inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6"
           placeholder="••••••" style="letter-spacing: .5em" required autofocus>
    <button class="btn btn-sa w-100">Verify</button>
  </form>
  <form method="POST" class="text-center mt-3">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="resend">
    <span class="small">Didn't get it?</span>
    <button class="btn btn-link btn-sm p-0 align-baseline">Send a new code</button>
  </form>
  <p class="small text-center mt-2 mb-0"><a href="login.php">Back to sign in</a></p>
</div>
<?php page_end();