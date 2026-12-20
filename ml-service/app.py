"""ml-service: internal scoring microservice for the trained CatBoost models.

Only the PHP backend talks to this service (over localhost in development and
over the Docker network in production). It is deliberately tiny:

    GET  /health      liveness, loaded heads, model version
    POST /v1/score    {"heads": [...], "features": [...19], "rows": [[...], ...]}
                      -> {"scores": {"rav": [raw probabilities], ...}}
    POST /v1/shap     {"heads": [...], "features": [...19], "row": [...]}
                      -> {"shap": {"rav": {"contributions": [...19], "bias": b}, ...}}

If ML_SERVICE_TOKEN is set, every /v1 request must send the same value in the
X-Internal-Token header (shared secret between PHP and this service).
"""

from __future__ import annotations

import hmac
import logging
import os
from pathlib import Path

from flask import Flask, jsonify, request

from model_runtime import MODEL_FEATURES, MatrixError, ModelRuntime

BASE = Path(__file__).resolve().parent
RUNTIME = ModelRuntime(os.environ.get("MODEL_DIR", BASE / "models"))
TOKEN = os.environ.get("ML_SERVICE_TOKEN", "")

app = Flask(__name__)
app.json.sort_keys = False
logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")


@app.before_request
def check_token():
    if TOKEN and request.path.startswith("/v1/"):
        sent = request.headers.get("X-Internal-Token", "")
        if not hmac.compare_digest(sent, TOKEN):
            return jsonify(error="invalid internal token"), 401
    return None


@app.get("/health")
def health():
    return jsonify(status="ok", service="ml-service", model_version=RUNTIME.model_version,
                   heads=list(RUNTIME.models), features=MODEL_FEATURES)


def _body() -> dict:
    body = request.get_json(silent=True)
    if not isinstance(body, dict):
        raise MatrixError("expected a JSON object")
    return body


@app.post("/v1/score")
def score():
    try:
        b = _body()
        return jsonify(scores=RUNTIME.score(b.get("heads"), b.get("features"), b.get("rows")))
    except MatrixError as exc:
        return jsonify(error=str(exc)), 400


@app.post("/v1/shap")
def shap():
    try:
        b = _body()
        return jsonify(shap=RUNTIME.shap(b.get("heads"), b.get("features"), b.get("row")))
    except MatrixError as exc:
        return jsonify(error=str(exc)), 400


@app.errorhandler(Exception)
def unexpected(exc):  # pragma: no cover - logged for operators
    from werkzeug.exceptions import HTTPException
    if isinstance(exc, HTTPException):
        return jsonify(error=exc.description), exc.code
    app.logger.exception("ml-service failure")
    return jsonify(error="scoring failed"), 500


if __name__ == "__main__":
    # Development server; Docker uses gunicorn.
    app.run(host=os.environ.get("ML_HOST", "127.0.0.1"), port=int(os.environ.get("ML_PORT", "5001")))
