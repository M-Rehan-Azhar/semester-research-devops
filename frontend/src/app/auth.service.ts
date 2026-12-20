import { Injectable, computed, inject, signal } from '@angular/core';
import { HttpClient, HttpInterceptorFn } from '@angular/common/http';
import { Observable, tap } from 'rxjs';

export interface User {
  id: number;
  name: string;
  email: string;
  created_at: string;
}

export interface AuthResponse {
  token: string;
  token_type: 'Bearer';
  expires_at: string;
  user: User;
}

const KEY = 'virality.session';

/** Session state for the PHP API's bearer-token auth (token kept in localStorage when available). */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private http = inject(HttpClient);
  readonly token = signal<string | null>(null);
  readonly user = signal<User | null>(null);
  readonly loggedIn = computed(() => this.user() !== null);

  constructor() {
    try {
      const saved = JSON.parse(localStorage.getItem(KEY) ?? 'null') as AuthResponse | null;
      if (saved?.token && new Date(saved.expires_at) > new Date()) {
        this.token.set(saved.token);
        this.user.set(saved.user);
      }
    } catch {
      /* storage unavailable: session lasts for this page only */
    }
  }

  register(name: string, email: string, password: string): Observable<AuthResponse> {
    return this.http.post<AuthResponse>('/api/auth/register', { name, email, password }).pipe(tap(r => this.store(r)));
  }

  login(email: string, password: string): Observable<AuthResponse> {
    return this.http.post<AuthResponse>('/api/auth/login', { email, password }).pipe(tap(r => this.store(r)));
  }

  /** Confirms a restored session is still valid on the server. */
  refresh(): void {
    if (!this.token()) return;
    this.http.get<{ user: User }>('/api/auth/me').subscribe({
      next: r => this.user.set(r.user),
      error: () => this.clear(),
    });
  }

  logout(): void {
    if (this.token()) this.http.post('/api/auth/logout', {}).subscribe({ error: () => undefined });
    this.clear();
  }

  clear(): void {
    this.token.set(null);
    this.user.set(null);
    try { localStorage.removeItem(KEY); } catch { /* ignore */ }
  }

  private store(r: AuthResponse): void {
    this.token.set(r.token);
    this.user.set(r.user);
    try { localStorage.setItem(KEY, JSON.stringify(r)); } catch { /* ignore */ }
  }
}

/** Adds the bearer token to every same-origin /api request. */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const token = inject(AuthService).token();
  if (token && req.url.startsWith('/api/')) {
    req = req.clone({ setHeaders: { Authorization: `Bearer ${token}` } });
  }
  return next(req);
};
