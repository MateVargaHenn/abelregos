import { Routes } from '@angular/router';
import { adminAuthGuard } from './auth/admin-auth.guard';

export const routes: Routes = [
  {
    path: 'login',
    loadComponent: () => import('./auth/login').then((module) => module.Login),
  },
  {
    path: '',
    pathMatch: 'full',
    canActivate: [adminAuthGuard],
    loadComponent: () => import('./dashboard/dashboard').then((module) => module.Dashboard),
  },
  { path: '**', redirectTo: '' },
];
