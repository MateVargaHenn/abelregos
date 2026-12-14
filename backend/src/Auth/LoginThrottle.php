<?php

declare(strict_types=1);

namespace AbelRegos\Auth;

use RuntimeException;

final class LoginThrottle
{
    private const WINDOW = 900;

    public function __construct(private readonly string $storagePath)
    {
    }

    // File locking makes the limits apply across sessions and PHP workers.
    public function consume(string $ipAddress): int
    {
        if (!is_dir($this->storagePath) && !mkdir($this->storagePath, 0700, true) && !is_dir($this->storagePath)) {
            throw new RuntimeException('Cannot create login attempt storage.');
        }

        $file = fopen($this->storagePath . '/login-attempts.json', 'c+');
        if ($file === false) {
            throw new RuntimeException('Cannot open login attempt storage.');
        }

        try {
            if (!flock($file, LOCK_EX)) {
                throw new RuntimeException('Cannot lock login attempt storage.');
            }

            $contents = stream_get_contents($file);
            $attempts = $contents === '' ? [] : json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            $now = time();
            foreach ($attempts as $key => $timestamps) {
                $attempts[$key] = array_values(array_filter(
                    $timestamps,
                    static fn (int $timestamp): bool => $timestamp > $now - self::WINDOW,
                ));
                if ($attempts[$key] === []) {
                    unset($attempts[$key]);
                }
            }

            $limits = ['all' => 30, hash('sha256', $ipAddress) => 5];
            foreach ($limits as $key => $limit) {
                if (count($attempts[$key] ?? []) >= $limit) {
                    return max(1, $attempts[$key][0] + self::WINDOW - $now);
                }
            }

            foreach ($limits as $key => $limit) {
                $attempts[$key][] = $now;
            }
            $encoded = json_encode($attempts, JSON_THROW_ON_ERROR);
            rewind($file);
            if (!ftruncate($file, 0) || fwrite($file, $encoded) !== strlen($encoded) || !fflush($file)) {
                throw new RuntimeException('Cannot save login attempt storage.');
            }

            return 0;
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
