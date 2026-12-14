<?php

declare(strict_types=1);

namespace AbelRegos\Auth;

use AbelRegos\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AdminAuthenticationMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly AdminSession $session)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Slim decodes route paths; apply the same normalization before authorization.
        $path = rawurldecode($request->getUri()->getPath());
        if ($path !== '/api/admin' && !str_starts_with($path, '/api/admin/')) {
            return $handler->handle($request);
        }

        $this->session->start();
        try {
            $response = $this->handleAdmin($request, $handler);
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        }

        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function handleAdmin(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = rawurldecode($request->getUri()->getPath());
        $method = $request->getMethod();
        $public = ($method === 'GET' && $path === '/api/admin/auth/csrf')
            || ($method === 'POST' && $path === '/api/admin/auth/login');

        $user = $this->session->user();
        if (!$public && $user === null) {
            return JsonResponse::create(['message' => 'Bejelentkezés szükséges.'], 401);
        }

        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
            && !$this->session->acceptsCsrfToken($request->getHeaderLine('X-CSRF-Token'))) {
            return JsonResponse::create(['message' => 'Érvénytelen CSRF-token. Frissítsd az oldalt.'], 403);
        }

        return $handler->handle($request->withAttribute('admin', $user));
    }
}
