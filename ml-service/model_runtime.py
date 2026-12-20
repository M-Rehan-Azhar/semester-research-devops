"""Model runtime: the only Python code the running application needs.

Everything about the *application* (input validation, feature engineering,
calibration, thresholds, the posting planner, users and records) lives in the
PHP backend. This module only

* loads the two trained CatBoost models (pickle-free ``.cbm`` files), and
* turns a ready-made model matrix (19 columns, prepared by PHP) into raw
  model scores or SHAP contributions.

``prepare_features`` is kept here for the offline research pipeline
(``research/pipeline``) and for the PHP<->Python parity fixtures; the PHP class
``App\\Model\\FeatureBuilder`` implements exactly the same rules.
"""

from __future__ import annotations

import json
from pathlib import Path

import numpy as np
import pandas as pd

INPUT_FEATURES = [
    "platform", "hour_of_day", "day_of_week",
    "followers", "account_age_days", "verified",
    "topic", "language", "content_length", "media_type", "num_hashtags",
    "sentiment_category", "sentiment_positive", "sentiment_negative", "sentiment_neutral",
    "toxicity_score", "location",
]
RAW_FEATURES = INPUT_FEATURES
DERIVED_FEATURES = ["is_weekend", "follower_growth_rate"]
MODEL_FEATURES = INPUT_FEATURES + DERIVED_FEATURES
CATEGORICAL_FEATURES = ["platform", "day_of_week", "topic", "language",
                        "media_type", "sentiment_category", "location"]
SENTIMENT = ["sentiment_positive", "sentiment_negative", "sentiment_neutral"]
MAX_ROWS = 20_000


def prepare_features(raw: pd.DataFrame) -> pd.DataFrame:
    """Raw inputs -> model matrix (research pipeline; mirrored by PHP FeatureBuilder).

    * sentiment scores are clipped to [0, 1] and renormalised to sum to 1;
    * is_weekend is derived from day_of_week (5 = Sat, 6 = Sun);
    * follower_growth_rate = followers / (account_age_days + 1);
    * categoricals become strings, numerics floats, columns in model order.
    """
    missing = [f for f in INPUT_FEATURES if f not in raw.columns]
    if missing:
        raise ValueError(f"Missing input features: {missing}")
    out = raw[INPUT_FEATURES].copy()
    out["day_of_week"] = pd.to_numeric(out["day_of_week"]).astype(int)
    out["is_weekend"] = out["day_of_week"].isin([5, 6]).astype(float)
    for col in INPUT_FEATURES:
        if col in CATEGORICAL_FEATURES:
            out[col] = out[col].astype(str)
        else:
            out[col] = pd.to_numeric(out[col], errors="raise").astype(float)
    sent = out[SENTIMENT].clip(lower=0.0, upper=1.0)
    total = sent.sum(axis=1).replace(0, 1.0)
    out[SENTIMENT] = sent.div(total, axis=0)
    out["follower_growth_rate"] = out["followers"] / (out["account_age_days"] + 1)
    return out[MODEL_FEATURES]


class MatrixError(ValueError):
    """The request's model matrix does not match what the models expect."""


class ModelRuntime:
    def __init__(self, model_dir: Path | str):
        from catboost import CatBoostClassifier

        model_dir = Path(model_dir)
        card = json.loads((model_dir / "model_card.json").read_text(encoding="utf-8"))
        self.model_version = card["model_version"]
        self.models = {}
        for name, head in card["heads"].items():
            model = CatBoostClassifier()
            model.load_model(str(model_dir / head["file"]))
            if list(model.feature_names_) != MODEL_FEATURES:
                raise RuntimeError(f"{head['file']} expects {model.feature_names_}")
            self.models[name] = model

    # ------------------------------------------------------------ helpers
    def _heads(self, heads) -> list[str]:
        if not isinstance(heads, list) or not heads:
            raise MatrixError("'heads' must be a non-empty list")
        unknown = [h for h in heads if h not in self.models]
        if unknown:
            raise MatrixError(f"unknown heads {unknown}; available {list(self.models)}")
        return heads

    @staticmethod
    def frame(features, rows) -> pd.DataFrame:
        if features != MODEL_FEATURES:
            raise MatrixError(f"'features' must be exactly {MODEL_FEATURES}")
        if not isinstance(rows, list) or not rows:
            raise MatrixError("'rows' must be a non-empty list")
        if len(rows) > MAX_ROWS:
            raise MatrixError(f"at most {MAX_ROWS} rows per request")
        width = len(MODEL_FEATURES)
        for i, row in enumerate(rows):
            if not isinstance(row, list) or len(row) != width:
                raise MatrixError(f"row {i} must be a list of {width} values")
        frame = pd.DataFrame(rows, columns=MODEL_FEATURES)
        for col in MODEL_FEATURES:
            if col in CATEGORICAL_FEATURES:
                frame[col] = frame[col].astype(str)
            else:
                try:
                    frame[col] = pd.to_numeric(frame[col], errors="raise").astype(float)
                except (TypeError, ValueError) as exc:
                    raise MatrixError(f"column {col} must be numeric") from exc
                if not np.isfinite(frame[col].to_numpy()).all():
                    raise MatrixError(f"column {col} must be finite")
        return frame

    # ------------------------------------------------------------ API
    def score(self, heads, features, rows) -> dict[str, list[float]]:
        """Raw (uncalibrated) positive-class probabilities per head."""
        frame = self.frame(features, rows)
        return {h: self.models[h].predict_proba(frame)[:, 1].astype(float).tolist()
                for h in self._heads(heads)}

    def shap(self, heads, features, row) -> dict[str, dict]:
        """SHAP contributions (log-odds) of one row for each requested head."""
        from catboost import Pool

        frame = self.frame(features, [row])
        pool = Pool(frame, cat_features=CATEGORICAL_FEATURES)
        out = {}
        for h in self._heads(heads):
            values = self.models[h].get_feature_importance(data=pool, type="ShapValues")[0]
            out[h] = {"contributions": [float(v) for v in values[:-1]], "bias": float(values[-1])}
        return out
