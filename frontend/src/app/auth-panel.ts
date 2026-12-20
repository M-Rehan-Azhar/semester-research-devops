import { Component, HostListener, inject, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { AuthService } from './auth.service';
import { apiErrorMessage } from './prediction.service';

/** Sign-in / create-account dialog for the PHP API's user accounts. */
@Component({
  selector: 'app-auth-panel',
  imports: [FormsModule],
  template: `
    <div class="overlay" role="presentation" tabindex="-1" (click)="closed.emit()" (keydown.escape)="closed.emit()"></div>
    <form class="panel auth-panel" role="dialog" aria-modal="true" aria-labelledby="auth-title" (ngSubmit)="submit()">
      <div class="panel-head">
        <h2 id="auth-title">{{ mode() === 'login' ? 'Sign in' : 'Create an account' }}</h2>
        <button type="button" class="ghost" (click)="closed.emit()" aria-label="Close">&times;</button>
      </div>
      <p class="muted small">An account lets you save predictions to your history and compare them with real outcomes.</p>
      @if (mode() === 'register') {
        <label>Name <input name="name" [(ngModel)]="name" autocomplete="name" required minlength="2" /></label>
      }
      <label>Email <input name="email" type="email" [(ngModel)]="email" autocomplete="email" required /></label>
      <label>Password
        <input name="password" type="password" [(ngModel)]="password" minlength="8" required
               [attr.autocomplete]="mode() === 'login' ? 'current-password' : 'new-password'" />
      </label>
      @if (mode() === 'register') { <small class="muted">At least 8 characters.</small> }
      @if (error()) { <p class="error" role="alert">{{ error() }}</p> }
      <button type="submit" class="primary" [disabled]="busy()">
        {{ busy() ? 'Please wait…' : mode() === 'login' ? 'Sign in' : 'Create account' }}
      </button>
      <p class="small switch-mode">
        @if (mode() === 'login') {
          New here? <button type="button" class="link" (click)="toggle()">Create an account</button>
        } @else {
          Already registered? <button type="button" class="link" (click)="toggle()">Sign in</button>
        }
      </p>
    </form>
  `,
})
export class AuthPanel {
  private auth = inject(AuthService);
  readonly closed = output<void>();
  readonly mode = signal<'login' | 'register'>('login');
  readonly busy = signal(false);
  readonly error = signal('');
  name = '';
  email = '';
  password = '';

  @HostListener('document:keydown.escape')
  onEscape() {
    this.closed.emit();
  }

  toggle() {
    this.mode.update(m => (m === 'login' ? 'register' : 'login'));
    this.error.set('');
  }

  submit() {
    this.error.set('');
    this.busy.set(true);
    const call = this.mode() === 'login'
      ? this.auth.login(this.email, this.password)
      : this.auth.register(this.name, this.email, this.password);
    call.subscribe({
      next: () => { this.busy.set(false); this.closed.emit(); },
      error: e => { this.busy.set(false); this.error.set(apiErrorMessage(e)); },
    });
  }
}
