"""ML quality gate + novelty checks on a frozen held-out slice.

The slice (3,000 posts) comes from the user-disjoint test split; it holds no
IDs and no engagement columns. The gate fails if the shipped models are worse
than their own model card, if calibrated probabilities drift, or if the
research claims behind the novelty stop holding:

* RAV (Reach-Adjusted Virality) must beat a followers-only baseline;
* RAV labels must be (nearly) independent of audience size, unlike the
  original reach label.
"""
import json
from pathlib import Path

import numpy as np
import pandas as pd
import pytest
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score

from model_runtime import MODEL_FEATURES, prepare_features

ROOT = Path(__file__).resolve().parents[1]
FIXTURE = ROOT / "tests" / "fixtures" / "eval_sample.csv"
CARD = json.loads((ROOT / "models" / "model_card.json").read_text(encoding="utf-8"))
AUC_TOLERANCE = 0.03
MAX_ECE = 0.05


def ece(y, p, bins=15):
    idx = np.clip(np.digitize(p, np.linspace(0, 1, bins + 1)) - 1, 0, bins - 1)
    return sum((idx == b).mean() * abs(p[idx == b].mean() - y[idx == b].mean())
               for b in range(bins) if (idx == b).any())


@pytest.fixture(scope="module")
def scored(runtime):
    df = pd.read_csv(FIXTURE)
    rows = prepare_features(df).astype(object).values.tolist()
    raw = runtime.score(["reach", "rav"], MODEL_FEATURES, rows)
    out = {}
    for head in ("reach", "rav"):
        cal = CARD["heads"][head]["calibration"]
        out[head] = (df[f"y_{head}"].to_numpy(), np.interp(raw[head], cal["x"], cal["y"]))
    return df, out


@pytest.mark.parametrize("head", ["reach", "rav"])
def test_auc_not_below_model_card(scored, head):
    _, out = scored
    y, p = out[head]
    assert roc_auc_score(y, p) >= CARD["heads"][head]["test_metrics"]["roc_auc"] - AUC_TOLERANCE


@pytest.mark.parametrize("head", ["reach", "rav"])
def test_probabilities_calibrated(scored, head):
    _, out = scored
    y, p = out[head]
    assert 0 <= p.min() and p.max() <= 1
    assert ece(y, p) <= MAX_ECE


def test_rav_beats_followers_only_baseline(scored):
    """Novelty: RAV carries signal beyond audience size."""
    df, out = scored
    y, p = out["rav"]
    x = np.log1p(df[["followers"]].to_numpy())
    half = len(df) // 2
    lr = LogisticRegression().fit(x[:half], y[:half])
    baseline = roc_auc_score(y[half:], lr.predict_proba(x[half:])[:, 1])
    assert roc_auc_score(y[half:], p[half:]) > baseline
    card = CARD["heads"]["rav"]
    assert card["test_metrics"]["roc_auc"] > card["followers_only_baseline"]["roc_auc"]


def test_reach_label_is_an_audience_label_but_rav_is_not(scored):
    """The audit finding: the original label tracks followers, RAV does not."""
    df, out = scored
    auc_reach = roc_auc_score(out["reach"][0], df["followers"])
    auc_rav = roc_auc_score(out["rav"][0], df["followers"])
    assert auc_reach > 0.8
    assert abs(auc_rav - 0.5) < 0.1
