<?php
require 'auth.php';
require 'layout.php';
require 'totp.php';

if (current_user()) { header('Location: index.php'); exit; }

// Only reachable after the password (and email) checks passed
$userId = $_SESSION['mfa_user_id'] ?? null;
if (!$userId) { header('Location: login.php'); exit; }

const MFA_MAX_ATTEMPTS = 5;

$s = $pdo->prepare('SELECT id, email, totp_secret, totp_enabled, totp_last_step FROM users WHERE id = ? AND verified');
$s->execute([$userId]);
$u = $s->fetch();
if (!$u) { unset($_SESSION['mfa_user_id']); header('Location: login.php'); exit; }

// First time: create a secret for this account (shown once as a QR code)
$setup = !$u['totp_enabled'];
if ($setup && !$u['totp_secret']) {
    $u['totp_secret'] = totp_new_secret();
    $pdo->prepare('UPDATE users SET totp_secret = ? WHERE id = ? AND totp_secret IS NULL')
        ->execute([$u['totp_secret'], $u['id']]);
    $u['totp_secret'] = $pdo->query('SELECT totp_secret FROM users WHERE id = ' . (int) $u['id'])->fetchColumn();
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
    $step = totp_match($u['totp_secret'], $code, $u['totp_last_step'] !== null ? (int) $u['totp_last_step'] : null);

    if ($step !== null) {
        // Remember the step so the same code can't be used twice
        $pdo->prepare('UPDATE users SET totp_enabled = true, totp_last_step = ? WHERE id = ?')
            ->execute([$step, $u['id']]);
        log_in($u['id']);
        flash('success', $setup ? 'Authenticator app connected. Your account is now protected with 2FA.' : 'Signed in.');
        header('Location: index.php');
        exit;
    }

    $_SESSION['mfa_attempts'] = ($_SESSION['mfa_attempts'] ?? 0) + 1;
    if ($_SESSION['mfa_attempts'] >= MFA_MAX_ATTEMPTS) {
        unset($_SESSION['mfa_user_id'], $_SESSION['mfa_attempts']);
        flash('danger', 'Too many wrong codes. Sign in again.');
        header('Location: login.php');
        exit;
    }
    $left = MFA_MAX_ATTEMPTS - $_SESSION['mfa_attempts'];
    $error = "That code didn't work. Use the newest code in your app. $left tries left.";
}

page_start($setup ? 'Set up 2FA' : 'Two-step sign in', null, take_flash());
?>
<div class="sheet auth-card mx-auto" style="max-width: <?= $setup ? 480 : 420 ?>px">
  <?php if ($setup): ?>
    <h1 class="h3 fw-bold mb-1">Set up your authenticator app</h1>
    <p class="text-body-secondary small mb-3">
      Every sign-in will ask for a code from your phone. Open <strong>Microsoft Authenticator</strong>
      (or Google Authenticator), tap <strong>+</strong>, choose <strong>Other account</strong>, and scan this code.
    </p>
    <div class="text-center mb-3">
      <div id="qr" class="d-inline-block p-2 bg-white border rounded-3"></div>
    </div>
    <details class="small mb-3">
      <summary class="text-body-secondary">Can't scan? Enter this key instead</summary>
      <div class="mt-2 p-2 bg-light rounded font-monospace text-break user-select-all"><?= e(trim(chunk_split($u['totp_secret'], 4, ' '))) ?></div>
      <div class="form-text">Account: <?= e($u['email']) ?> · Time-based · 6 digits</div>
    </details>
  <?php else: ?>
    <h1 class="h3 fw-bold mb-1">Two-step sign in</h1>
    <p class="text-body-secondary small mb-4">
      Open your authenticator app and enter the 6-digit code for <strong>Smart Assets (<?= e($u['email']) ?>)</strong>.
    </p>
  <?php endif; ?>

  <?php if ($error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endif; ?>
  <form method="POST">
    <?= csrf_field() ?>
    <label class="form-label" for="code"><?= $setup ? 'Enter the code shown in the app' : 'Authenticator code' ?></label>
    <input class="form-control form-control-lg text-center mb-4" id="code" name="code"
           inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6"
           placeholder="••••••" style="letter-spacing: .5em" required autofocus>
    <button class="btn btn-sa w-100"><?= $setup ? 'Turn on 2FA' : 'Verify' ?></button>
  </form>
  <p class="small text-center mt-3 mb-0"><a href="login.php">Back to sign in</a></p>
</div>
<?php
$extra = '';
if ($setup) {
    $uri = json_encode(totp_uri($u['totp_secret'], $u['email']));
    $extra = <<<HTML
<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js"
        integrity="sha384-8FWZA6BGMXhsfO+BLtrJK0We6gg5o1JyO8xQm6peWDEUs17ACA5ziE/NIAkl9z2k"
        crossorigin="anonymous"></script>
<script>
  const qr = qrcode(0, 'M');
  qr.addData($uri);
  qr.make();
  document.getElementById('qr').innerHTML = qr.createSvgTag({ cellSize: 5, margin: 2 });
</script>
HTML;
}
page_end($extra);