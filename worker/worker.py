"""
ai-worker: turns 'pending' assets into AI results, asynchronously.

Two independent settings (environment variables, no code changes):

  ENV_MODE  local -> poll Postgres, read files from the shared Docker volume
            gcp   -> event-driven: Cloud Storage upload -> Pub/Sub -> this worker
                     * on Cloud Run (PORT is set): HTTP endpoint for a Pub/Sub PUSH subscription
                     * on a laptop (PORT not set): Pub/Sub PULL subscription (for testing)

  ANALYZER  local  -> basic file metadata (no cloud needed)
            gemini -> Gemini on Vertex AI (Google Gen AI SDK, vertexai=True)
"""
import io
import json
import os
import random
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import psycopg
from psycopg.rows import dict_row
from psycopg.types.json import Jsonb

ENV_MODE = os.getenv("ENV_MODE", "local")
ANALYZER = os.getenv("ANALYZER", "gemini" if ENV_MODE == "gcp" else "local")
UPLOAD_DIR = os.getenv("UPLOAD_DIR", "/var/www/html/storage/uploads")
POLL_SECONDS = int(os.getenv("POLL_SECONDS", "3"))
MAX_ATTEMPTS = int(os.getenv("MAX_ATTEMPTS", "5"))
PROJECT = os.getenv("GOOGLE_CLOUD_PROJECT", "")
GEMINI_MODEL = os.getenv("GEMINI_MODEL", "gemini-3.5-flash")
GEMINI_LOCATION = os.getenv("GEMINI_LOCATION", "global")


# Schema as code: applied automatically on every start (safe to repeat), so a brand-new
# Cloud SQL database needs no manual setup. Same table as db/init.sql for local Docker.
SCHEMA_SQL = """
CREATE TABLE IF NOT EXISTS assets (
    id            SERIAL PRIMARY KEY,
    original_name TEXT NOT NULL,
    stored_name   TEXT NOT NULL,
    mime_type     TEXT NOT NULL,
    file_type     TEXT NOT NULL,
    status        TEXT NOT NULL DEFAULT 'pending'
                  CHECK (status IN ('pending','processing','done','failed','unsupported')),
    ai_result     JSONB,
    error         TEXT,
    attempts      INT NOT NULL DEFAULT 0,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS assets_stored_name_idx ON assets (stored_name);
"""


class TransientError(Exception):
    """Temporary problem (rate limit, overload, timeout): retry later."""


def log(msg):
    print(f"[worker] {msg}", flush=True)


# ---------------------------------------------------------------- database

def connect():
    return psycopg.connect(
        host=os.getenv("DB_HOST", "postgres-db"),   # a /cloudsql/... socket path on Cloud Run
        port=os.getenv("DB_PORT", "5432"),
        dbname=os.environ["DB_NAME"],
        user=os.environ["DB_USER"],
        password=os.environ["DB_PASSWORD"],
        row_factory=dict_row,
        autocommit=True,
        connect_timeout=10,
    )


def claim(conn, where_sql, params):
    """Atomically move ONE asset to 'processing' so it is never processed twice.
    A row stuck in 'processing' for 10+ minutes (crashed worker) can be re-claimed."""
    with conn.cursor() as cur:
        cur.execute(f"""
            UPDATE assets SET status = 'processing', attempts = attempts + 1, updated_at = now()
            WHERE id = (
                SELECT id FROM assets
                WHERE {where_sql}
                  AND file_type IN ('image', 'pdf', 'audio')
                  AND (status = 'pending'
                       OR (status = 'processing' AND updated_at < now() - interval '10 minutes'))
                ORDER BY id LIMIT 1
                FOR UPDATE SKIP LOCKED
            )
            RETURNING *
        """, params)
        return cur.fetchone()


def save_result(conn, asset_id, result):
    with conn.cursor() as cur:
        cur.execute("UPDATE assets SET status = 'done', ai_result = %s, error = NULL, updated_at = now() WHERE id = %s",
                    (Jsonb(result), asset_id))


def save_error(conn, asset, err, retry):
    status = "pending" if retry else "failed"
    with conn.cursor() as cur:
        cur.execute("UPDATE assets SET status = %s, error = %s, updated_at = now() WHERE id = %s",
                    (status, err[:500], asset["id"]))


def ensure_schema():
    for attempt in range(1, 7):
        try:
            with connect() as conn:
                conn.execute(SCHEMA_SQL)
            log("database schema ready")
            return
        except psycopg.OperationalError as e:
            log(f"database not reachable yet (attempt {attempt}/6): {e}")
            time.sleep(5)
    raise SystemExit("could not reach the database")


