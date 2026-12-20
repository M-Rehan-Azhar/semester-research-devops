import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { App } from './app';
import { AuthService, authInterceptor } from './auth.service';
import { FEATURES, SAMPLE_RECORD } from './feature-schema';
import { PredictionService, apiErrorMessage } from './prediction.service';

describe('App', () => {
  let http: HttpTestingController;

  beforeEach(async () => {
    try { localStorage.clear(); } catch { /* jsdom without storage */ }
    await TestBed.configureTestingModule({
      imports: [App],
      providers: [provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting()],
    }).compileComponents();
    http = TestBed.inject(HttpTestingController);
  });

  it('creates the app with the 17-input schema', () => {
    const fixture = TestBed.createComponent(App);
    expect(fixture.componentInstance).toBeTruthy();
    expect(FEATURES.length).toBe(17);
  });

  it('renders the title, four tabs and one control per feature', async () => {
    const fixture = TestBed.createComponent(App);
    await fixture.whenStable();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('h1')?.textContent).toContain('Social Media Virality');
    expect(el.querySelectorAll('.tabs button').length).toBe(4);
    expect(el.querySelectorAll('.field').length).toBe(FEATURES.length);
  });

  it('builds a payload only when every field is filled', () => {
    const app = TestBed.createComponent(App).componentInstance;
    app.loadSample();
    app.values['topic'] = null;
    app.predict();
    expect(app.error()).toContain('Topic');
  });

  it('sends the prediction to the PHP API', () => {
    const app = TestBed.createComponent(App).componentInstance;
    app.loadSample();
    app.predict();
    const req = http.expectOne('/api/predict');
    expect(req.request.method).toBe('POST');
    expect(req.request.body['day_of_week']).toBe(String(SAMPLE_RECORD['day_of_week']));
    expect(Object.keys(req.request.body).length).toBe(17);
  });

  it('asks to sign in before opening the history', () => {
    const app = TestBed.createComponent(App).componentInstance;
    app.openTab('history');
    expect(app.tab()).toBe('predict');
    expect(app.showAuth()).toBe(true);
  });
});

describe('AuthService + interceptor', () => {
  beforeEach(() => {
    try { localStorage.clear(); } catch { /* ignore */ }
    TestBed.configureTestingModule({
      providers: [provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting()],
    });
  });

  it('stores the token on login and sends it as a bearer header', () => {
    const http = TestBed.inject(HttpTestingController);
    const auth = TestBed.inject(AuthService);
    auth.login('r@x.com', 'password123').subscribe();
    http.expectOne('/api/auth/login').flush({
      token: 'abc123', token_type: 'Bearer', expires_at: '2999-01-01T00:00:00Z',
      user: { id: 1, name: 'Rehan', email: 'r@x.com', created_at: '' },
    });
    expect(auth.loggedIn()).toBe(true);

    TestBed.inject(PredictionService).records().subscribe();
    const req = http.expectOne('/api/records');
    expect(req.request.headers.get('Authorization')).toBe('Bearer abc123');

    auth.logout();
    http.expectOne('/api/auth/logout');
    expect(auth.loggedIn()).toBe(false);
  });

  it('formats API errors', () => {
    expect(apiErrorMessage({ status: 0 })).toContain('PHP backend');
    expect(apiErrorMessage({ status: 400, error: { error: 'Invalid input values', fields: { followers: 'must be a number' } } }))
      .toBe('Invalid input values (HTTP 400) — followers must be a number');
  });
});
