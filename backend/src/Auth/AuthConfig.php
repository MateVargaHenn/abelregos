<?php

declare(strict_types=1);

namespace AbelRegos\Auth;

final readonly class AuthConfig
{
    public function __construct(
        public string $email,
        public string $passwordHash,
        public bool $secureCookies,
        public string $storagePath,
    ) {
    }

    public static function fromEnvironment(string $backendPath): self
    {
        $read = static fn (string $name, string $default = ''): string =>
            $_ENV[$name] ?? $_SERVER[$name] ?? (getenv($name) ?: $default);

        return new self(
            strtolower(trim($read('ADMIN_EMAIL'))),
            $read('ADMIN_PASSWORD_HASH'),
            $read('APP_ENV', 'production') !== 'local',
            $read('ADMIN_STORAGE_PATH', $backendPath . '/var'),
        );
    }

    public function isConfigured(): bool
    {
        return filter_var($this->email, FILTER_VALIDATE_EMAIL) !== false
            && password_get_info($this->passwordHash)['algoName'] !== 'unknown';
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->email . "\0" . $this->passwordHash);
    }
}
