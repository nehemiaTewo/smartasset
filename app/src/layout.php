<?php
// Shared page frame: top bar, styles, and flash messages
function page_start(string $title, ?array $user, ?array $flash = null): void
{ ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · Smart Assets</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<style>
  :root { --sa: #4b5bd6; --sa-dark: #3c4ab8; --bg: #f5f5fa; }
  body { background: var(--bg); color: #1f2330; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
  .topbar { background: #fff; border-bottom: 1px solid #e6e6ee; }
  .logo { width: 30px; height: 30px; border-radius: 8px; background: var(--sa); color: #fff;
          font-size: .75rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; }
  .brand { font-weight: 700; color: #1f2330; text-decoration: none; }
  .eyebrow { font-size: .7rem; letter-spacing: .12em; text-transform: uppercase; color: #6b7080; font-weight: 600; }
  .sheet { background: #fff; border-radius: 16px; box-shadow: 0 1px 3px rgba(20,20,50,.06); padding: 2rem; }
  .panel { background: #fafafc; border: 1px solid #e3e3ea; border-radius: 12px; padding: 1.1rem 1.25rem; }
  .panel-white { background: #fff; }
  .form-label { font-size: .8rem; font-weight: 600; }
  .btn-sa { background: var(--sa); border-color: var(--sa); color: #fff; font-weight: 600; }
  .btn-sa:hover, .btn-sa:focus { background: var(--sa-dark); border-color: var(--sa-dark); color: #fff; }
  .nav-link-sa { color: #1f2330; font-size: .9rem; text-decoration: none; }
  .asset-row td { vertical-align: middle; }
  .status { font-size: .72rem; font-weight: 600; padding: .3em .65em; border-radius: 999px; }
  .s-pending { background: #eef0f4; color: #5b6170; }
  .s-processing { background: #e3f0ff; color: #1f63c6; }
  .s-done { background: #e2f6ea; color: #17804a; }
  .s-failed { background: #fde7e7; color: #b42318; }
  .s-unsupported { background: #fff4d6; color: #8a5a00; }
  .tag { display: inline-block; font-size: .7rem; background: #eef0fb; color: #3c4ab8; border-radius: 6px; padding: .1em .5em; margin: .15em .2em 0 0; }
  .auth-card { max-width: 420px; }
</style>
</head>
<body>
<nav class="topbar">
  <div class="container d-flex align-items-center justify-content-between py-2">
    <a href="index.php" class="d-flex align-items-center gap-2 brand">
      <span class="logo">SA</span> Smart Assets
    </a>
    <?php if ($user): ?>
      <div class="d-flex align-items-center gap-3">
        <span class="small text-body-secondary d-none d-md-inline"><?= e($user['email']) ?></span>
        <a href="index.php" class="nav-link-sa">Dashboard</a>
        <form method="POST" action="logout.php" class="m-0">
          <?= csrf_field() ?>
          <button class="btn btn-sm btn-outline-secondary">Sign out</button>
        </form>
      </div>
    <?php else: ?>
      <div class="d-flex gap-2">
        <a href="login.php" class="btn btn-sm btn-outline-secondary">Sign in</a>
        <a href="register.php" class="btn btn-sm btn-sa">Create account</a>
      </div>
    <?php endif; ?>
  </div>
</nav>
<main class="container py-4">
  <div class="eyebrow">Smart Assets</div>
  <p class="small text-body-secondary">Your account. Your assets. One place.</p>
  <?php if ($flash): ?>
    <div class="alert alert-<?= e($flash[0]) ?> py-2"><?= e($flash[1]) ?></div>
  <?php endif; ?>
<?php }

function page_end(string $extra = ''): void
{ ?>
</main>
<?= $extra ?>
</body>
</html>
<?php }