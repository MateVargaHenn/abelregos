import { HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { finalize } from 'rxjs';
import { AdminAuthService } from './admin-auth.service';

@Component({
  selector: 'app-login',
  imports: [ReactiveFormsModule],
  templateUrl: './login.html',
})
export class Login {
  private readonly auth = inject(AdminAuthService);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  private readonly formBuilder = inject(NonNullableFormBuilder);

  protected readonly submitting = signal(false);
  protected readonly error = signal(
    inject(ActivatedRoute).snapshot.queryParamMap.has('unavailable')
      ? 'A szerver jelenleg nem érhető el. Próbáld újra később.'
      : '',
  );
  protected readonly form = this.formBuilder.group({
    email: ['', [Validators.required, Validators.email, Validators.maxLength(254)]],
    password: ['', [Validators.required, Validators.maxLength(72)]],
  });

  protected submit(): void {
    if (this.submitting()) return;
    this.form.markAllAsTouched();
    if (this.form.invalid) return;

    this.submitting.set(true);
    this.error.set('');
    const { email, password } = this.form.getRawValue();
    this.auth
      .login(email, password)
      .pipe(
        finalize(() => this.submitting.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next: () => {
          this.form.controls.password.reset();
          void this.router.navigateByUrl('/');
        },
        error: (error: HttpErrorResponse) => {
          const messages: Record<number, string> = {
            401: 'Hibás e-mail-cím vagy jelszó.',
            403: 'A munkamenet lejárt. Próbálj újra bejelentkezni.',
            422: 'Ellenőrizd az e-mail-címet és a jelszót.',
            429: 'Túl sok bejelentkezési kísérlet. Próbáld újra 15 perc múlva.',
            503: 'Az adminbejelentkezés még nincs beállítva.',
          };
          this.error.set(
            messages[error.status] ?? 'A bejelentkezés nem sikerült. Próbáld újra később.',
          );
        },
      });
  }
}