# ---------------------------------------------------------------- reading files

def read_bytes(asset):
    if ENV_MODE == "gcp":
        from google.cloud import storage
        bucket = os.environ["GCS_BUCKET"]
        return storage.Client().bucket(bucket).blob(asset["stored_name"]).download_as_bytes()
    with open(os.path.join(UPLOAD_DIR, asset["stored_name"]), "rb") as f:
        return f.read()


# ---------------------------------------------------------------- analysis: local metadata

def local_image(data, _mime):
    from PIL import Image
    with Image.open(io.BytesIO(data)) as im:
        w, h = im.size
        orientation = "landscape" if w > h else "portrait" if h > w else "square"
        return {"description": f"{w}x{h} {im.format} image ({orientation})",
                "tags": [im.format.lower(), orientation, im.mode], "width": w, "height": h}


def local_pdf(data, _mime):
    from pypdf import PdfReader
    reader = PdfReader(io.BytesIO(data))
    text = " ".join((reader.pages[i].extract_text() or "") for i in range(min(3, len(reader.pages))))
    text = " ".join(text.split())
    return {"summary": (text[:300] + "…") if len(text) > 300 else (text or "No extractable text."),
            "pages": len(reader.pages), "tags": ["pdf", f"{len(reader.pages)} pages"]}


def local_audio(data, _mime):
    from mutagen import File as AudioFile
    audio = AudioFile(io.BytesIO(data))
    seconds = round(audio.info.length, 1) if audio and audio.info else None
    return {"transcript": "Transcription requires ANALYZER=gemini.", "duration_seconds": seconds,
            "tags": ["audio", f"{seconds}s" if seconds else "unknown length"]}


LOCAL = {"image": local_image, "pdf": local_pdf, "audio": local_audio}


# ---------------------------------------------------------------- analysis: Gemini on Vertex AI

PROMPTS = {
    "image": ("Describe this image for a digital asset library. Return a one-sentence description, "
              "5-10 short lowercase tags, the main objects, and the dominant colors.",
              {"type": "OBJECT", "required": ["description", "tags"], "properties": {
                  "description": {"type": "STRING"},
                  "tags": {"type": "ARRAY", "items": {"type": "STRING"}},
                  "objects": {"type": "ARRAY", "items": {"type": "STRING"}},
                  "dominant_colors": {"type": "ARRAY", "items": {"type": "STRING"}}}}),
    "pdf": ("Summarize this document for a digital asset library. Return its title, a 2-4 sentence summary, "
            "3-5 key points, and 5-10 short lowercase topic tags.",
            {"type": "OBJECT", "required": ["summary", "tags"], "properties": {
                "title": {"type": "STRING"},
                "summary": {"type": "STRING"},
                "key_points": {"type": "ARRAY", "items": {"type": "STRING"}},
                "tags": {"type": "ARRAY", "items": {"type": "STRING"}}}}),
    "audio": ("Transcribe this audio. Return the full transcript, the spoken language, "
              "a one-sentence summary, and 3-8 short lowercase tags.",
              {"type": "OBJECT", "required": ["transcript", "tags"], "properties": {
                  "transcript": {"type": "STRING"},
                  "language": {"type": "STRING"},
                  "summary": {"type": "STRING"},
                  "tags": {"type": "ARRAY", "items": {"type": "STRING"}}}}),
}

# PHP reports some audio types with an "x-" prefix; Gemini expects the standard names
GEMINI_MIME = {"audio/x-m4a": "audio/m4a", "audio/x-wav": "audio/wav"}

_client = None


def gemini_client():
    global _client
    if _client is None:
        from google import genai
        _client = genai.Client(vertexai=True, project=PROJECT, location=GEMINI_LOCATION)
    return _client


def gemini_analyze(data, mime, file_type):
    from google.genai import errors, types
    prompt, schema = PROMPTS[file_type]
    try:
        resp = gemini_client().models.generate_content(
            model=GEMINI_MODEL,
                contents=[types.Part.from_bytes(data=data, mime_type=GEMINI_MIME.get(mime, mime)), prompt],
            config=types.GenerateContentConfig(
                response_mime_type="application/json",   # structured JSON output
                response_schema=schema,
                temperature=0.2,
            ),
        )
    except errors.APIError as e:
        if e.code in (408, 429, 500, 502, 503, 504):     # rate limit / overload: try again later
            raise TransientError(f"Gemini {e.code}: {e.message}") from e
        raise
    result = json.loads(resp.text)                      # graceful schema handling below
    if not isinstance(result, dict):
        raise ValueError("Gemini returned non-object JSON")
    result["tags"] = [str(t) for t in result.get("tags", [])][:10]
    result["model"] = GEMINI_MODEL
    return result


