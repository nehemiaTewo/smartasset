<?php
require_once __DIR__ . '/db.php';

// Sessions are stored in Postgres, not on the container's disk. Cloud Run can run
// several copies of the app, so a login must work no matter which copy answers.
class DbSessionHandler implements SessionHandlerInterface
{
    public function __construct(private PDO $pdo) {}
    public function open($path, $name): bool { return true; }
    public function close(): bool { return true; }
    public function read($id): string|false
    {
        $s = $this->pdo->prepare('SELECT data FROM sessions WHERE id = ?');
        $s->execute([$id]);
        return $s->fetchColumn() ?: '';
    }
    public function write($id, $data): bool
    {
        $this->pdo->prepare('INSERT INTO sessions (id, data, updated_at) VALUES (?, ?, now())
                             ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, updated_at = now()')
                  ->execute([$id, $data]);
        return true;
    }
    public function destroy($id): bool
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
        return true;
    }
    public function gc($max): int|false
    {
        return $this->pdo->exec("DELETE FROM sessions WHERE updated_at < now() - interval '1 second' * " . (int) $max);
    }
}

$https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTPS']);
session_set_save_handler(new DbSessionHandler($pdo), true);
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $https,      // cookie only sent over HTTPS on Cloud Run
    'httponly' => true,      // JavaScript can't read it
    'samesite' => 'Lax',
]);
ini_set('session.gc_maxlifetime', '28800'); // 8 hours
ini_set('session.use_strict_mode', '1');
session_name('SA_SESSION');
session_start();

function current_user(): ?array
{
    global $pdo;
    if (empty($_SESSION['user_id'])) return null;
    // Signed in only after email verification AND the authenticator-app step
    $s = $pdo->prepare('SELECT id, email FROM users WHERE id = ? AND verified AND totp_enabled');
    $s->execute([$_SESSION['user_id']]);
    return $s->fetch() ?: null;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        header('Location: login.php');
        exit;
    }
    return $user;
}

function log_in(int $userId): void
{
    session_regenerate_id(true);   // new session id after login (stops session fixation)
    unset($_SESSION['mfa_user_id'], $_SESSION['mfa_attempts'], $_SESSION['verify_user_id']);
    $_SESSION['user_id'] = $userId;
}

// Password (and email) checks passed: the authenticator-app step comes next
function start_mfa(int $userId): void
{
    session_regenerate_id(true);
    unset($_SESSION['user_id'], $_SESSION['verify_user_id']);
    $_SESSION['mfa_user_id'] = $userId;
    $_SESSION['mfa_attempts'] = 0;
    header('Location: mfa.php');
    exit;
}

// Email verification: a 6-digit code, stored only as a hash, valid 15 minutes,
// 5 tries, and at most one new email per minute.
const CODE_TTL_MINUTES = 15;
const CODE_MAX_ATTEMPTS = 5;
const CODE_RESEND_SECONDS = 60;

function send_verification_code(int $userId, string $email): string
{
    global $pdo;
    $_SESSION['verify_user_id'] = $userId;

    $recent = $pdo->prepare("SELECT verify_sent_at > now() - interval '" . CODE_RESEND_SECONDS . " seconds'
                             FROM users WHERE id = ?");
    $recent->execute([$userId]);
    if ($recent->fetchColumn()) {
        return 'wait';                      // a code was just sent; don't spam
    }

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $pdo->prepare("UPDATE users SET verify_code_hash = ?, verify_attempts = 0,
                          verify_expires = now() + interval '" . CODE_TTL_MINUTES . " minutes',
                          verify_sent_at = now()
                   WHERE id = ?")
        ->execute([hash('sha256', $code), $userId]);
    try {
        require_once __DIR__ . '/mail.php';
        send_mail($email, 'Your Smart Assets verification code',
            "Your Smart Assets verification code is: $code\n\n" .
            'It expires in ' . CODE_TTL_MINUTES . " minutes. If you didn't create an account, ignore this email.");
        return 'sent';
    } catch (Throwable $ex) {
        error_log('Verification email failed: ' . $ex->getMessage());
        $pdo->prepare('UPDATE users SET verify_sent_at = NULL WHERE id = ?')->execute([$userId]);
        return 'failed';
    }
}

// CSRF protection: every form carries a secret token tied to the session
function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(400);
        exit('Invalid form submission. Go back and try again.');
    }
}

function flash(string $type, string $msg): void { $_SESSION['flash'] = [$type, $msg]; }

function take_flash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function e(?string $s): string { return htmlspecialchars($s ?? '', ENT_QUOTES); }