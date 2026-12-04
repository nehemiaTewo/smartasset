<?php
session_start();
require 'db.php';
require 'storage.php';

// Supported types -> which AI task the worker will run
const ALLOWED = [
    'image/jpeg' => 'image', 'image/png' => 'image', 'image/webp' => 'image',
    'application/pdf' => 'pdf',
    'audio/mpeg' => 'audio', 'audio/wav' => 'audio', 'audio/x-wav' => 'audio',
    'audio/mp4' => 'audio', 'audio/x-m4a' => 'audio', 'audio/ogg' => 'audio', 'audio/flac' => 'audio',
];
const MAX_BYTES = 20 * 1024 * 1024;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = $_FILES['asset'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > MAX_BYTES) {
        $_SESSION['flash'] = ['danger', 'Upload failed. Choose a file under 20 MB.'];
    } else {
        // Trust the file's real contents, not its name
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $type = ALLOWED[$mime] ?? null;
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        $stored = bin2hex(random_bytes(8)) . ($ext ? ".$ext" : '');

        // Record the asset FIRST, so the worker can find it when the storage event arrives
        $insert = $pdo->prepare('INSERT INTO assets (original_name, stored_name, mime_type, file_type, status, error)
                                 VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
        $insert->execute([
            $f['name'], $stored, $mime, $type ?? 'other',
            $type ? 'pending' : 'unsupported',
            $type ? null : "Unsupported file type: $mime",
        ]);
        $id = $insert->fetchColumn();

        if (!$type) {
            $_SESSION['flash'] = ['warning', "Not processed: $mime is not a supported file type."];
        } else {
            try {
                store_upload($f['tmp_name'], $stored, $mime);
                $_SESSION['flash'] = ['success', 'Uploaded. Processing will happen in the background.'];
            } catch (Throwable $e) {
                error_log('Storage upload failed: ' . $e->getMessage());
                $pdo->prepare("UPDATE assets SET status = 'failed', error = 'Could not store the file. Please try again.' WHERE id = ?")
                    ->execute([$id]);
                $_SESSION['flash'] = ['danger', 'Upload failed while storing the file. Please try again.'];
            }
        }
    }
    header('Location: index.php');   // return immediately: no waiting on AI
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$assets = $pdo->query('SELECT * FROM assets ORDER BY id DESC LIMIT 50')->fetchAll();
$badge = ['pending' => 'secondary', 'processing' => 'info', 'done' => 'success', 'failed' => 'danger', 'unsupported' => 'warning'];

function summary(?string $json): string {
    if (!$json) return '';
    $r = json_decode($json, true);
    $text = $r['summary'] ?? $r['description'] ?? $r['transcript'] ?? '';
    $tags = isset($r['tags']) ? implode(', ', (array) $r['tags']) : '';
    return htmlspecialchars(mb_strimwidth($text, 0, 160, '…')) . ($tags ? '<br><small class="text-body-secondary">Tags: ' . htmlspecialchars($tags) . '</small>' : '');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Smart Asset Platform</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4">
  <h1 class="h3 mb-1">Smart Asset Platform</h1>
  <p class="text-body-secondary">Upload an image, PDF or audio file. AI processing runs in the background and this list updates automatically.</p>

  <?php if ($flash): ?>
    <div class="alert alert-<?= $flash[0] ?>"><?= htmlspecialchars($flash[1]) ?></div>
  <?php endif; ?>

  <form method="POST" enctype="multipart/form-data" class="card card-body shadow-sm mb-4">
    <div class="row g-2 align-items-center">
      <div class="col-md-9"><input type="file" name="asset" class="form-control" required></div>
      <div class="col-md-3 d-grid"><button class="btn btn-primary">Upload</button></div>
    </div>
  </form>

  <div class="card shadow-sm">
    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead class="table-light"><tr><th>#</th><th>File</th><th>Type</th><th>Status</th><th>AI result</th><th>Uploaded</th></tr></thead>
        <tbody>
        <?php foreach ($assets as $a): ?>
          <tr>
            <td><?= $a['id'] ?></td>
            <td><?= htmlspecialchars($a['original_name']) ?></td>
            <td><?= htmlspecialchars($a['file_type']) ?></td>
            <td><span class="badge text-bg-<?= $badge[$a['status']] ?>"><?= $a['status'] ?></span></td>
            <td class="small"><?= $a['error'] ? '<span class="text-danger">' . htmlspecialchars($a['error']) . '</span>' : summary($a['ai_result']) ?></td>
            <td class="small text-nowrap"><?= date('M j, g:i a', strtotime($a['created_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$assets): ?><tr><td colspan="6" class="text-center text-body-secondary p-4">No assets yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<script>
  // Every 5 seconds refresh only the status table, not the whole page,
  // so choosing a file is never interrupted
  setInterval(async () => {
    const html = await (await fetch('index.php', { cache: 'no-store' })).text();
    const fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('tbody');
    if (fresh) document.querySelector('tbody').replaceWith(fresh);
  }, 5000);
</script>
</body>
</html>