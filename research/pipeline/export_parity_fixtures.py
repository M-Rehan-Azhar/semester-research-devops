"""Export Python reference outputs that the PHP test suite must reproduce.

    python research/pipeline/export_parity_fixtures.py

Writes backend-php/tests/fixtures/:
  feature_parity.json      raw records -> expected 19-column model rows
  calibration_parity.json  raw scores  -> expected isotonic-calibrated values
  reference_responses.json full predict + plan responses of the original
                           Python service for several posts (checked by the
                           PHP integration tests against the live ml-service)
"""
from __future__ import annotations

import json
from pathlib import Path

import numpy as np
import pandas as pd

from reference_service import INPUT_FEATURES, ViralityService, prepare_features

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "backend-php" / "tests" / "fixtures"
MODELS = ROOT / "ml-service" / "models"
EVAL = ROOT / "ml-service" / "tests" / "fixtures" / "eval_sample.csv"


def py(v):
    return v.item() if hasattr(v, "item") else v


def main() -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    df = pd.read_csv(EVAL)
    records = [{k: py(v) for k, v in r.items()} for r in df[INPUT_FEATURES].head(40).to_dict("records")]
    edge = dict(records[0])
    records += [
        dict(edge, sentiment_positive=0.6, sentiment_negative=-0.1, sentiment_neutral=0.5, day_of_week=6),
        dict(edge, sentiment_positive=0.0, sentiment_negative=0.0, sentiment_neutral=0.0, day_of_week=5),
        dict(edge, sentiment_positive=1.4, sentiment_negative=0.2, sentiment_neutral=0.0, day_of_week="0"),
        dict(edge, followers=0, account_age_days=30, verified=1),
    ]
    prepared = prepare_features(pd.DataFrame(records))
    rows = [[py(v) for v in row] for row in prepared.astype(object).values.tolist()]
    (OUT / "feature_parity.json").write_text(json.dumps({"records": records, "expected": rows}, indent=1))

    card = json.loads((MODELS / "model_card.json").read_text())
    calib = {}
    for head, meta in card["heads"].items():
        x = np.asarray(meta["calibration"]["x"])
        raw = np.unique(np.concatenate([np.linspace(0, 1, 401), x, (x[:-1] + x[1:]) / 2, [x[0] - 0.01, x[-1] + 0.01]]))
        raw = raw[(raw >= 0) & (raw <= 1)]
        calib[head] = {"raw": raw.tolist(), "calibrated": np.interp(raw, x, meta["calibration"]["y"]).tolist()}
    (OUT / "calibration_parity.json").write_text(json.dumps(calib))

    svc = ViralityService(MODELS)
    payload = json.loads((OUT / "sample_payload.json").read_text())
    posts = [payload] + [{k: py(v) for k, v in r.items()} for r in df[INPUT_FEATURES].iloc[[3, 250, 1777]].to_dict("records")]
    refs = []
    for p in posts:
        rec = {k: (str(v) if k == "day_of_week" else v) for k, v in p.items()}
        pred = svc.predict(rec)
        pred["explanation"] = {"rav": svc.explain(rec, "rav"), "reach": svc.explain(rec, "reach")}
        refs.append({"input": p, "predict": json.loads(json.dumps(pred, default=py)),
                     "plan": json.loads(json.dumps(svc.plan(rec, "rav"), default=py))})
    (OUT / "reference_responses.json").write_text(json.dumps(refs, indent=1))
    print("wrote parity fixtures to", OUT.relative_to(ROOT))


if __name__ == "__main__":
    main()
