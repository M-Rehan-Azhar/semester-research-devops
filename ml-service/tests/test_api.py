import pandas as pd

from model_runtime import MODEL_FEATURES, prepare_features

SAMPLE = {
    "platform": "Instagram", "hour_of_day": 9, "day_of_week": 6, "followers": 11218,
    "account_age_days": 1923, "verified": 0, "topic": "Food", "language": "English",
    "content_length": 41, "media_type": "Image", "num_hashtags": 0,
    "sentiment_category": "Positive", "sentiment_positive": 0.66, "sentiment_negative": 0.145,
    "sentiment_neutral": 0.194, "toxicity_score": 35.0, "location": "North America",
}


def matrix(records):
    frame = prepare_features(pd.DataFrame(records))
    return frame.astype(object).values.tolist()


def test_health(client):
    body = client.get("/health").get_json()
    assert body["status"] == "ok" and set(body["heads"]) == {"reach", "rav"}
    assert body["features"] == MODEL_FEATURES


def test_score_returns_raw_probabilities(client):
    rows = matrix([SAMPLE, dict(SAMPLE, followers=5_000_000)])
    r = client.post("/v1/score", json={"heads": ["reach", "rav"], "features": MODEL_FEATURES, "rows": rows})
    assert r.status_code == 200, r.get_json()
    scores = r.get_json()["scores"]
    for head in ("reach", "rav"):
        assert len(scores[head]) == 2 and all(0 <= p <= 1 for p in scores[head])
    # audience size drives the reach head (the paper's reach confound)
    assert scores["reach"][1] > scores["reach"][0]


def test_shap_sums_to_log_odds(client, runtime):
    import math
    row = matrix([SAMPLE])[0]
    body = client.post("/v1/shap", json={"heads": ["rav"], "features": MODEL_FEATURES, "row": row}).get_json()
    shap = body["shap"]["rav"]
    assert len(shap["contributions"]) == len(MODEL_FEATURES)
    raw = runtime.score(["rav"], MODEL_FEATURES, [row])["rav"][0]
    assert abs(sum(shap["contributions"]) + shap["bias"] - math.log(raw / (1 - raw))) < 1e-6


def test_rejects_wrong_matrix(client):
    row = matrix([SAMPLE])[0]
    assert client.post("/v1/score", json={"heads": ["rav"], "features": MODEL_FEATURES[::-1],
                                          "rows": [row]}).status_code == 400
    assert client.post("/v1/score", json={"heads": ["viral"], "features": MODEL_FEATURES,
                                          "rows": [row]}).status_code == 400
    assert client.post("/v1/score", json={"heads": ["rav"], "features": MODEL_FEATURES,
                                          "rows": [row[:-1]]}).status_code == 400
    bad = list(row)
    bad[3] = "lots"
    assert client.post("/v1/score", json={"heads": ["rav"], "features": MODEL_FEATURES,
                                          "rows": [bad]}).status_code == 400
    assert client.post("/v1/score", data="nope", content_type="application/json").status_code == 400


def test_internal_token(monkeypatch, client):
    import app as service
    monkeypatch.setattr(service, "TOKEN", "s3cret")
    row = matrix([SAMPLE])[0]
    body = {"heads": ["rav"], "features": MODEL_FEATURES, "rows": [row]}
    assert client.post("/v1/score", json=body).status_code == 401
    assert client.post("/v1/score", json=body, headers={"X-Internal-Token": "s3cret"}).status_code == 200
    assert client.get("/health").status_code == 200
