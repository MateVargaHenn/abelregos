import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable, signal } from '@angular/core';
import { catchError, map, of, switchMap, tap, throwError } from 'rxjs';

export interface AdminUser {
  email: string;
}

interface AdminSession {
  user: AdminUser;
  csrfToken: string;
}

@Injectable({ providedIn: 'root' })
export class AdminAuthService {
  private readonly http = inject(HttpClient);
  private readonly currentUser = signal<AdminUser | null>(null);
  private token: string | null = null;

  readonly user = this.currentUser.asReadonly();

  get csrfToken(): string | null {
    return this.token;
  }

  restoreSession() {
    return this.http.get<AdminSession>('/api/admin/auth/session').pipe(
      tap((session) => this.setSession(session)),
      map((session) => session.user),
      catchError((error: HttpErrorResponse) => {
        if (error.status === 401) {
          this.clearSession();
          return of(null);
        }
        return throwError(() => error);
      }),
    );
  }

  login(email: string, password: string) {
    return this.refreshCsrf().pipe(
      switchMap(() => this.http.post<AdminSession>('/api/admin/auth/login', { email, password })),
      tap((session) => this.setSession(session)),
      map((session) => session.user),
    );
  }

  logout() {
    return this.refreshCsrf().pipe(
      switchMap(() => this.http.post('/api/admin/auth/logout', {})),
      tap(() => this.clearSession()),
      map(() => undefined),
    );
  }

  clearSession(): void {
    this.currentUser.set(null);
    this.token = null;
  }

  private refreshCsrf() {
    return this.http
      .get<{ csrfToken: string }>('/api/admin/auth/csrf')
      .pipe(tap((response) => (this.token = response.csrfToken)));
  }

  private setSession(session: AdminSession): void {
    this.currentUser.set(session.user);
    this.token = session.csrfToken;
  }
}
