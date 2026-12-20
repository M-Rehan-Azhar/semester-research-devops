"""E8 - Model comparison on both targets under the production protocol.

    python research/pipeline/model_comparison.py

Same rules as train.py for every model, so the comparison is fair:
  * user-disjoint 70/15/15 split (GroupShuffleSplit on user_id, seed 42);
  * the RAV strata are fitted on the training split only;
  * boosted models use early stopping on a 10 % inner slice of the training split;
  * every model gets the same isotonic calibration on validation and the same
    max-F1 threshold rule on calibrated validation scores;
  * test rows are touched once, for the final numbers.

Models: logistic regression (one-hot + scaled numerics), random forest,
XGBoost, LightGBM and CatBoost (the production configuration).
Writes research/results/model_comparison.json.
"""
from __future__ import annotations

import json
import time
from pathlib import Path

import numpy as np
import pandas as pd
from catboost import CatBoostClassifier
from sklearn.compose import ColumnTransformer
from sklearn.ensemble import RandomForestClassifier
from sklearn.isotonic import IsotonicRegression
from sklearn.linear_model import LogisticRegression
from sklearn.pipeline import make_pipeline
from sklearn.preprocessing import FunctionTransformer, OneHotEncoder, OrdinalEncoder, StandardScaler

from common import (
    CATEGORICAL_FEATURES,
    MODEL_FEATURES,
    RANDOM_STATE,
    TARGET_QUANTILE,
    RavStrata,
    best_f1_threshold,
    classification_metrics,
    features,
    global_target,
    load_dataset,
    paired_bootstrap_auc,
    split_grouped,
)

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "research" / "results" / "model_comparison.json"
NUMERIC = [c for c in MODEL_FEATURES if c not in CATEGORICAL_FEATURES]
CATBOOST_PARAMS = {  # production configuration per head (ml-service/models/model_card.json)
    "reach": {"depth": 5, "learning_rate": 0.05, "l2_leaf_reg": 10},
    "rav": {"depth": 7, "learning_rate": 0.06, "l2_leaf_reg": 5},
}


def log_cols(X: pd.DataFrame) -> pd.DataFrame:
    X = X.copy()
    for c in ("followers", "follower_growth_rate"):
        X[c] = np.log1p(X[c])
    return X


def fit_logistic(Xf, yf, **_):
    pre = ColumnTransformer([
        ("cat", OneHotEncoder(handle_unknown="ignore"), CATEGORICAL_FEATURES),
        ("num", StandardScaler(), NUMERIC),
    ])
    model = make_pipeline(FunctionTransformer(log_cols), pre,
                          LogisticRegression(max_iter=2000, class_weight="balanced", C=1.0))
    return model.fit(Xf, yf)


def fit_forest(Xf, yf, **_):
    pre = ColumnTransformer([
        ("cat", OrdinalEncoder(handle_unknown="use_encoded_value", unknown_value=-1), CATEGORICAL_FEATURES),
        ("num", "passthrough", NUMERIC),
    ])
    model = make_pipeline(pre, RandomForestClassifier(
        n_estimators=300, min_samples_leaf=20, max_features="sqrt",
        class_weight="balanced_subsample", n_jobs=-1, random_state=RANDOM_STATE))
    return model.fit(Xf, yf)


def as_category(X: pd.DataFrame) -> pd.DataFrame:
    X = X.copy()
    for c in CATEGORICAL_FEATURES:
        X[c] = X[c].astype("category")
    return X


def fit_xgboost(Xf, yf, Xes, yes, **_):
    from xgboost import XGBClassifier
    spw = float((yf == 0).sum() / max(1, (yf == 1).sum()))
    model = XGBClassifier(n_estimators=1000, max_depth=6, learning_rate=0.05, subsample=0.9,
                          colsample_bytree=0.9, reg_lambda=5.0, tree_method="hist",
                          enable_categorical=True, eval_metric="auc", early_stopping_rounds=60,
                          scale_pos_weight=spw, n_jobs=-1, random_state=RANDOM_STATE)
    model.fit(as_category(Xf), yf, eval_set=[(as_category(Xes), yes)], verbose=False)
    return model


def fit_lightgbm(Xf, yf, Xes, yes, **_):
    import lightgbm as lgb
    model = lgb.LGBMClassifier(n_estimators=1000, num_leaves=63, learning_rate=0.05,
                               subsample=0.9, subsample_freq=1, colsample_bytree=0.9,
                               reg_lambda=5.0, min_child_samples=40, class_weight="balanced",
                               n_jobs=-1, random_state=RANDOM_STATE, verbose=-1)
    model.fit(as_category(Xf), yf, eval_set=[(as_category(Xes), yes)], eval_metric="auc",
              callbacks=[lgb.early_stopping(60, verbose=False)])
    return model


