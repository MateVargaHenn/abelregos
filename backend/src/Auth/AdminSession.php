<?php

declare(strict_types=1);

namespace AbelRegos\Auth;

use RuntimeException;

final class AdminSession
{
    private const IDLE_TIMEOUT = 1800;
    private const MAX_LIFETIME = 28800;

    public function __construct(private readonly AuthConfig $config)
    {
    }

    public function start(): void
    {
        $path = $this->config->storagePath . '/sessions';
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create session storage.');
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string) self::MAX_LIFETIME);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_save_path($path);
        session_name($this->config->secureCookies ? '__Host-abel_admin' : 'abel_admin');
        session_cache_limiter('');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $this->config->secureCookies,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        if (!session_start()) {
            throw new RuntimeException('Cannot start admin session.');
        }
    }

    public function user(): ?array
    {
        $admin = $_SESSION['admin'] ?? null;
        if (!is_array($admin)) {
            return null;
        }

        $now = time();
        if (
            !$this->config->isConfigured()
            || !hash_equals($this->config->fingerprint(), $admin['fingerprint'] ?? '')
            || $now - ($admin['createdAt'] ?? 0) >= self::MAX_LIFETIME
            || $now - ($admin['lastSeenAt'] ?? 0) >= self::IDLE_TIMEOUT
        ) {
            $_SESSION = [];
            $this->regenerate();
            return null;
        }

        $_SESSION['admin']['lastSeenAt'] = $now;

        return ['email' => $this->config->email];
    }

    public function login(): void
    {
        $this->regenerate();
        $_SESSION = [
            'admin' => [
                'fingerprint' => $this->config->fingerprint(),
                'createdAt' => time(),
                'lastSeenAt' => time(),
            ],
            'csrfToken' => bin2hex(random_bytes(32)),
        ];
    }

    public function csrfToken(): string
    {
        return $_SESSION['csrfToken'] ??= bin2hex(random_bytes(32));
    }

    public function acceptsCsrfToken(string $token): bool
    {
        $expected = $_SESSION['csrfToken'] ?? '';

        return $expected !== '' && $token !== '' && hash_equals($expected, $token);
    }

    public function logout(): void
    {
        $_SESSION = [];
        session_destroy();
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $cookie['path'],
            'domain' => $cookie['domain'],
            'secure' => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'],
        ]);
    }

    private function regenerate(): void
    {
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Cannot rotate admin session.');
        }
    }
}
