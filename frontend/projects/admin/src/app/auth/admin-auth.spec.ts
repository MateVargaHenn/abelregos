import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import {
  ActivatedRouteSnapshot,
  provideRouter,
  Router,
  RouterStateSnapshot,
} from '@angular/router';
import { firstValueFrom, Observable } from 'rxjs';
import { adminAuthGuard } from './admin-auth.guard';
import { adminAuthInterceptor } from './admin-auth.interceptor';
import { AdminAuthService } from './admin-auth.service';

describe('Admin cookie authentication', () => {
  let auth: AdminAuthService;
  let http: HttpTestingController;
  const user = { email: 'admin@example.com' };

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        provideHttpClient(withInterceptors([adminAuthInterceptor])),
        provideHttpClientTesting(),
      ],
    });
    auth = TestBed.inject(AdminAuthService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('fetches a session-bound CSRF token before login and adopts the rotated token', async () => {
    const result = firstValueFrom(auth.login(user.email, 'example-password'));
    const csrf = http.expectOne('/api/admin/auth/csrf');
    expect(csrf.request.withCredentials).toBe(true);
    expect(csrf.request.headers.has('X-CSRF-Token')).toBe(false);
    csrf.flush({ csrfToken: 'anonymous-token' });
    const login = http.expectOne('/api/admin/auth/login');
    expect(login.request.method).toBe('POST');
    expect(login.request.withCredentials).toBe(true);
    expect(login.request.headers.get('X-CSRF-Token')).toBe('anonymous-token');
    expect(login.request.body).toEqual({ email: user.email, password: 'example-password' });
    login.flush({ user, csrfToken: 'authenticated-token' });
    expect(await result).toEqual(user);
    expect(auth.user()).toEqual(user);
    expect(auth.csrfToken).toBe('authenticated-token');
  });

  it('restores user and CSRF state from the backend after a page reload', async () => {
    expect(auth.user()).toBeNull();
    const result = firstValueFrom(auth.restoreSession());
    http.expectOne('/api/admin/auth/session').flush({ user, csrfToken: 'restored-token' });
    expect(await result).toEqual(user);
    expect(auth.user()).toEqual(user);
    expect(auth.csrfToken).toBe('restored-token');
  });

  it('treats an expired session as anonymous', async () => {
    const result = firstValueFrom(auth.restoreSession());
    http
      .expectOne('/api/admin/auth/session')
      .flush({}, { status: 401, statusText: 'Unauthorized' });
    expect(await result).toBeNull();
    expect(auth.csrfToken).toBeNull();
  });

  it('keeps an API outage distinguishable from an anonymous session', async () => {
    const result = firstValueFrom(auth.restoreSession()).catch((error) => error.status);
    http.expectOne('/api/admin/auth/session').flush({}, { status: 503, statusText: 'Unavailable' });
    expect(await result).toBe(503);
  });

  it('refreshes CSRF before logout and clears in-memory authentication after success', async () => {
    const restore = firstValueFrom(auth.restoreSession());
    http.expectOne('/api/admin/auth/session').flush({ user, csrfToken: 'old-token' });
    await restore;
    const result = firstValueFrom(auth.logout());
    http.expectOne('/api/admin/auth/csrf').flush({ csrfToken: 'fresh-token' });
    const logout = http.expectOne('/api/admin/auth/logout');
    expect(logout.request.headers.get('X-CSRF-Token')).toBe('fresh-token');
    logout.flush({ message: 'ok' });
    await result;
    expect(auth.user()).toBeNull();
    expect(auth.csrfToken).toBeNull();
  });

  it('keeps the login form responsible for a wrong-password error', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl');
    const result = firstValueFrom(auth.login(user.email, 'wrong')).catch((error) => error.status);
    http.expectOne('/api/admin/auth/csrf').flush({ csrfToken: 'token' });
    http.expectOne('/api/admin/auth/login').flush({}, { status: 401, statusText: 'Unauthorized' });
    expect(await result).toBe(401);
    expect(navigate).not.toHaveBeenCalled();
  });

  it('does not leak credentials or CSRF headers to other URLs', async () => {
    const restore = firstValueFrom(auth.restoreSession());
    http.expectOne('/api/admin/auth/session').flush({ user, csrfToken: 'secret-token' });
    await restore;
    const client = TestBed.inject(HttpClient);
    for (const url of [
      'https://other.example/api/admin/update',
      '//other.example/api/admin/update',
      '/api/public/contact',
    ]) {
      const result = firstValueFrom(client.post(url, {}));
      const request = http.expectOne(url);
      expect(request.request.withCredentials).toBe(false);
      expect(request.request.headers.has('X-CSRF-Token')).toBe(false);
      request.flush({});
      await result;
    }
  });

  it('redirects an expired protected API request back to login', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    const result = firstValueFrom(TestBed.inject(HttpClient).get('/api/admin/content')).catch(
      (error) => error.status,
    );
    http.expectOne('/api/admin/content').flush({}, { status: 401, statusText: 'Unauthorized' });
    expect(await result).toBe(401);
    expect(navigate).toHaveBeenCalledWith('/login');
  });

  it('checks the server before admitting a protected route', async () => {
    const guard = TestBed.runInInjectionContext(() =>
      adminAuthGuard({} as ActivatedRouteSnapshot, {} as RouterStateSnapshot),
    );
    const result = firstValueFrom(guard as Observable<boolean>);
    http.expectOne('/api/admin/auth/session').flush({ user, csrfToken: 'token' });
    expect(await result).toBe(true);
  });

  it('redirects anonymous navigation to login', async () => {
    const guard = TestBed.runInInjectionContext(() =>
      adminAuthGuard({} as ActivatedRouteSnapshot, {} as RouterStateSnapshot),
    );
    const result = firstValueFrom(guard as Observable<unknown>);
    http
      .expectOne('/api/admin/auth/session')
      .flush({}, { status: 401, statusText: 'Unauthorized' });
    expect(
      TestBed.inject(Router).serializeUrl((await result) as ReturnType<Router['createUrlTree']>),
    ).toBe('/login');
  });
});
