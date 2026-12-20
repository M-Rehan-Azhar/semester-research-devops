# Research manuscript

**Is Virality Just Reach? Auditing a Multi-Platform Virality Predictor and Deploying a Reach-Adjusted Alternative**
Muhammad Rehan Azhar (232074) - IEEE journal format (`IEEEtran`, target venue: *IEEE Access*).

| File | Purpose |
|---|---|
| `Journal_Manuscript.pdf` | compiled manuscript |
| `main.tex` | LaTeX source (figures 1 and 6 are drawn in TikZ inside the source) |
| `references.bib` | 36 references (BibTeX, `IEEEtran.bst`) |
| `figures/` | result figures produced by `research/pipeline/figures.py` |
| `IEEEtran.cls`, `IEEEtran.bst` | IEEE template files (v1.8b), included so the source compiles anywhere |

**Overleaf:** New Project -> Upload Project -> select `Overleaf_upload.zip` (or this folder zipped) -> Recompile.
**Locally:** `latexmk -pdf main.tex`

Every number in the paper comes from `research/results/*.json` and `ml-service/models/model_card.json`.
