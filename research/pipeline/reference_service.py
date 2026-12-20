"""Reference implementation (test oracle) of the original Python serving logic.

The production backend is PHP (backend-php/). This file keeps the original
Python ViralityService from the semester project so that
export_parity_fixtures.py can produce expected outputs, and the PHP test suite
can prove the port reproduces them (features, calibration, predictions, planner).
It is NOT used by the running application.
"""

from __future__ import annotations

import json
import sys
from itertools import product
from pathlib import Path

import numpy as np
import pandas as pd

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "ml-service"))
from model_runtime import (  # noqa: E402
    CATEGORICAL_FEATURES,
    INPUT_FEATURES,
    MODEL_FEATURES,
    prepare_features,
)

# Features the author controls at posting time (used by the posting planner).
CONTROLLABLE = {
    "hour_of_day": list(range(1, 24)),
    "day_of_week": [str(d) for d in range(7)],
    "media_type": ["Image", "Link", "Poll", "Text", "Video"],
    "num_hashtags": [0, 1, 2, 3, 5, 7, 10],
}

FRIENDLY = {
    "platform": "Platform", "hour_of_day": "Posting hour", "day_of_week": "Day of week",
    "is_weekend": "Weekend", "followers": "Followers", "account_age_days": "Account age",
    "verified": "Verified account", "topic": "Topic", "language": "Language",
    "content_length": "Content length", "media_type": "Media type",
    "num_hashtags": "Hashtags", "sentiment_category": "Sentiment",
    "sentiment_positive": "Positive tone", "sentiment_negative": "Negative tone",
    "sentiment_neutral": "Neutral tone", "toxicity_score": "Toxicity",
    "location": "Region", "follower_growth_rate": "Follower growth rate",
}
DAYS = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"]


class IsotonicCurve:
    """Piecewise-linear isotonic calibration stored as plain JSON arrays."""

    def __init__(self, x, y):
        self.x = np.asarray(x, dtype=float)
        self.y = np.asarray(y, dtype=float)

    def __call__(self, p):
        return np.interp(np.asarray(p, dtype=float), self.x, self.y)


class ViralityService:
    def __init__(self, model_dir: Path | str):
        from catboost import CatBoostClassifier  # imported lazily for fast tests

        model_dir = Path(model_dir)
        self.card = json.loads((model_dir / "model_card.json").read_text(encoding="utf-8"))
        self.schema = self.card["schema"]
        self.heads = {}
        for name, head in self.card["heads"].items():
            model = CatBoostClassifier()
            model.load_model(str(model_dir / head["file"]))
            self.heads[name] = {
                "model": model,
                "calibrate": IsotonicCurve(head["calibration"]["x"], head["calibration"]["y"]),
                "threshold": float(head["threshold"]),
                "meta": head,
            }
        self.follower_quantiles = np.asarray(self.card["follower_quantiles"], dtype=float)

    # ------------------------------------------------------------ core
    def _score(self, frame: pd.DataFrame, head: str):
        h = self.heads[head]
        raw = h["model"].predict_proba(frame)[:, 1]
        return raw, h["calibrate"](raw)

    def predict(self, record: dict) -> dict:
        frame = prepare_features(pd.DataFrame([record]))
        result = {}
        for name, h in self.heads.items():
            raw, cal = self._score(frame, name)
            p = float(cal[0])
            result[name] = {
                "probability": p,
                "raw_score": float(raw[0]),
                "threshold": h["threshold"],
                "prediction": int(p >= h["threshold"]),
                "label": h["meta"]["labels"][int(p >= h["threshold"])],
                "base_rate": h["meta"]["base_rate"],
                "lift": p / h["meta"]["base_rate"] if h["meta"]["base_rate"] else None,
            }
        followers = float(record["followers"])
        result["audience_percentile"] = float(
            np.searchsorted(self.follower_quantiles, followers, side="right")
            / len(self.follower_quantiles) * 100)
        return result

    def explain(self, record: dict, head: str = "rav", top: int = 6) -> list[dict]:
        """Per-prediction SHAP contributions (log-odds of the raw model)."""
        from catboost import Pool

        frame = prepare_features(pd.DataFrame([record]))
        model = self.heads[head]["model"]
        pool = Pool(frame, cat_features=CATEGORICAL_FEATURES)
        shap = model.get_feature_importance(data=pool, type="ShapValues")[0][:-1]
        rows = []
        for feature, value in zip(MODEL_FEATURES, shap, strict=False):
            shown = frame.iloc[0][feature]
            if feature == "day_of_week":
                shown = DAYS[int(shown)]
            elif isinstance(shown, float):
                shown = round(shown, 2) if abs(shown) >= 1 else round(shown, 3)
            rows.append({"feature": feature, "label": FRIENDLY.get(feature, feature),
                         "value": shown, "contribution": float(value)})
        rows.sort(key=lambda r: abs(r["contribution"]), reverse=True)
        return rows[:top]

    def _best_combos(self, base: dict, levers: list[str], head: str, top: int):
        options = [CONTROLLABLE[name] for name in levers]
        grid = list(product(*options))
        frame = pd.DataFrame([{**base, **dict(zip(levers, combo, strict=False))} for combo in grid])
        _, cal = self._score(prepare_features(frame), head)
        plans, seen = [], set()
        for i in np.argsort(-cal, kind="stable"):
            settings = {**{k: base[k] for k in CONTROLLABLE}, **dict(zip(levers, grid[i], strict=False))}
            settings["day_of_week"] = str(settings["day_of_week"])
            key = tuple(settings.values())
            if key in seen:
                continue
            seen.add(key)
            settings["day_name"] = DAYS[int(settings["day_of_week"])]
            plans.append({"settings": settings, "probability": float(cal[i])})
            if len(plans) == top:
                break
        return plans

    def plan(self, record: dict, head: str = "rav", top: int = 3) -> dict:
        """Evidence-gated posting planner.

        Only levers whose effect on the RAV label is statistically supported in
        the training data (chi-square, Bonferroni-corrected; see
        ``research/pipeline/common.lever_evidence``) may be changed. Optimising the model over
        unsupported levers mostly exploits noise (the optimizer's curse), so that
        'ungated' optimum is returned separately and flagged, never recommended.
        """
        base = {k: record[k] for k in INPUT_FEATURES}
        base["day_of_week"] = str(base["day_of_week"])
        current = float(self._score(prepare_features(pd.DataFrame([base])), head)[1][0])
        evidence = self.card.get("lever_evidence", {})
        supported = [n for n in CONTROLLABLE if evidence.get(n, {}).get("supported")]

        plans = self._best_combos(base, supported, head, top) if supported else []
        for p in plans:
            p["gain"] = p["probability"] - current
        ungated = self._best_combos(base, list(CONTROLLABLE), head, 1)[0]
        ungated["gain"] = ungated["probability"] - current

        levers = {}
        for name, options in CONTROLLABLE.items():
            f = pd.DataFrame([{**base, name: o} for o in options])
            _, p = self._score(prepare_features(f), head)
            ev = evidence.get(name, {})
            levers[name] = {
                "supported": bool(ev.get("supported", False)),
                "p_value": ev.get("p_value"),
                "model": [{"option": DAYS[int(o)] if name == "day_of_week" else o,
                           "probability": float(v)} for o, v in zip(options, p, strict=False)],
                "observed": ev.get("options", []),
            }
        return {"head": head, "current": current, "supported_levers": supported,
                "plans": plans, "ungated_optimum": ungated, "levers": levers,
                "verdict": ("supported" if supported else "no_supported_lever")}
