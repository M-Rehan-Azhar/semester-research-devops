"""End-to-end tests against the running stack (Docker Compose in CI).

    E2E_FRONTEND_URL=http://localhost:4200 E2E_BACKEND_URL=http://localhost:8000 pytest -v e2e

Only the Python standard library + pytest. Every request goes over real HTTP:
browser-facing calls through the frontend's nginx (/api proxy), CORS checks
directly against the PHP container, and the research flow ends in the internal
ml-service. The prediction for the reference post must equal the original
research code's output.
"""
from __future__ import annotations

import json
import os
import socket
import time
import urllib.error
import urllib.request
import uuid
from pathlib import Path
from urllib.parse import urlparse

import pytest

FRONTEND = os.environ.get("E2E_FRONTEND_URL", "http://localhost:4200").rstrip("/")
BACKEND = os.environ.get("E2E_BACKEND_URL", "http://localhost:8000").rstrip("/")
ALLOWED_ORIGIN = os.environ.get("E2E_ALLOWED_ORIGIN", "http://localhost:4200")
ROOT = Path(__file__).resolve().parents[1]
FIXTURES = ROOT / "backend-php" / "tests" / "fixtures"


def call(method: str, url: str, body=None, token: str | None = None, headers: dict | None = None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(url, data=data, method=method)
    if not any(k.lower() == "accept" for k in (headers or {})):
        req.add_header("Accept", "application/json")
    if body is not None:
        req.add_header("Content-Type", "application/json")
    if token:
        req.add_header("Authorization", f"Bearer {token}")
    for k, v in (headers or {}).items():
        req.add_header(k, v)
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            raw = r.read()
            return r.status, dict(r.headers), (json.loads(raw) if raw and "json" in r.headers.get("Content-Type", "") else raw)
    except urllib.error.HTTPError as e:
        raw = e.read()
        try:
            parsed = json.loads(raw)
        except ValueError:
            parsed = raw
        return e.code, dict(e.headers), parsed


def api(method, path, body=None, token=None):
    return call(method, FRONTEND + path, body, token)


@pytest.fixture(scope="session", autouse=True)
def stack_ready():
    deadline = time.time() + 120
    while time.time() < deadline:
        try:
            status, _, body = api("GET", "/api/health")
            if status == 200 and body.get("status") == "ok":
                return
        except (urllib.error.URLError, OSError):
            pass
        time.sleep(2)
    pytest.fail("stack did not become healthy within 120 s")


@pytest.fixture(scope="session")
def sample():
    return json.loads((FIXTURES / "sample_payload.json").read_text())


@pytest.fixture(scope="session")
def user():
    email = f"e2e-{uuid.uuid4().hex[:10]}@example.com"
    status, _, body = api("POST", "/api/auth/register",
                          {"name": "E2E Tester", "email": email, "password": "e2e-password-1"})
    assert status == 201, body
    return {"email": email, "password": "e2e-password-1", "token": body["token"]}


# ------------------------------------------------------------------ frontend + health
def test_frontend_serves_angular_app_and_spa_routes():
    for path in ("/", "/history"):
        status, headers, body = call("GET", FRONTEND + path, headers={"Accept": "text/html"})
        assert status == 200 and b"<app-root" in body, path


def test_health_through_nginx_reports_model_service():
    status, _, body = api("GET", "/api/health")
    assert status == 200
    assert body["service"] == "backend-php"
    assert body["ml_service"]["status"] == "ok"
    assert body["heads"] == ["reach", "rav"]


def test_schema_and_model_card():
    _, _, schema = api("GET", "/api/schema")
    assert len(schema["features"]) == 17
    _, _, card = api("GET", "/api/model-card")
    rav = card["heads"]["rav"]
    assert rav["test_metrics"]["roc_auc"] > rav["followers_only_baseline"]["roc_auc"]


def test_model_service_is_not_published_to_the_host():
    host = urlparse(BACKEND).hostname or "localhost"
    with socket.socket() as s:
        s.settimeout(2)
        assert s.connect_ex((host, 5001)) != 0, "ml-service must stay internal"


# ------------------------------------------------------------------ user flows
def test_register_login_me_logout(user):
    status, _, body = api("POST", "/api/auth/register",
                          {"name": "Again", "email": user["email"], "password": "whatever-123"})
    assert status == 409
    status, _, body = api("POST", "/api/auth/login", {"email": user["email"], "password": "wrong-password"})
    assert status == 401
    status, _, body = api("POST", "/api/auth/login", {"email": user["email"], "password": user["password"]})
    assert status == 200
    token = body["token"]
    status, _, me = api("GET", "/api/auth/me", token=token)
    assert status == 200 and me["user"]["email"] == user["email"]
    status, _, _ = api("POST", "/api/auth/logout", {}, token=token)
    assert status == 204
    status, _, _ = api("GET", "/api/auth/me", token=token)
    assert status == 401


def test_catalog_listing_and_details():
    status, _, page = api("GET", "/api/catalog?platform=Instagram&per_page=5")
    assert status == 200 and len(page["items"]) == 5 and page["total"] > 5
    assert all(i["platform"] == "Instagram" for i in page["items"])
    post_id = page["items"][0]["post_id"]
    status, _, post = api("GET", f"/api/catalog/{post_id}")
    assert status == 200 and post["input"]["platform"] == "Instagram"
    assert set(post["outcome"]) == {"reach", "rav"}
    assert api("GET", "/api/catalog/999999")[0] == 404


# ------------------------------------------------------------------ research flows
def test_prediction_matches_research_reference(sample):
    reference = json.loads((FIXTURES / "reference_responses.json").read_text())[0]
    assert reference["input"] == sample
    status, _, got = api("POST", "/api/predict", sample)
    assert status == 200, got
    for head in ("reach", "rav"):
        assert abs(got[head]["probability"] - reference["predict"][head]["probability"]) < 1e-9
        assert got[head]["label"] == reference["predict"][head]["label"]
    assert [c["feature"] for c in got["explanation"]["rav"]] == \
           [c["feature"] for c in reference["predict"]["explanation"]["rav"]]


def test_prediction_rejects_leaky_or_invalid_input(sample):
    status, _, body = api("POST", "/api/predict", dict(sample, likes=100))
    assert status == 400 and "likes" in body["extra"]
    status, _, body = api("POST", "/api/predict", dict(sample, platform="MySpace"))
    assert status == 400 and "platform" in body["fields"]


def test_planner_is_evidence_gated(sample):
    status, _, plan = api("POST", "/api/plan", sample)
    assert status == 200
    assert plan["verdict"] == "no_supported_lever" and plan["plans"] == []
    assert plan["ungated_optimum"]["probability"] >= plan["current"]


def test_submit_and_manage_prediction_records(user):
    token = user["token"]
    assert api("GET", "/api/records")[0] == 401
    _, _, post = api("GET", "/api/catalog/3")
    status, _, rec = api("POST", "/api/records",
                         {"title": "E2E catalog post", "catalog_post_id": 3, "input": post["input"]}, token)
    assert status == 201, rec
    assert rec["result"]["actual_outcome"] == post["outcome"]
    assert rec["rav_probability"] == rec["result"]["rav"]["probability"]

    _, _, listing = api("GET", "/api/records", token=token)
    assert rec["id"] in [r["id"] for r in listing["items"]]
    status, _, shown = api("GET", f"/api/records/{rec['id']}", token=token)
    assert status == 200 and shown["title"] == "E2E catalog post"

    _, _, other = api("POST", "/api/auth/register",
                      {"name": "Other User", "email": f"o-{uuid.uuid4().hex[:8]}@example.com", "password": "other-pass-1"})
    assert api("GET", f"/api/records/{rec['id']}", token=other["token"])[0] == 404
    assert api("DELETE", f"/api/records/{rec['id']}", token=other["token"])[0] == 404

    assert api("DELETE", f"/api/records/{rec['id']}", token=token)[0] == 204
    assert api("GET", f"/api/records/{rec['id']}", token=token)[0] == 404


# ------------------------------------------------------------------ CORS across container boundaries
def test_cors_allows_only_configured_origin():
    status, headers, _ = call("OPTIONS", BACKEND + "/api/predict",
                              headers={"Origin": ALLOWED_ORIGIN, "Access-Control-Request-Method": "POST"})
    assert status == 204
    assert headers.get("Access-Control-Allow-Origin") == ALLOWED_ORIGIN
    _, headers, _ = call("GET", BACKEND + "/api/health", headers={"Origin": "http://evil.example"})
    assert "Access-Control-Allow-Origin" not in headers
