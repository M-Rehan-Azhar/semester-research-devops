"""Build dataset/catalog_posts.csv: the browsable catalog served by the PHP API.

300 real posts from the frozen held-out slice (user-disjoint test split; no
user IDs, no engagement columns) with their true outcomes, so a user can load
a real post, score it and compare the prediction with what actually happened.

7.5 % of raw rows carry impossible negative sentiment "probabilities". The
model pipeline clips and renormalises them; the catalog stores the cleaned
values (rounded to 3 decimals) so every catalog post is a valid API input.
Rows outside the API schema ranges are skipped.

    python research/pipeline/build_catalog.py
"""
from __future__ import annotations

import json
from pathlib import Path

import pandas as pd

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / "ml-service" / "tests" / "fixtures" / "eval_sample.csv"
OUT = ROOT / "dataset" / "catalog_posts.csv"


SENT = ["sentiment_positive", "sentiment_negative", "sentiment_neutral"]


def main() -> None:
    schema = json.loads((ROOT / "ml-service" / "models" / "model_card.json").read_text())["schema"]
    df = pd.read_csv(SOURCE)
    sent = df[SENT].clip(0, 1)
    df[SENT] = sent.div(sent.sum(axis=1).replace(0, 1), axis=0).round(3)
    ok = pd.Series(True, index=df.index)
    for col, rule in schema.items():
        if rule["kind"] == "number":
            ok &= df[col].between(rule["min"], rule["max"])
        else:
            ok &= df[col].astype(str).isin(rule["options"])
    df = df[ok].sample(n=300, random_state=42).reset_index(drop=True)
    df.insert(0, "post_id", range(1, len(df) + 1))
    df.to_csv(OUT, index=False)
    print("wrote", OUT.relative_to(ROOT), len(df), "posts")


if __name__ == "__main__":
    main()
