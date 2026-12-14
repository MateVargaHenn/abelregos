<?php

declare(strict_types=1);

use AbelRegos\Auth\AdminAuthenticationMiddleware;
use AbelRegos\Auth\AdminSession;
use AbelRegos\Auth\AuthConfig;
use AbelRegos\Auth\AuthRoutes;
use AbelRegos\Http\JsonResponse;
use Dotenv\Dotenv;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;

require __DIR__ . '/vendor/autoload.php';

Dotenv::createImmutable(__DIR__)->safeLoad();

$config = AuthConfig::fromEnvironment(__DIR__);
$session = new AdminSession($config);
$app = AppFactory::create();
$app->setBasePath('/api');

$app->get('/health', static fn () => JsonResponse::create([
    'status' => 'ok',
    'service' => 'abelregos-api',
])->withHeader('Cache-Control', 'no-store'));

AuthRoutes::register($app, $config, $session);

$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();
$app->add(new AdminAuthenticationMiddleware($session));

$errors = $app->addErrorMiddleware(false, true, true);
$errors->getDefaultErrorHandler()->forceContentType('application/json');

// Also cover error responses produced outside the authentication middleware.
$app->add(static fn (ServerRequestInterface $request, RequestHandlerInterface $handler) => $handler
    ->handle($request)
    ->withHeader('Cache-Control', 'no-store')
    ->withHeader('X-Content-Type-Options', 'nosniff'));

return $app;
