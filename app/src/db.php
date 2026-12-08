<?php
// Connection settings come from the environment (.env / Cloud Run), never from code
$pdo = new PDO(
    sprintf('pgsql:host=%s;port=%s;dbname=%s',
        getenv('DB_HOST') ?: 'postgres-db', getenv('DB_PORT') ?: '5432', getenv('DB_NAME')),
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

// One-time schema upgrade for accounts. Runs once per container, then a marker
// file in /tmp skips it, so normal requests never touch the schema.
const SCHEMA_MARKER = '/tmp/smartasset_schema_v4';
if (!file_exists(SCHEMA_MARKER)) {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id SERIAL PRIMARY KEY,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT now()
        );
        CREATE TABLE IF NOT EXISTS sessions (
            id TEXT PRIMARY KEY,
            data TEXT NOT NULL,
            updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
        );
    ");
    $hasColumn = $pdo->query("
        SELECT 1 FROM information_schema.columns
        WHERE table_name = 'assets' AND column_name = 'user_id'
    ")->fetchColumn();
    if (!$hasColumn) {
        $pdo->exec('ALTER TABLE assets ADD COLUMN IF NOT EXISTS user_id INT REFERENCES users(id) ON DELETE CASCADE;
                    CREATE INDEX IF NOT EXISTS assets_user_idx ON assets (user_id, id DESC);');
    }
    // Email verification columns. Accounts that existed before this change are
    // marked verified; every new account starts unverified.
    $hasVerified = $pdo->query("
        SELECT 1 FROM information_schema.columns
        WHERE table_name = 'users' AND column_name = 'verified'
    ")->fetchColumn();
    if (!$hasVerified) {
        $pdo->exec('ALTER TABLE users
                        ADD COLUMN IF NOT EXISTS verified BOOLEAN NOT NULL DEFAULT true,
                        ADD COLUMN IF NOT EXISTS verify_code_hash TEXT,
                        ADD COLUMN IF NOT EXISTS verify_expires TIMESTAMPTZ,
                        ADD COLUMN IF NOT EXISTS verify_sent_at TIMESTAMPTZ,
                        ADD COLUMN IF NOT EXISTS verify_attempts INT NOT NULL DEFAULT 0;
                    ALTER TABLE users ALTER COLUMN verified SET DEFAULT false;');
    }
    // Authenticator-app (TOTP) two-factor columns
    $pdo->exec('ALTER TABLE users
                    ADD COLUMN IF NOT EXISTS totp_secret TEXT,
                    ADD COLUMN IF NOT EXISTS totp_enabled BOOLEAN NOT NULL DEFAULT false,
                    ADD COLUMN IF NOT EXISTS totp_last_step BIGINT');
    @touch(SCHEMA_MARKER);
}