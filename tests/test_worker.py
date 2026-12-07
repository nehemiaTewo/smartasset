"""Unit tests for the AI worker. Google Cloud Storage and Gemini are replaced with
fakes, so the tests run anywhere (laptop or GitHub Actions) with only a Postgres database."""
import json
import os
import sys
import threading
import urllib.error
import urllib.request

import pytest

os.environ.setdefault("DB_HOST", "localhost")
os.environ.setdefault("DB_PORT", "5432")
os.environ.setdefault("DB_NAME", "assets_db")
os.environ.setdefault("DB_USER", "postgres")
os.environ.setdefault("DB_PASSWORD", "postgres")
os.environ.update(ENV_MODE="gcp", ANALYZER="gemini", GOOGLE_CLOUD_PROJECT="test", GCS_BUCKET="test", MAX_ATTEMPTS="3")
sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "worker"))
import worker as w  # noqa: E402
from google.genai import errors  # noqa: E402

PORT = 18080
state = {"rate_limited_calls": 0, "fail_rate_limit_times": 2}


class FakeResponse:
    def __init__(self, text):
        self.text = text


class FakeModels:
    def generate_content(self, model, contents, config):
        data = contents[0].inline_data.data.decode()
        state["last_mime"] = contents[0].inline_data.mime_type
        assert config.response_mime_type == "application/json"   # structured output requested
        if "ratelimited" in data:
            state["rate_limited_calls"] += 1
            if state["rate_limited_calls"] <= state["fail_rate_limit_times"]:
                raise errors.APIError(429, {"error": {"code": 429, "message": "Resource exhausted", "status": "RESOURCE_EXHAUSTED"}})
            return FakeResponse(json.dumps({"summary": "A report", "tags": ["report"]}))
        if "badjson" in data:
            return FakeResponse("this is not json")
        return FakeResponse(json.dumps({"description": "A red car", "tags": ["car", "red"]}))


class FakeClient:
    models = FakeModels()


@pytest.fixture(scope="module", autouse=True)
def server():
    w.ensure_schema()
    w.read_bytes = lambda asset: b"bytes-of-" + asset["stored_name"].encode()   # fake Cloud Storage
    w._client = FakeClient()                                                   # fake Gemini
    srv = w.ThreadingHTTPServer(("127.0.0.1", PORT), w.PushHandler)
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    yield
    srv.shutdown()


@pytest.fixture
def db():
    conn = w.connect()
    conn.execute("DELETE FROM assets")
    state.update(rate_limited_calls=0, fail_rate_limit_times=2)
    yield conn
    conn.close()


def add(db, name, mime, ftype, status="pending"):
    return db.execute("INSERT INTO assets (original_name, stored_name, mime_type, file_type, status) "
                      "VALUES (%s, %s, %s, %s, %s) RETURNING id", (name, name, mime, ftype, status)).fetchone()["id"]


def row(db, asset_id):
    return db.execute("SELECT * FROM assets WHERE id = %s", (asset_id,)).fetchone()


def push(object_name=None, raw=None):
    body = raw if raw is not None else json.dumps(
        {"message": {"attributes": {"objectId": object_name, "eventType": "OBJECT_FINALIZE"}, "data": ""}}).encode()
    req = urllib.request.Request(f"http://127.0.0.1:{PORT}/", data=body, method="POST")
    try:
        return urllib.request.urlopen(req).status
    except urllib.error.HTTPError as e:
        return e.code


def test_upload_event_is_processed_and_json_saved(db):
    asset = add(db, "car.png", "image/png", "image")
    assert push("car.png") == 204
    r = row(db, asset)
    assert r["status"] == "done"
    assert r["ai_result"]["tags"] == ["car", "red"]
    assert r["ai_result"]["model"] == w.GEMINI_MODEL


def test_duplicate_event_does_not_reprocess(db):
    asset = add(db, "car.png", "image/png", "image")
    push("car.png")
    assert push("car.png") == 204
    assert row(db, asset)["attempts"] == 1


def test_unsupported_file_is_never_sent_to_ai(db):
    asset = add(db, "notes.txt", "text/plain", "other", status="unsupported")
    assert push("notes.txt") == 204
    assert row(db, asset)["status"] == "unsupported"


def test_malformed_message_is_rejected(db):
    assert push(raw=b"{not json") == 400


def test_rate_limit_retries_then_succeeds(db):
    asset = add(db, "ratelimited.pdf", "application/pdf", "pdf")
    assert push("ratelimited.pdf") == 503          # Pub/Sub will retry with backoff
    assert row(db, asset)["status"] == "pending"
    assert "Rate limited" in row(db, asset)["error"]
    assert push("ratelimited.pdf") == 503
    assert push("ratelimited.pdf") == 204
    assert row(db, asset)["status"] == "done"


def test_rate_limit_gives_up_after_max_attempts(db):
    state["fail_rate_limit_times"] = 99
    asset = add(db, "ratelimited.pdf", "application/pdf", "pdf")
    codes = [push("ratelimited.pdf") for _ in range(3)]
    assert codes == [503, 503, 204]
    assert row(db, asset)["status"] == "failed"


def test_bad_ai_response_fails_gracefully(db):
    asset = add(db, "badjson.png", "image/png", "image")
    push("badjson.png")
    push("badjson.png")
    r = row(db, asset)
    assert r["status"] == "failed"
    assert "JSONDecodeError" in r["error"]


def test_health_check():
    assert urllib.request.urlopen(f"http://127.0.0.1:{PORT}/").status == 200


def test_audio_mime_is_normalized_for_gemini(db):
    asset = add(db, "memo.m4a", "audio/x-m4a", "audio")
    assert push("memo.m4a") == 204
    assert state["last_mime"] == "audio/m4a"
    assert row(db, asset)["status"] == "done"