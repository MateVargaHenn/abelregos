import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, throwError } from 'rxjs';
import { AdminAuthService } from './admin-auth.service';

export const adminAuthInterceptor: HttpInterceptorFn = (request, next) => {
  // Only our relative API URLs receive credentials and the CSRF token.
  if (!request.url.startsWith('/api/admin/')) {
    return next(request);
  }

  const auth = inject(AdminAuthService);
  const router = inject(Router);
  const csrfToken = auth.csrfToken;
  const mutates = !['GET', 'HEAD', 'OPTIONS'].includes(request.method);
  const authenticatedRequest = request.clone({
    withCredentials: true,
    ...(mutates && csrfToken ? { setHeaders: { 'X-CSRF-Token': csrfToken } } : {}),
  });

  return next(authenticatedRequest).pipe(
    catchError((error: HttpErrorResponse) => {
      if (
        error.status === 401 &&
        request.url !== '/api/admin/auth/login' &&
        request.url !== '/api/admin/auth/session'
      ) {
        auth.clearSession();
        void router.navigateByUrl('/login');
      }
      return throwError(() => error);
    }),
  );
};
