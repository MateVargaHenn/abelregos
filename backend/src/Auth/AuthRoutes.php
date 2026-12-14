<?php

declare(strict_types=1);

namespace AbelRegos\Auth;

use AbelRegos\Http\JsonResponse;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;

final class AuthRoutes
{
    public static function register(App $app, AuthConfig $config, AdminSession $session): void
    {
        $app->get('/admin/auth/csrf', static fn (): ResponseInterface => JsonResponse::create([
            'csrfToken' => $session->csrfToken(),
        ]));

        $app->get('/admin/auth/session', static fn (ServerRequestInterface $request): ResponseInterface => JsonResponse::create([
            'user' => $request->getAttribute('admin'),
            'csrfToken' => $session->csrfToken(),
        ]));

        $app->post('/admin/auth/login', static function (ServerRequestInterface $request) use ($config, $session): ResponseInterface {
            if (!$config->isConfigured()) {
                return JsonResponse::create(['message' => 'Az adminbejelentkezés nincs beállítva.'], 503);
            }

            if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) !== 'application/json') {
                return JsonResponse::create(['message' => 'JSON kérés szükséges.'], 415);
            }

            try {
                $body = json_decode((string) $request->getBody(), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return JsonResponse::create(['message' => 'Érvénytelen JSON kérés.'], 400);
            }
            if (!is_array($body) || !is_string($body['email'] ?? null) || !is_string($body['password'] ?? null)
                || strlen($body['email']) > 254 || strlen($body['password']) > 72
                || $body['email'] === '' || $body['password'] === '') {
                return JsonResponse::create(['message' => 'Add meg az e-mail-címet és a jelszót.'], 422);
            }

            $retryAfter = (new LoginThrottle($config->storagePath))->consume(
                (string) ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'),
            );
            if ($retryAfter > 0) {
                return JsonResponse::create(['message' => 'Túl sok bejelentkezési kísérlet. Próbáld újra később.'], 429)
                    ->withHeader('Retry-After', (string) $retryAfter);
            }

            // Verify the password even for an unknown email to avoid a fast account probe.
            $passwordMatches = password_verify($body['password'], $config->passwordHash);
            if (!hash_equals($config->email, strtolower(trim($body['email']))) || !$passwordMatches) {
                return JsonResponse::create(['message' => 'Hibás e-mail-cím vagy jelszó.'], 401);
            }

            $session->login();

            return JsonResponse::create([
                'user' => $session->user(),
                'csrfToken' => $session->csrfToken(),
            ]);
        });

        $app->post('/admin/auth/logout', static function () use ($session): ResponseInterface {
            $session->logout();

            return JsonResponse::create(['message' => 'Sikeres kijelentkezés.']);
        });
    }
}
