# Dataset

**Multi-Platform Social Sentiment Evolution** — Sohum Gokhale, Kaggle, CC0 (public domain).
<https://www.kaggle.com/datasets/sohumgokhale/multi-platform-social-sentiment-evolution>

150,000 posts × 31 columns from six platforms (Twitter, Reddit, Instagram, YouTube, TikTok, Facebook) over six
months. The full CSV is about 27 MB. SHA-256 of the file used for the shipped models (also in `ml-service/models/model_card.json`):

```
988872342fa34204d8b5c150ab1c50aa4ab0ed4c6f20581f26b3c106e29557bb
```

## Files in this folder

| File | Rows | What it is | Used by |
|---|---|---|---|
| `multi_platform_social_sentiment_evolution.csv` | 150,000 | Full raw dataset (27.7 MB, as downloaded from Kaggle) | `research/pipeline/*.py` (training, experiments) |
| `catalog_posts.csv` | 300 | Real posts from the **user-disjoint test split** with their true labels (`y_reach`, `y_rav`); sentiment cleaned; no user IDs, no engagement columns | PHP API `/api/catalog` |
| `sample_inputs.csv` | 1 | The sample post used in tests, docs and the UI's *Load sample* | docs, tests |

The frozen 3,000-row evaluation slice used by the CI quality gate lives in `ml-service/tests/fixtures/eval_sample.csv`.

## Data dictionary

**Inputs the model may use (known before a post is published)**

| Column | Type | Notes |
|---|---|---|
| `platform` | category | Facebook, Instagram, Reddit, TikTok, Twitter, YouTube |
| `hour_of_day` | int 1–23 | posting hour |
| `day_of_week` | category 0–6 | 0 = Mon … 6 = Sun |
| `is_weekend` | 0/1 | fully determined by `day_of_week`; **re-derived**, never trusted as input |
| `followers` | int ≥ 0 | audience size |
| `account_age_days` | int | 30–3,649 |
| `verified` | 0/1 | verified account |
| `topic` | category | 15 topics (AI/ML, Business, Climate, …) |
| `language` | category | 10 languages |
| `content_length` | int | characters, 10–499 |
| `media_type` | category | Image, Link, Poll, Text, Video |
| `num_hashtags` | int | 0–10 |
| `sentiment_category` | category | Negative, Neutral, Positive |
| `sentiment_positive/negative/neutral` | float | sentiment probabilities; **7.5 % of rows contain impossible negative values** — clipped to [0, 1] and renormalised |
| `toxicity_score` | float | 0–100 |
| `location` | category | audience region (7 values incl. Unknown) |

**Derived feature:** `follower_growth_rate = followers / (account_age_days + 1)`.

**Outcome columns (never model inputs — only used to build targets):** `likes`, `shares`, `comments`, `views`,
`total_engagement`, `engagement_rate_per_1k_followers`, `viral_coefficient`, `cross_platform_spread`,
`hours_since_post` (post age when engagement was measured). Identifiers: `post_id`, `user_id`, `timestamp`.

## Targets

* **Reach (original label):** `viral_coefficient` in the top 25 % of all training posts.
* **Reach-Adjusted Virality (RAV, novel):** `viral_coefficient` in the top 25 % of *comparable* posts — same
  platform × follower decile × exposure window (`hours_since_post` bin: 0–6, 6–12, 12–24, 24–36, 36–48 h);
  300 strata, thresholds fitted on the training split only.

## Preprocessing

All preprocessing is in code, not in the CSV:

* `ml-service/model_runtime.py::prepare_features` (Python) and `backend-php/src/Model/FeatureBuilder.php` (PHP) —
  identical rules, checked by a PHP↔Python parity test;
* `research/pipeline/common.py` — user-disjoint 70/15/15 split (`GroupShuffleSplit` on `user_id`), targets,
  data-quality report;
* `research/pipeline/build_catalog.py` — builds `catalog_posts.csv`.
