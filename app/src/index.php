<?php
require 'auth.php';
require 'storage.php';
require 'layout.php';

$user = require_login();

// Supported types -> which AI task the worker will run
const ALLOWED = [
    'image/jpeg' => 'image', 'image/png' => 'image', 'image/webp' => 'image',
    'application/pdf' => 'pdf',
    'audio/mpeg' => 'audio', 'audio/wav' => 'audio', 'audio/x-wav' => 'audio',
    'audio/mp4' => 'audio', 'audio/x-m4a' => 'audio', 'audio/ogg' => 'audio', 'audio/flac' => 'audio',
];
const MAX_BYTES = 20 * 1024 * 1024;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $f = $_FILES['asset'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > MAX_BYTES) {
        flash('danger', 'Upload failed. Choose a file under 20 MB.');
    } else {
        // Trust the file's real contents, not its name
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $type = ALLOWED[$mime] ?? null;
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        $stored = bin2hex(random_bytes(8)) . ($ext ? ".$ext" : '');

        // Record the asset FIRST, so the worker can find it when the storage event arrives
        $insert = $pdo->prepare('INSERT INTO assets (user_id, original_name, stored_name, mime_type, file_type, status, error)
                                 VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id');
        $insert->execute([
            $user['id'], $f['name'], $stored, $mime, $type ?? 'other',
            $type ? 'pending' : 'unsupported',
            $type ? null : "Unsupported file type: $mime",
        ]);
        $id = $insert->fetchColumn();

        if (!$type) {
            flash('warning', "Not processed: $mime is not a supported file type.");
        } else {
            try {
                store_upload($f['tmp_name'], $stored, $mime);
                flash('success', 'Uploaded. AI processing will happen in the background.');
            } catch (Throwable $ex) {
                error_log('Storage upload failed: ' . $ex->getMessage());
                $pdo->prepare("UPDATE assets SET status = 'failed', error = 'Could not store the file. Please try again.' WHERE id = ?")
                    ->execute([$id]);
                flash('danger', 'Upload failed while storing the file. Please try again.');
            }
        }
    }
    header('Location: index.php');   // return immediately: no waiting on AI
    exit;
}

// Search: matches the file name and everything the AI wrote (summary, transcript, tags)
$q = trim($_GET['q'] ?? '');
$typeFilter = $_GET['type'] ?? 'all';
$sql = 'SELECT * FROM assets WHERE user_id = ?';
$params = [$user['id']];
if ($q !== '') {
    $sql .= " AND (original_name ILIKE ? OR ai_result::text ILIKE ?)";
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    array_push($params, $like, $like);
}
if (in_array($typeFilter, ['image', 'pdf', 'audio'], true)) {
    $sql .= ' AND file_type = ?';
    $params[] = $typeFilter;
}
$stmt = $pdo->prepare($sql . ' ORDER BY id DESC LIMIT 100');
$stmt->execute($params);
$assets = $stmt->fetchAll();