def fit_catboost(Xf, yf, Xes, yes, head):
    model = CatBoostClassifier(iterations=1000, loss_function="Logloss", eval_metric="AUC",
                               auto_class_weights="Balanced", random_seed=RANDOM_STATE,
                               allow_writing_files=False, verbose=False, thread_count=-1,
                               **CATBOOST_PARAMS[head])
    model.fit(Xf, yf, cat_features=CATEGORICAL_FEATURES, eval_set=(Xes, yes), early_stopping_rounds=60)
    return model


MODELS = {
    "Logistic Regression": (fit_logistic, False),
    "Random Forest": (fit_forest, False),
    "XGBoost": (fit_xgboost, True),
    "LightGBM": (fit_lightgbm, True),
    "CatBoost": (fit_catboost, True),
}


def predict(model, X, booster_cat: bool) -> np.ndarray:
    if booster_cat and not isinstance(model, CatBoostClassifier):
        X = as_category(X)
    return model.predict_proba(X)[:, 1]


def main() -> None:
    t0 = time.time()
    df = load_dataset()
    X = features(df)
    tr, va, te = split_grouped(df)
    targets = {}
    threshold = float(df["viral_coefficient"].iloc[tr].quantile(TARGET_QUANTILE))
    targets["reach"] = global_target(df["viral_coefficient"], threshold)
    targets["rav"] = RavStrata().fit(df.iloc[tr]).target(df)

    rng = np.random.default_rng(RANDOM_STATE)
    es = rng.random(len(tr)) < 0.10
    fit_idx, es_idx = tr[~es], tr[es]

    results = {"protocol": {"split": "user-disjoint 70/15/15", "sizes": {"train": len(tr), "validation": len(va),
               "test": len(te)}, "calibration": "isotonic on validation", "threshold": "max F1 on calibrated validation",
               "early_stopping": "10% inner slice of train (boosted models)"}, "heads": {}}
    for head, y in targets.items():
        yt = y.iloc[te].to_numpy()
        head_out, test_scores = {}, {}
        for name, (fit, cat_native) in MODELS.items():
            start = time.time()
            if fit in (fit_logistic, fit_forest):
                model = fit(X.iloc[tr], y.iloc[tr])
            else:
                model = fit(X.iloc[fit_idx], y.iloc[fit_idx], X.iloc[es_idx], y.iloc[es_idx], head=head)
            seconds = time.time() - start
            pv, pt = predict(model, X.iloc[va], cat_native), predict(model, X.iloc[te], cat_native)
            iso = IsotonicRegression(out_of_bounds="clip", y_min=0, y_max=1).fit(pv, y.iloc[va])
            pv_cal, pt_cal = iso.predict(pv), iso.predict(pt)
            metrics = classification_metrics(yt, pt_cal, best_f1_threshold(y.iloc[va], pv_cal))
            metrics["roc_auc_raw"] = classification_metrics(yt, pt, 0.5)["roc_auc"]
            metrics["train_seconds"] = round(seconds, 1)
            head_out[name] = metrics
            test_scores[name] = pt
            print(f"[{head}] {name:20s} auc={metrics['roc_auc_raw']:.4f} pr={metrics['pr_auc']:.4f} "
                  f"f1={metrics['f1']:.4f} ece={metrics['ece']:.4f} t={seconds:.0f}s", flush=True)
        ranked = sorted(head_out, key=lambda n: -head_out[n]["roc_auc_raw"])
        best, second = ranked[0], ranked[1]
        results["heads"][head] = {
            "models": head_out,
            "ranking": ranked,
            "bootstrap_best_vs_second": {"best": best, "second": second,
                                         **paired_bootstrap_auc(yt, test_scores[best], test_scores[second])},
            "bootstrap_catboost_vs_lightgbm": paired_bootstrap_auc(yt, test_scores["CatBoost"], test_scores["LightGBM"]),
            "bootstrap_catboost_vs_logistic": paired_bootstrap_auc(
                yt, test_scores["CatBoost"], test_scores["Logistic Regression"]),
        }
    results["runtime_seconds"] = round(time.time() - t0, 1)
    OUT.write_text(json.dumps(results, indent=1))
    print("wrote", OUT.relative_to(ROOT), "in", results["runtime_seconds"], "s")


if __name__ == "__main__":
    main()
