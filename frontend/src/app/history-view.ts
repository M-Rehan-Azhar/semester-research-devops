import { Component, inject, output, signal } from '@angular/core';
import { DatePipe, PercentPipe } from '@angular/common';
import { Payload, PredictionService, RecordSummary, SavedRecord, apiErrorMessage } from './prediction.service';

/** The signed-in user's saved predictions. */
@Component({
  selector: 'app-history-view',
  imports: [DatePipe, PercentPipe],
  template: `
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>My saved predictions</h2>
          <p class="muted small">Each record stores the inputs and the server's prediction at the time you saved it.</p>
        </div>
        <button type="button" class="ghost" (click)="load()">Refresh</button>
      </div>
      @if (error()) { <p class="error" role="alert">{{ error() }}</p> }
      <div class="table-wrap">
        <table class="catalog">
          <thead><tr><th>Saved</th><th>Title</th><th class="num">Breakout</th><th class="num">Reach</th>
            <th>Source</th><th></th></tr></thead>
          <tbody>
            @for (r of items(); track r.id) {
              <tr [class.selected]="detail()?.id === r.id">
                <td>{{ r.created_at | date: 'MMM d, HH:mm' }}</td>
                <td>{{ r.title }}</td>
                <td class="num">{{ r.rav_probability | percent: '1.1-1' }}</td>
                <td class="num">{{ r.reach_probability | percent: '1.1-1' }}</td>
                <td>{{ r.catalog_post_id ? 'Catalog post #' + r.catalog_post_id : 'Manual input' }}</td>
                <td class="actions">
                  <button type="button" class="link" (click)="show(r.id)">Details</button>
                  <button type="button" class="link danger" (click)="remove(r)">Delete</button>
                </td>
              </tr>
            } @empty {
              <tr><td colspan="6" class="muted">Nothing saved yet. Predict a post and press <b>Save to history</b>.</td></tr>
            }
          </tbody>
        </table>
      </div>
      @if (detail(); as d) {
        <div class="record-detail">
          <h3>{{ d.title }}</h3>
          <p class="small muted">Model v{{ d.model_version }} &middot; {{ d.input['platform'] }} &middot;
            {{ d.input['followers'] }} followers &middot; {{ d.input['media_type'] }} &middot; {{ d.input['num_hashtags'] }} hashtags</p>
          <p><b>Breakout (RAV):</b> {{ d.result.rav.probability | percent: '1.1-1' }} &mdash; {{ d.result.rav.label }}<br />
            <b>Raw reach:</b> {{ d.result.reach.probability | percent: '1.1-1' }} &mdash; {{ d.result.reach.label }}</p>
          @if (d.result.actual_outcome; as o) {
            <p class="outcome">What really happened: {{ o.rav ? 'broke out' : 'did not break out' }} among comparable posts,
              {{ o.reach ? 'reached' : 'did not reach' }} the global top 25%.
              @if ((d.result.rav.prediction === 1) === (o.rav === 1)) { <span class="tag ok">prediction matched</span> }
              @else { <span class="tag">prediction missed</span> }
            </p>
          }
          <button type="button" class="ghost" (click)="reuse.emit(d.input)">Load these inputs into the predictor</button>
        </div>
      }
    </section>
  `,
})
export class HistoryView {
  private api = inject(PredictionService);
  readonly reuse = output<Payload>();
  readonly items = signal<RecordSummary[]>([]);
  readonly detail = signal<SavedRecord | null>(null);
  readonly error = signal('');

  constructor() {
    this.load();
  }

  load() {
    this.error.set('');
    this.api.records().subscribe({
      next: r => this.items.set(r.items),
      error: e => this.error.set(apiErrorMessage(e)),
    });
  }

  show(id: number) {
    this.api.record(id).subscribe({
      next: r => this.detail.set(r),
      error: e => this.error.set(apiErrorMessage(e)),
    });
  }

  remove(r: RecordSummary) {
    if (!confirm(`Delete "${r.title}"?`)) return;
    this.api.deleteRecord(r.id).subscribe({
      next: () => {
        if (this.detail()?.id === r.id) this.detail.set(null);
        this.load();
      },
      error: e => this.error.set(apiErrorMessage(e)),
    });
  }
}
