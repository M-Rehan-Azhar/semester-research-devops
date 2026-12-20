import { Component, inject, output, signal } from '@angular/core';
import { DecimalPipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { CatalogPage, PredictionService, apiErrorMessage } from './prediction.service';

/** Browse real held-out posts (with known outcomes) and open one in the predictor. */
@Component({
  selector: 'app-catalog-view',
  imports: [DecimalPipe, FormsModule],
  template: `
    <section class="panel">
      <div class="panel-head">
        <div>
          <h2>Post catalog</h2>
          <p class="muted small">300 real posts from accounts the model never saw in training. Open one to score it,
            then compare the prediction with what actually happened.</p>
        </div>
      </div>
      <div class="filters">
        @for (f of filterKeys; track f.key) {
          <label>{{ f.label }}
            <select [attr.name]="f.key" [(ngModel)]="filters[f.key]" (ngModelChange)="load(1)">
              <option value="">All</option>
              @for (o of page()?.facets?.[f.key] ?? []; track o) { <option [value]="o">{{ o }}</option> }
            </select>
          </label>
        }
      </div>
      @if (error()) { <p class="error" role="alert">{{ error() }}</p> }
      @if (page(); as p) {
        <div class="table-wrap">
          <table class="catalog">
            <thead><tr><th>#</th><th>Platform</th><th>Topic</th><th>Media</th><th>Language</th>
              <th class="num">Followers</th><th>Posted</th><th></th></tr></thead>
            <tbody>
              @for (i of p.items; track i.post_id) {
                <tr>
                  <td>{{ i.post_id }}</td><td>{{ i.platform }}</td><td>{{ i.topic }}</td><td>{{ i.media_type }}</td>
                  <td>{{ i.language }}</td><td class="num">{{ i.followers | number }}</td>
                  <td>{{ i.day_name }} {{ i.hour_of_day }}:00</td>
                  <td><button type="button" class="link" (click)="open.emit(i.post_id)">Open in predictor</button></td>
                </tr>
              } @empty {
                <tr><td colspan="8" class="muted">No posts match these filters.</td></tr>
              }
            </tbody>
          </table>
        </div>
        <div class="pager">
          <button type="button" class="ghost" [disabled]="p.page <= 1" (click)="load(p.page - 1)">Previous</button>
          <span class="small muted">Page {{ p.page }} of {{ pages() }} &middot; {{ p.total }} posts</span>
          <button type="button" class="ghost" [disabled]="p.page >= pages()" (click)="load(p.page + 1)">Next</button>
        </div>
      } @else if (!error()) {
        <p class="muted">Loading&hellip;</p>
      }
    </section>
  `,
})
export class CatalogView {
  private api = inject(PredictionService);
  readonly open = output<number>();
  readonly page = signal<CatalogPage | null>(null);
  readonly error = signal('');
  readonly filterKeys = [
    { key: 'platform', label: 'Platform' },
    { key: 'topic', label: 'Topic' },
    { key: 'media_type', label: 'Media type' },
  ] as const;
  filters: Record<'platform' | 'topic' | 'media_type', string> = { platform: '', topic: '', media_type: '' };

  constructor() {
    this.load(1);
  }

  pages() {
    const p = this.page();
    return p ? Math.max(1, Math.ceil(p.total / p.per_page)) : 1;
  }

  load(page: number) {
    this.error.set('');
    this.api.catalog(this.filters, page).subscribe({
      next: p => this.page.set(p),
      error: e => this.error.set(apiErrorMessage(e)),
    });
  }
}
