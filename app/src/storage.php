<?php
// Where uploaded files go. ENV_MODE switches it without any code change:
//   local -> shared Docker volume (Phase 1)
//   gcp   -> Google Cloud Storage bucket; the upload itself fires the
//            OBJECT_FINALIZE -> Pub/Sub event that wakes the AI worker (Phase 2)
function store_upload(string $tmpPath, string $objectName, string $mime): void
{
    if (getenv('ENV_MODE') === 'gcp') {
        require_once '/var/www/vendor/autoload.php';   // outside the web root, never downloadable
        // Credentials: Cloud Run's service account (production) or
        // GOOGLE_APPLICATION_CREDENTIALS (local testing). Nothing hardcoded.
        $bucket = (new Google\Cloud\Storage\StorageClient())->bucket(getenv('GCS_BUCKET'));
        $bucket->upload(fopen($tmpPath, 'r'), [
            'name' => $objectName,
            'metadata' => ['contentType' => $mime],
        ]);
        return;
    }
    if (!move_uploaded_file($tmpPath, __DIR__ . '/storage/uploads/' . $objectName)) {
        throw new RuntimeException('Could not save the file locally');
    }
}