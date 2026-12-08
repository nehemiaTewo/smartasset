# Smart Asset Management Platform

A multimodal asset platform built for CIS 3100. Users sign in, upload images, PDFs and audio files, and a background AI worker uses **Gemini on Vertex AI** to describe images, summarize PDFs and transcribe audio. Results are stored as JSON in PostgreSQL and shown on a live dashboard.

**Live app:** https://app-processor-1013534480450.us-central1.run.app

## Features

- **Upload without waiting.** The upload returns right away. AI processing happens in the background and the dashboard updates every 5 seconds.
- **Multimodal AI.** Images get a description and tags, PDFs get a summary, and audio gets a transcript, all as structured JSON from Gemini.
- **Search.** Find files by name or by anything the AI wrote (descriptions, transcripts, tags), with a file-type filter.
- **Accounts and security.** Email verification code, authenticator-app two-factor sign-in (Microsoft or Google Authenticator), and each user sees only their own files.
- **Resilience.** Unsupported file types are rejected before reaching the AI, rate limits are retried with backoff, and duplicate events are never processed twice.

## Architecture

```mermaid
flowchart LR
    U[User] -->|upload| A[app-processor<br/>PHP 8.3 on Cloud Run]
    A -->|1. insert pending row| DB[(Cloud SQL<br/>PostgreSQL 16)]
    A -->|2. store file| GCS[(Cloud Storage)]
    GCS -->|OBJECT_FINALIZE| PS[Pub/Sub topic<br/>asset-uploads]
    PS -->|push| W[ai-worker<br/>Python on Cloud Run]
    W -->|read file| GCS
    W -->|analyze| G[Gemini on Vertex AI]
    W -->|save JSON result| DB
    A -->|dashboard reads| DB
```

1. The web app saves a `pending` row in PostgreSQL, uploads the file to Cloud Storage, and returns immediately.
2. Cloud Storage publishes an event to Pub/Sub, which pushes it to the private AI worker.
3. The worker claims the row (`FOR UPDATE SKIP LOCKED`), sends the file to Gemini with a JSON schema, and saves the result as `done`, or as `failed` with an error message.

## Tech stack

- **Web app:** PHP 8.3 + Apache, Bootstrap 5, PDO PostgreSQL, PHPMailer
- **AI worker:** Python 3, google-genai (Vertex AI), psycopg 3, Pillow, pypdf, mutagen
- **Google Cloud:** Cloud Run, Cloud SQL, Cloud Storage, Pub/Sub, Vertex AI, Artifact Registry, Secret Manager, IAM, Workload Identity Federation
- **DevOps:** Docker multi-stage builds, docker-compose, GitHub Actions, pytest

## Repository layout

```
.github/workflows/deploy.yml   CI/CD: test, build, push and deploy on every push to main
app/
  Dockerfile                   3-stage build (Composer, PHP extensions, slim runtime), runs as www-data
  composer.json                google/cloud-storage, phpmailer/phpmailer
  src/                         PHP pages: dashboard, sign-in, email verification, 2FA
worker/
  Dockerfile                   Debian build stage, Distroless runtime, runs as nonroot
  requirements.txt
  worker.py                    Local polling, Pub/Sub pull and Pub/Sub push modes
db/init.sql                    Local database schema
tests/test_worker.py           pytest suite for the worker
docker-compose.yml             Local stack: postgres-db, app-processor, ai-worker
docker-compose.gcp.yml         Override that uses real Cloud Storage, Pub/Sub and Gemini
.env.example                   Template for local settings (copy to .env)
```

## Run it locally

You need Docker Desktop.

```bash
cp .env.example .env        # then fill in your own values
docker compose up -d --build
```

Open http://localhost:8080, create an account, enter the email code from your Mailtrap inbox, and scan the QR code with an authenticator app.

In this mode files stay in a Docker volume and the worker uses a basic local analyzer (image size, page count, audio length), so no Google Cloud account is needed.

### Local with real Gemini

This mode needs the Google Cloud CLI and access to the project.

```bash
gcloud auth application-default login
docker compose -f docker-compose.yml -f docker-compose.gcp.yml up -d --build
```

Uploads now go to Cloud Storage, events arrive through a Pub/Sub pull subscription, and Gemini analyzes each file.

## Configuration

All settings come from environment variables. Nothing secret is in the code.

- `POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD`: database settings
- `ENV_MODE`: `local` (Docker volume) or `gcp` (Cloud Storage and Pub/Sub)
- `GCS_BUCKET`, `GOOGLE_CLOUD_PROJECT`, `GEMINI_MODEL`: Google Cloud settings
- `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`, `MAIL_FROM`: email for verification codes

On Cloud Run, `DB_PASSWORD` and `SMTP_PASS` come from **Secret Manager**, not plain environment values.

## CI/CD

Every push to `main` runs `.github/workflows/deploy.yml`:

1. **Test:** PHP syntax check, the pytest suite against a Postgres service, and Docker builds of both images.
2. **Deploy:** sign in to Google Cloud with Workload Identity Federation (no key files), build and push both images to Artifact Registry tagged with the commit SHA, deploy them to Cloud Run, and run a smoke test against the live URL.

## Security

- Each service runs as its own least-privilege service account (`asset-web-sa`, `asset-pipeline-sa`), and GitHub deploys as `github-deployer-sa`.
- The AI worker is private: only Pub/Sub, through `pubsub-push-sa`, can call it.
- Both containers run as non-root users.
- Passwords are stored as bcrypt hashes, and email codes are stored only as hashes.
- Two-factor sign-in uses standard TOTP (RFC 6238), with replay protection and attempt limits.
- Sessions are stored in PostgreSQL. Cookies are HttpOnly, Secure and SameSite, and every form is protected against CSRF.
- File types are checked by their contents, not their names.

## Tests

```bash
pip install -r worker/requirements.txt pytest
pytest tests -v
```

The tests need a local PostgreSQL. They cover a successful analysis, duplicate events, unsupported files, malformed messages, rate-limit retries, giving up after the maximum attempts, bad AI JSON, the health check, and audio MIME normalization.

## Author

Nehemia Tewodros, Temple University