import { Component, DestroyRef, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Router } from '@angular/router';
import { finalize } from 'rxjs';
import { AdminAuthService } from '../auth/admin-auth.service';

@Component({
  selector: 'app-dashboard',
  template: `
    <main class="dashboard-page">
      <header class="admin-header">
        <div>
          <p class="eyebrow">Ábel Regős · Filmmaker</p>
          <h1>Adminisztráció</h1>
        </div>
        <button class="secondary" (click)="logout()" [disabled]="loggingOut()">
          {{ loggingOut() ? 'Kijelentkezés…' : 'Kijelentkezés' }}
        </button>
      </header>
      <section class="panel" aria-labelledby="welcome-title">
        <p class="eyebrow">Munkamenet aktív</p>
        <h2 id="welcome-title">Sikeres bejelentkezés</h2>
        <p>
          Bejelentkezve: <strong>{{ auth.user()?.email }}</strong>
        </p>
        <p class="intro">Itt kapnak majd helyet a tartalomkezelési funkciók.</p>
        @if (error()) {
          <p class="error-message" role="alert">{{ error() }}</p>
        }
      </section>
    </main>
  `,
})
export class Dashboard {
  protected readonly auth = inject(AdminAuthService);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly loggingOut = signal(false);
  protected readonly error = signal('');

  protected logout(): void {
    if (this.loggingOut()) return;
    this.loggingOut.set(true);
    this.error.set('');
    this.auth
      .logout()
      .pipe(
        finalize(() => this.loggingOut.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next: () => void this.router.navigateByUrl('/login'),
        error: () => this.error.set('A kijelentkezés nem sikerült. Próbáld újra.'),
      });
  }
}
