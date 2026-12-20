import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';

export type Payload = Record<string, string | number>;

export interface HeadResult {
  probability: number;
  raw_score: number;
  threshold: number;
  prediction: 0 | 1;
  label: string;
  base_rate: number;
  lift: number | null;
}

export interface Contribution {
  feature: string;
  label: string;
  value: string | number;
  contribution: number;
}

export interface PredictResponse {
  reach: HeadResult;
  rav: HeadResult;
  audience_percentile: number;
  explanation: { rav: Contribution[]; reach: Contribution[] };
  disclaimer: string;
}

export interface PlanOption {
  option: string | number;
  probability: number;
  ci_low?: number;
  ci_high?: number;
}

export interface Observed {
  option: string;
  n: number;
  rate: number;
  ci_low: number;
  ci_high: number;
}

export type Lever = 'hour_of_day' | 'day_of_week' | 'media_type' | 'num_hashtags';

export interface PlanSettings {
  hour_of_day: number;
  day_of_week: string;
  day_name: string;
  media_type: string;
  num_hashtags: number;
}

export interface Plan {
  settings: PlanSettings;
  probability: number;
  gain: number;
}

export interface PlanResponse {
  head: string;
  current: number;
  verdict: 'supported' | 'no_supported_lever';
  supported_levers: Lever[];
  plans: Plan[];
  ungated_optimum: Plan;
  levers: Record<Lever, { supported: boolean; p_value: number; model: PlanOption[]; observed: Observed[] }>;
}

export interface Metrics {
  roc_auc: number;
  pr_auc: number;
  accuracy: number;
  precision: number;
  recall: number;
  f1: number;
  brier: number;
  ece: number;
  threshold: number;
  prevalence: number;
  n: number;
}

export interface ModelCard {
  model_name: string;
  model_version: string;
  trained_at: string;
  protocol: { split: string; sizes: Record<string, number> };
  dataset: { rows: number; quality: Record<string, number | string | boolean> };
  heads: Record<'reach' | 'rav', {
    description: string;
    labels: string[];
    threshold: number;
    base_rate: number;
    trees: number;
    test_metrics: Metrics;
    test_metrics_uncalibrated: Metrics;
    followers_only_baseline: Metrics;
    feature_importance: { feature: string; importance: number }[];
  }>;
  planner_audit?: {
    ungated_promised_gain_mean: number;
    predicted_gap: number;
    realised_gap: number;
    realised_gap_ci: [number, number];
    n_posts: number;
  };
}

export interface Health {
  status: 'ok' | 'degraded';
  service: string;
  model_version: string;
  heads: string[];
  ml_service: { status: string };
}

export interface CatalogItem {
  post_id: number;
  platform: string;
  topic: string;
  media_type: string;
  language: string;
  followers: number;
  hour_of_day: number;
  day_of_week: string;
  day_name: string;
}

export interface CatalogPage {
  items: CatalogItem[];
  total: number;
  page: number;
  per_page: number;
  facets: { platform: string[]; topic: string[]; media_type: string[] };
}

export interface Outcome {
  reach: 0 | 1;
  rav: 0 | 1;
}

export interface CatalogPost {
  post_id: number;
  input: Payload;
  outcome: Outcome;
}

export interface RecordSummary {
  id: number;
  title: string;
  catalog_post_id: number | null;
  reach_probability: number;
  rav_probability: number;
  rav_prediction: 0 | 1;
  model_version: string;
  created_at: string;
}

export interface SavedRecord extends RecordSummary {
  input: Payload;
  result: PredictResponse & { actual_outcome?: Outcome };
}

/**
 * Client for the PHP REST API. All calls are same-origin (/api): proxied to PHP by
 * `ng serve` in development and by nginx in Docker. The PHP backend calls the
 * internal Python model service itself; the browser never talks to it.
 */
@Injectable({ providedIn: 'root' })
export class PredictionService {
  private http = inject(HttpClient);

  health(): Observable<Health> {
    return this.http.get<Health>('/api/health');
  }

  modelCard(): Observable<ModelCard> {
    return this.http.get<ModelCard>('/api/model-card');
  }

  predict(payload: Payload): Observable<PredictResponse> {
    return this.http.post<PredictResponse>('/api/predict', payload);
  }

  plan(payload: Payload): Observable<PlanResponse> {
    return this.http.post<PlanResponse>('/api/plan', payload);
  }

  catalog(filters: Record<string, string>, page: number, perPage = 15): Observable<CatalogPage> {
    const params: Record<string, string> = { page: String(page), per_page: String(perPage) };
    for (const [k, v] of Object.entries(filters)) if (v) params[k] = v;
    return this.http.get<CatalogPage>('/api/catalog', { params });
  }

  catalogPost(id: number): Observable<CatalogPost> {
    return this.http.get<CatalogPost>(`/api/catalog/${id}`);
  }

  records(): Observable<{ items: RecordSummary[] }> {
    return this.http.get<{ items: RecordSummary[] }>('/api/records');
  }

  record(id: number): Observable<SavedRecord> {
    return this.http.get<SavedRecord>(`/api/records/${id}`);
  }

  saveRecord(input: Payload, title: string, catalogPostId: number | null): Observable<SavedRecord> {
    return this.http.post<SavedRecord>('/api/records', { title, input, catalog_post_id: catalogPostId });
  }

  deleteRecord(id: number): Observable<void> {
    return this.http.delete<void>(`/api/records/${id}`);
  }
}

/** Human-readable message for an HttpErrorResponse from the PHP API. */
export function apiErrorMessage(err: { status?: number; error?: { error?: string; fields?: Record<string, string> } | null }): string {
  if (!err.status) return 'Cannot reach the API. Is the PHP backend running?';
  const fields = err.error?.fields
    ? ' — ' + Object.entries(err.error.fields).map(([k, v]) => `${k} ${v}`).join('; ')
    : '';
  return `${err.error?.error ?? 'Request failed'} (HTTP ${err.status})${fields}`;
}