$counts = $pdo->prepare("SELECT count(*) AS total,
                                count(*) FILTER (WHERE status = 'done') AS done,
                                count(*) FILTER (WHERE status IN ('pending','processing')) AS working
                         FROM assets WHERE user_id = ?");
$counts->execute([$user['id']]);
$c = $counts->fetch();

function ai_text(?string $json): string
{
    if (!$json) return '';
    $r = json_decode($json, true);
    $text = $r['summary'] ?? $r['description'] ?? $r['transcript'] ?? '';
    $html = '<div>' . e(mb_strimwidth($text, 0, 180, '…')) . '</div>';
    foreach (array_slice((array) ($r['tags'] ?? []), 0, 6) as $t) {
        $html .= '<span class="tag">' . e($t) . '</span>';
    }
    return $html;
}

$icons = ['image' => '🖼️', 'pdf' => '📄', 'audio' => '🎧', 'other' => '📁'];

page_start('Dashboard', $user, take_flash());
?>
<div class="sheet">
  <div class="d-flex flex-wrap justify-content-between align-items-end mb-4 gap-2">
    <h1 class="fw-bold mb-0">Smart Assets</h1>
    <div class="small text-body-secondary">
      <?= (int) $c['total'] ?> assets · <?= (int) $c['done'] ?> analyzed · <?= (int) $c['working'] ?> in progress
    </div>
  </div>

  <form method="POST" enctype="multipart/form-data" class="panel mb-3">
    <?= csrf_field() ?>
    <label class="form-label" for="asset">Choose a file</label>
    <input class="form-control" type="file" id="asset" name="asset" required
           accept=".jpg,.jpeg,.png,.webp,.pdf,.mp3,.wav,.m4a,.ogg,.flac">
    <div class="form-text mb-3">JPEG, PNG, WEBP, PDF, MP3, WAV or M4A. Up to 20 MB.</div>
    <button class="btn btn-sa px-4">Upload</button>
  </form>

  <form method="GET" class="panel panel-white mb-4">
    <h2 class="h5 mb-3">Search assets</h2>
    <div class="row g-3">
      <div class="col-md-8">
        <label class="form-label" for="q">Search text</label>
        <input class="form-control" type="search" id="q" name="q" value="<?= e($q) ?>"
               placeholder="e.g. car, invoice, meeting">
      </div>
      <div class="col-md-4">
        <label class="form-label" for="type">File type</label>
        <select class="form-select" id="type" name="type">
          <?php foreach (['all' => 'All types', 'image' => 'Images', 'pdf' => 'PDFs', 'audio' => 'Audio'] as $v => $label): ?>
            <option value="<?= $v ?>" <?= $typeFilter === $v ? 'selected' : '' ?>><?= $label ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="mt-3 d-flex gap-2">
      <button class="btn btn-sa px-4">Search</button>
      <?php if ($q !== '' || $typeFilter !== 'all'): ?><a class="btn btn-outline-secondary" href="index.php">Clear</a><?php endif; ?>
    </div>
  </form>

  <h2 class="h5 mb-3"><?= $q !== '' ? 'Results for “' . e($q) . '”' : 'Your assets' ?></h2>
  <div class="table-responsive">
    <table class="table mb-0">
      <thead><tr class="small text-body-secondary">
        <th>File</th><th>Status</th><th>AI result</th><th class="text-end">Uploaded</th>
      </tr></thead>
      <tbody id="assets">
      <?php foreach ($assets as $a): ?>
        <tr class="asset-row">
          <td>
            <div class="fw-semibold"><?= $icons[$a['file_type']] ?? '📁' ?> <?= e($a['original_name']) ?></div>
            <div class="small text-body-secondary"><?= e($a['file_type']) ?></div>
          </td>
          <td><span class="status s-<?= e($a['status']) ?>"><?= e($a['status']) ?></span></td>
          <td class="small" style="max-width: 460px">
            <?= $a['error'] ? '<span class="text-danger">' . e($a['error']) . '</span>' : ai_text($a['ai_result']) ?>
          </td>
          <td class="small text-nowrap text-end text-body-secondary"><?= date('M j, g:i a', strtotime($a['created_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$assets): ?>
        <tr><td colspan="4" class="text-center text-body-secondary p-4">
          <?= $q !== '' || $typeFilter !== 'all' ? 'No assets match your search.' : 'No assets yet. Upload your first file above.' ?>
        </td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php
// Refresh only the asset list every 5 seconds (same search applied), so a
// chosen file or typed search is never wiped out
page_end(<<<'JS'
<script>
  setInterval(async () => {
    const res = await fetch(location.href, { cache: 'no-store' });
    if (!res.ok || res.redirected) return;
    const fresh = new DOMParser().parseFromString(await res.text(), 'text/html').getElementById('assets');
    if (fresh) document.getElementById('assets').replaceWith(fresh);
  }, 5000);
</script>
JS);