def analyze(asset, data):
    if ANALYZER == "gemini":
        return gemini_analyze(data, asset["mime_type"], asset["file_type"])
    return LOCAL[asset["file_type"]](data, asset["mime_type"])


# ---------------------------------------------------------------- processing

def process(conn, asset):
    """Returns True when the work is finished (success or permanent failure),
    False when it should be retried later."""
    try:
        data = read_bytes(asset)
        result = analyze(asset, data)
        save_result(conn, asset["id"], result)
        log(f"asset {asset['id']} done ({ANALYZER})")
        return True
    except TransientError as e:
        retry = asset["attempts"] < MAX_ATTEMPTS
        save_error(conn, asset, f"Rate limited, retrying (attempt {asset['attempts']}): {e}" if retry
                   else f"Gave up after {asset['attempts']} attempts: {e}", retry)
        log(f"asset {asset['id']} transient error (attempt {asset['attempts']}): {e}")
        return not retry
    except Exception as e:  # corrupt file, bad response, etc.: one bad file never crashes the worker
        retry = asset["attempts"] < 2
        save_error(conn, asset, f"{type(e).__name__}: {e}", retry)
        log(f"asset {asset['id']} error (attempt {asset['attempts']}): {type(e).__name__}: {e}")
        return not retry


def handle_object(conn, object_name):
    """Called for each Cloud Storage upload event."""
    asset = claim(conn, "stored_name = %s", (object_name,))
    if asset is None:
        log(f"no pending asset for {object_name} (duplicate event or unsupported); acknowledging")
        return True
    return process(conn, asset)


# ---------------------------------------------------------------- run modes

def run_local_polling():
    while True:
        try:
            with connect() as conn:
                while True:
                    asset = claim(conn, "TRUE", ())
                    if asset:
                        done = process(conn, asset)
                        if not done:
                            time.sleep(min(60, 2 ** asset["attempts"]) + random.random())  # backoff
                    else:
                        time.sleep(POLL_SECONDS)
        except psycopg.OperationalError as e:
            log(f"database unavailable, retrying: {e}")
            time.sleep(5)


def run_pubsub_pull():
    from google.cloud import pubsub_v1
    subscriber = pubsub_v1.SubscriberClient()
    path = subscriber.subscription_path(PROJECT, os.environ["PUBSUB_SUBSCRIPTION"])

    def callback(message):
        name = message.attributes.get("objectId")
        try:
            with connect() as conn:
                done = handle_object(conn, name)
        except Exception as e:
            log(f"error handling {name}: {e}")
            done = False
        message.ack() if done else message.nack()   # nack -> Pub/Sub redelivers later

    flow = pubsub_v1.types.FlowControl(max_messages=4)
    log(f"listening on {path}")
    subscriber.subscribe(path, callback=callback, flow_control=flow).result()


class PushHandler(BaseHTTPRequestHandler):
    """Cloud Run endpoint for a Pub/Sub push subscription.
    2xx = acknowledge; anything else = Pub/Sub retries with exponential backoff."""

    def do_GET(self):  # health check
        self._reply(200, b"ok")

    def do_POST(self):
        try:
            envelope = json.loads(self.rfile.read(int(self.headers.get("Content-Length", 0))))
            name = envelope["message"]["attributes"]["objectId"]
        except Exception:
            self._reply(400, b"bad Pub/Sub message")  # malformed: never retry forever
            return
        try:
            with connect() as conn:
                done = handle_object(conn, name)
        except Exception as e:
            log(f"error handling {name}: {e}")
            done = False
        self._reply(204 if done else 503, b"")

    def _reply(self, code, body):
        self.send_response(code)
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


def main():
    log(f"started: ENV_MODE={ENV_MODE}, ANALYZER={ANALYZER}"
        + (f", model={GEMINI_MODEL}" if ANALYZER == "gemini" else ""))
    ensure_schema()
    if ENV_MODE != "gcp":
        run_local_polling()
    elif os.getenv("PORT"):
        ThreadingHTTPServer(("", int(os.environ["PORT"])), PushHandler).serve_forever()
    else:
        run_pubsub_pull()


if __name__ == "__main__":
    main()