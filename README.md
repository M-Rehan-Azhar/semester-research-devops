# Is Virality Just Reach? — Reach-Adjusted Virality (RAV) Platform

**Muhammad Rehan Azhar · 232074 · BSSE Semester VII · DevOps Lab capstone**

A multi-technology research platform: an **Angular 22** frontend, a **PHP 8 REST backend** (Composer, PHPUnit,
PHPStan) and an internal **Python model service** that hosts the two trained CatBoost models from the semester
research. The PHP backend owns all application logic; Python only loads the trained models and scores rows.

[![backend-ci](https://github.com/M-Rehan-Azhar/semester-research-devops/actions/workflows/backend-ci.yml/badge.svg)](https://github.com/M-Rehan-Azhar/semester-research-devops/actions/workflows/backend-ci.yml)
[![frontend-ci](https://github.com/M-Rehan-Azhar/semester-research-devops/actions/workflows/frontend-ci.yml/badge.svg)](https://github.com/M-Rehan-Azhar/semester-research-devops/actions/workflows/frontend-ci.yml)
[![integration-e2e](https://github.com/M-Rehan-Azhar/semester-research-devops/actions/workflows/integration-e2e.yml/badge.svg)](https://github.com/M-Rehan-Azhar/semester-research-devops/actions/workflows/integration-e2e.yml)

The novel contribution in one page: [`NOVELTY.txt`](NOVELTY.txt).

---

## 1. Research contribution & dataset

**Problem.** Pre-publication virality predictors claim to tell a creator, before posting, whether a post will go
viral. The semester baseline — a CatBoost classifier (Prokhorenkova et al., NeurIPS 2018) trained on 150,000 posts
from six platforms with the label "top 25 % of `viral_coefficient`" — reached ROC-AUC 0.874.

**Audit findings (held-out, user-disjoint test data)**

| Finding | Evidence |
|---|---|
| The "viral" label is a **reach** label | Full 19-feature model ROC-AUC **0.874** vs **followers-only 0.874** (ΔAUC +0.0001, 95 % CI −0.0002 … +0.0004) |
| The label depends on **when engagement was measured** | 45 % of posts measured 0–6 h after posting are "viral" vs 17 % at 36–48 h |
| Class-weighted scores are **miscalibrated** | ECE 0.155 → **0.009** (reach) and 0.256 → **0.005** (RAV) after isotonic calibration |
| A what-if posting planner suffers the **optimizer's curse** | Predicted gain from "favourable" settings +5.2 pts, realised −0.8 pts (95 % CI −5.0 … +3.7) |

**Novel contribution — Reach-Adjusted Virality (RAV).** A post is RAV-viral if it beats 75 % of *comparable* posts:
same platform × follower decile × measurement window (300 strata, fitted on training data only). RAV removes the
audience-size and exposure-time gradients; its model beats a followers-only baseline (ROC-AUC **0.600 vs 0.557**),
and its probabilities are calibrated. The posting planner is **evidence-gated**: it only recommends changing a
lever (hour, day, media type, hashtags) whose effect survives a χ² test with Bonferroni correction — in this
data none does, so it recommends no change and shows why.

**Dataset.** *Multi-Platform Social Sentiment Evolution* (Kaggle, CC0), 150,000 × 31. See
[`dataset/README.md`](dataset/README.md) for the data dictionary, targets and preprocessing.

| Head | ROC-AUC | PR-AUC | F1 | ECE | Followers-only ROC-AUC |
|---|---|---|---|---|---|
| Breakout (RAV, novel) | 0.600 | 0.302 | 0.394 | 0.005 | 0.557 |
| Raw reach (original label) | 0.872 | 0.703 | 0.651 | 0.009 | 0.872 |

Test split: 22,550 posts from accounts never seen in training.

**Model choice (E8, `research/results/model_comparison.json`).** Under the same protocol, all five model families tie on the
original label (ROC-AUC 0.871-0.872, even logistic regression), while on RAV the gradient-boosted trees (XGBoost 0.604,
LightGBM 0.605, CatBoost 0.601) beat random forest (0.588) and logistic regression (0.564; CatBoost +0.037, 95 % CI
+0.028 to +0.046). The three boosting libraries are statistically tied; CatBoost is kept for native categorical handling,
exact SHAP explanations and pickle-free model files.

## 2. Multi-technology architecture

```
 Browser ──HTTP──▶ Angular 22 (frontend/)            :4200  ng serve (dev) / nginx (Docker)
                      │  /api/*  (same origin: dev proxy or nginx)
                      ▼
                 PHP 8 REST API (backend-php/)       :8000  php -S (dev) / PHP-FPM+nginx (Docker)
                 · auth: register / login / bearer tokens (SQLite)
                 · catalog of 300 real held-out posts, saved prediction records
                 · input validation, feature engineering, isotonic calibration,
                   thresholds, SHAP formatting, evidence-gated planner, model card
                      │  POST /v1/score, /v1/shap  (internal only; optional shared token)
                      ▼
                 Python ml-service (ml-service/)     :5001  Flask (dev) / gunicorn (Docker)
                 · loads reach_model.cbm + rav_model.cbm (pickle-free) → raw scores, SHAP
```

The browser only talks to the PHP API. PHP sends the prepared 19-column model matrix to ml-service and gets raw
scores back; everything else happens in PHP. A PHPUnit integration suite proves the PHP port reproduces the
original Python service **exactly** (probabilities, SHAP explanations, planner optimum) on reference posts.

### PHP REST API

| Method | Path | Auth | Purpose |
|---|---|---|---|
| GET | `/api/health` (and `/health`) | – | PHP + ml-service status, model version |
| GET | `/api/schema` | – | 17 inputs, allowed categories and ranges, thresholds |
| GET | `/api/model-card` | – | test metrics, baselines, data-quality notes, planner audit |
| POST | `/api/predict` | – | 17 inputs → reach + RAV probabilities, audience percentile, SHAP explanation |
| POST | `/api/plan` | – | 17 inputs → evidence-gated posting plan + lever evidence |
| POST | `/api/auth/register`, `/api/auth/login` | – | create account / sign in → bearer token |
| GET / POST | `/api/auth/me`, `/api/auth/logout` | Bearer | current user / revoke token |
| GET | `/api/catalog?platform=&topic=&media_type=&page=&per_page=` | – | browse 300 real held-out posts |
| GET | `/api/catalog/{id}` | – | one post's inputs + its true outcome |
| GET / POST | `/api/records` | Bearer | list / save a prediction (server re-scores the inputs) |
| GET / DELETE | `/api/records/{id}` | Bearer | show / delete one of *your* records |

Validation rejects missing/extra fields (including targets and engagement columns), unknown categories,
out-of-range numbers and an `is_weekend` that contradicts `day_of_week`. CORS allows only the origins in
`CORS_ORIGINS`.

## 3. Run it locally (Windows)

Requirements: **PHP 8.2+**, **Python 3.11–3.13**, **Node.js 24 LTS** (Angular CLI 22 needs `^22.22.3 || ^24.15.0`).
Composer is installed by the setup script if it is not on PATH.

```powershell
cd D:\semester-research-devops
powershell -ExecutionPolicy Bypass -File scripts\setup.ps1     # once: PHP extensions, Composer, venv, npm, all tests
powershell -ExecutionPolicy Bypass -File scripts\run-dev.ps1   # opens 3 windows + the browser
```

(or double-click `setup.cmd`, then `run-dev.cmd`)

| Service | Command (what run-dev starts) | URL |
|---|---|---|
| ml-service | `ml-service\.venv\Scripts\python app.py` | http://127.0.0.1:5001/health |
| backend-php | `php -S 127.0.0.1:8000 -t public public/index.php` (in `backend-php/`) | http://127.0.0.1:8000/api/health |
| frontend | `npx ng serve --proxy-config proxy.conf.json` (in `frontend/`) | **http://localhost:4200** |

Configuration: `backend-php/.env` (created from `backend-php/.env.example`): `ML_SERVICE_URL`, `ML_SERVICE_TOKEN`,
`MODEL_CARD_PATH`, `CATALOG_PATH`, `DB_PATH`, `CORS_ORIGINS`, `TOKEN_TTL_HOURS`. ml-service reads `ML_PORT`,
`MODEL_DIR` and `ML_SERVICE_TOKEN`.

### Tests

```powershell
powershell -ExecutionPolicy Bypass -File scripts\test-all.ps1
```

| Suite | Command | What it checks |
|---|---|---|
| PHP syntax | `php bin/lint.php` | `php -l` on every PHP file |
| PHP static analysis | `vendor/bin/phpstan analyse` | PHPStan level 8 |
| PHPUnit unit + feature | `vendor/bin/phpunit --testsuite unit,feature` | validation, feature parity with Python, calibration parity with numpy, planner gating, auth, records isolation, catalog, CORS, routing |
| PHPUnit integration | `vendor/bin/phpunit --testsuite integration` (ml-service running) | PHP + real models reproduce the original Python responses exactly |
| ml-service | `.venv\Scripts\python -m pytest tests` | scoring API, SHAP consistency, **ML quality gate** (AUC vs model card, ECE ≤ 0.05) and **novelty checks** (RAV beats followers-only; RAV labels independent of audience size) |
| Angular | `npx ng test --watch=false` | UI, API client, auth interceptor |

## 4. Reproduce the research

The full dataset is in `dataset/` (SHA-256 recorded in the model card). In a Python env with
`research/pipeline/requirements.txt`:

| Script | Output |
|---|---|
| `research/pipeline/experiments.py` | E1 replication, E2 reach-confound ablations + bootstrap, E3 split protocols, E4 exposure bias, E5 RAV learnability, E6 calibration → `research/results/experiments.json` |
| `research/pipeline/train.py` | production models + model card (`ml-service/models/`), CI evaluation slice, frontend schema |
| `research/pipeline/planner_audit.py` | E7 optimizer's-curse audit → `research/results/planner_audit.json` |
| `research/pipeline/model_comparison.py` | E8 five model families on both targets → `research/results/model_comparison.json` |
| `research/pipeline/figures.py` | `research/figures/*.png` |
| `research/pipeline/build_catalog.py` | `dataset/catalog_posts.csv` |
| `research/pipeline/export_parity_fixtures.py` | Python reference outputs the PHP tests must reproduce |

## 5. Docker Compose

```powershell
copy .env.example .env          # then set ML_SERVICE_TOKEN to a long random value
docker compose up -d --build    # builds and starts all three services
docker compose ps               # all services "Up (healthy)"
docker compose down
```

| Service | Image (tag = `APP_VERSION`) | Port host:container | Notes |
|---|---|---|---|
| `frontend` | `virality-frontend:1.0.0` — `node:24-alpine` build → `nginx:1.29-alpine` | `4200:80` | serves Angular, proxies `/api/*` to `backend-php` |
| `backend-php` | `virality-backend-php:1.0.0` — Composer stage → `php:8.4-apache` | `8000:80` | PHP REST API, SQLite on volume `backend-data` |
| `ml-service` | `virality-ml-service:1.0.0` — `python:3.12-slim` + gunicorn | internal `5001` only | trained CatBoost models |

All services share the custom bridge network `virality-net`; health checks gate start-up order
(`ml-service` → `backend-php` → `frontend`). Runtime configuration comes from `.env` (see `.env.example`).

## 6. CI/CD — decoupled and combined pipelines

| Workflow | Trigger | Steps |
|---|---|---|
| [`backend-ci.yml`](.github/workflows/backend-ci.yml) | changes in `backend-php/**`, `ml-service/**` | PHP 8.3 + 8.4: `composer validate`, `composer install`, `php -l`, PHPStan level 8, PHPUnit, production build archived as an artifact · ml-service: ruff, pytest + ML quality gate |
| [`frontend-ci.yml`](.github/workflows/frontend-ci.yml) | changes in `frontend/**` | Node 24: `npm ci`, ESLint + TypeScript check, Vitest unit tests, production build archived |
| [`integration-e2e.yml`](.github/workflows/integration-e2e.yml) | every push / PR to `main` and `develop` | `docker compose build` + `up --wait`, smoke tests, E2E suite (`e2e/test_e2e.py`: auth, catalog, research inference vs. reference, records, CORS, internal-only model service), image tagging `1.0.0` / `latest` / `sha-…` → **deploy job runs only if every E2E test passed** |

Path filters keep the backend and frontend pipelines independent: a failure in one is reported on its own and
never marks the other as passed or failed. Branches: `main` (release), `develop` (integration), `feature/*`.

## 7. AWS EC2 deployment & Ansible

**Live:** <http://13.201.137.73> · API health: <http://13.201.137.73/api/health>

| Item | Value |
|---|---|
| Region | Asia Pacific (Mumbai) `ap-south-1` |
| Instance | `t3.small` (2 vCPU, 2 GB RAM + 2 GB swap), Ubuntu Server 24.04 LTS, 20 GB gp3, IMDSv2 required |
| Access | SSH key pair `virality-key` (RSA, `.pem`) |
| Runtime | Docker Engine + Compose plugin; the stack from section 5 with `FRONTEND_PORT=80` |

**Security group `virality-sg` (least privilege)**

| Port | Source | Purpose |
|---|---|---|
| 22/tcp | administrator's IP only (`/32`) | SSH |
| 80/tcp | 0.0.0.0/0 | web app + `/api/*` through nginx |
| 443/tcp | 0.0.0.0/0 | reserved for HTTPS |

Ports 8000 (PHP) and 5001 (ml-service) are not open: the browser reaches the PHP API only through nginx on port 80,
and ml-service is internal to the Docker network.

**Provisioning** (AWS CloudShell, AWS CLI): key pair → security group + ingress rules → `run-instances` with the
latest Ubuntu 24.04 AMI (SSM public parameter) and a user-data script that adds swap, installs Docker, clones this
repository, writes `.env` (random `ML_SERVICE_TOKEN`, `FRONTEND_PORT=80`, `CORS_ORIGINS` = public IP) and runs
`docker compose up -d --build`.

```bash
ssh -i virality-key.pem ubuntu@13.201.137.73
cd ~/semester-research-devops && docker compose ps
```

**Continuous deployment:** the `deploy` job of `integration-e2e.yml` runs only after every E2E test passed on `main`,
then SSHes into the instance (`git pull` + `docker compose up -d --build --wait`) when the repository secrets
`EC2_HOST`, `EC2_USER` and `EC2_SSH_KEY` are set.

### Ansible

[`ansible/`](ansible/) configures the running containers through `docker exec`
(`community.docker.docker` connection), from the EC2 host:

```bash
sudo apt-get install -y ansible
cd ~/semester-research-devops/ansible
ansible all -m raw -a hostname             # reach all three containers
ansible-playbook install_monitoring.yml    # installs curl, htop, net-tools where missing (changed)
ansible-playbook install_monitoring.yml    # second run: changed=0 (idempotent)
```
## 8. Research manuscript

[`paper/Journal_Manuscript.pdf`](paper/Journal_Manuscript.pdf) - *Is Virality Just Reach? Auditing a Multi-Platform
Virality Predictor and Deploying a Reach-Adjusted Alternative*, IEEE journal format (`IEEEtran`), target venue
*IEEE Access*. LaTeX source, bibliography and figures are in [`paper/`](paper/); it compiles on Overleaf unchanged.
Section VII ("System Architecture, DevOps Pipeline and Reproducibility") documents the PHP/Angular architecture,
Docker Compose setup, the three CI pipelines, the EC2 deployment and the Ansible playbook.

## Repository layout

```
semester-research-devops/
├── backend-php/     PHP REST API (Composer, PHPUnit, PHPStan): public/, src/, tests/, bin/lint.php
├── ml-service/      Python model service: app.py, model_runtime.py, models/*.cbm + model_card.json, tests/
├── frontend/        Angular 22 UI (predict, catalog, history, model & research)
├── e2e/             end-to-end tests run against the Docker Compose stack
├── ansible/         inventory.ini + install_monitoring.yml (container configuration)
├── .github/workflows/  backend-ci.yml, frontend-ci.yml, integration-e2e.yml
├── dataset/         catalog + sample + data dictionary (full CSV from Kaggle)
├── research/        pipeline/ (training, experiments, model comparison, parity fixtures), results/, figures/, notebooks/
├── paper/           LaTeX manuscript (IEEEtran) + Journal_Manuscript.pdf
├── scripts/         setup.ps1, run-dev.ps1, test-all.ps1 (Windows)
├── docs/            troubleshooting log, earlier report/paper drafts, evidence screenshots
├── compose.yaml     multi-container orchestration (custom bridge network, health checks)
├── .env.example     environment template (no secrets)
├── NOVELTY.txt      the research contribution in brief
└── README.md
```

## Limitations

* One public, likely synthetic dataset; results may not transfer to real platform data.
* The RAV head is weak (ROC-AUC 0.600) — honestly so: once reach is removed, little pre-publication signal is left.
* Local development servers (`php -S`, Flask) are for development only; the containers use Apache + mod_php, nginx and gunicorn.
