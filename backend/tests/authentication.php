<?php

declare(strict_types=1);

// HTTP integration tests: no PHPUnit or database is required.
require dirname(__DIR__) . '/vendor/autoload.php';

final class Client
{
    public array $cookies = [];

    public function __construct(private readonly string $baseUrl)
    {
    }

    public function request(string $method, string $path, array|string|null $body = null, array $headers = []): array
    {
        $headers = ['Content-Type' => 'application/json', ...$headers];
        if ($this->cookies !== []) {
            $headers['Cookie'] = implode('; ', array_map(
                static fn (string $key, string $value): string => $key . '=' . $value,
                array_keys($this->cookies),
                array_values($this->cookies),
            ));
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", array_map(
                static fn (string $key, string $value): string => $key . ': ' . $value,
                array_keys($headers),
                array_values($headers),
            )),
            'content' => is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : ($body ?? ''),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 5,
        ]]);
        $content = file_get_contents($this->baseUrl . $path, false, $context);
        if ($content === false) {
            throw new RuntimeException('HTTP request failed.');
        }
        $responseHeaders = $http_response_header ?? [];
        $result = ['status' => (int) explode(' ', $responseHeaders[0])[1], 'headers' => [], 'json' => json_decode($content, true)];
        foreach (array_slice($responseHeaders, 1) as $header) {
            [$name, $value] = explode(':', $header, 2);
            $result['headers'][strtolower($name)][] = trim($value);
            if (strtolower($name) === 'set-cookie') {
                [$cookie, $value] = explode('=', explode(';', trim($value), 2)[0], 2);
                if ($value === '' || $value === 'deleted') {
                    unset($this->cookies[$cookie]);
                } else {
                    $this->cookies[$cookie] = $value;
                }
            }
        }

        return $result;
    }
}

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
}

function removeDirectory(string $path): void
{
    if (!is_dir($path)) return;
    foreach (new FilesystemIterator($path) as $entry) {
        $entry->isDir() ? removeDirectory($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($path);
}

$root = sys_get_temp_dir() . '/abel-auth-test-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);
$process = null;
$password = bin2hex(random_bytes(16));
$hash = password_hash($password, PASSWORD_DEFAULT);
$credentials = ['email' => 'admin@example.com', 'password' => $password];
$exitCode = 0;

$stop = static function () use (&$process): void {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    $process = null;
};

$start = static function (string $mode = 'local', ?string $passwordHash = null) use (&$process, $root, $hash): string {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $environment = [
        ...getenv(),
        'APP_ENV' => $mode,
        'ADMIN_EMAIL' => 'admin@example.com',
        'ADMIN_PASSWORD_HASH' => $passwordHash ?? $hash,
        'ADMIN_STORAGE_PATH' => $root . '/' . $mode,
    ];
    $process = proc_open(
        [PHP_BINARY, '-d', 'session.cookie_domain=example.com', '-S', $address, '-t', 'public', 'public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']],
        $pipes,
        dirname(__DIR__),
        $environment,
    );
    if (!is_resource($process)) throw new RuntimeException('Could not start the test server.');
    fclose($pipes[0]);
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $connection = @stream_socket_client('tcp://' . $address, $errno, $error, .1);
        if ($connection !== false) {
            fclose($connection);
            return 'http://' . $address;
        }
        usleep(50000);
    }
    throw new RuntimeException('Test server did not start.');
};

try {
    $url = $start();
    $client = new Client($url);
    $response = $client->request('GET', '/api/health');
    check($response['status'] === 200, 'Health endpoint must stay public.');
    check(!isset($response['headers']['set-cookie']), 'Public requests must not create admin sessions.');
    check($client->request('GET', '/api/admin/auth/session')['status'] === 401, 'Anonymous session must be rejected.');
    check($client->request('GET', '/api/admin/private')['status'] === 401, 'All admin API paths must be protected.');
    check($client->request('GET', '/api/%61dmin/auth/session')['status'] === 401, 'Encoded route paths must not bypass authorization.');
    check($client->request('POST', '/api/admin/auth/login', $credentials)['status'] === 403, 'Login must require CSRF.');

    $client->cookies['abel_admin'] = str_repeat('a', 26);
    $response = $client->request('GET', '/api/admin/auth/csrf');
    $anonymousId = $client->cookies['abel_admin'];
    check($anonymousId !== str_repeat('a', 26), 'Session fixation must be rejected.');
    $token = $response['json']['csrfToken'];
    check(strlen($token) === 64, 'CSRF token must be a random 256-bit value.');
    $cookie = implode('; ', $response['headers']['set-cookie']);
    check(str_contains(strtolower($cookie), 'httponly'), 'Session cookie must be HttpOnly.');
    check(str_contains(strtolower($cookie), 'samesite=strict'), 'Session cookie must use SameSite=Strict.');
    check(!str_contains(strtolower($cookie), '; secure'), 'Local HTTP must work without Secure.');
    check($response['headers']['cache-control'] === ['no-store'], 'Auth responses must not be cached.');

    $other = new Client($url);
    $other->request('GET', '/api/admin/auth/csrf');
    check($other->request('POST', '/api/admin/auth/login', $credentials, ['X-CSRF-Token' => $token])['status'] === 403, 'CSRF token must be bound to its session.');
    check($client->request('POST', '/api/admin/auth/login', $credentials, ['X-CSRF-Token' => 'wrong'])['status'] === 403, 'Invalid CSRF must be rejected.');
    check($client->request('POST', '/api/admin/auth/login', ['email' => []], ['X-CSRF-Token' => $token])['status'] === 422, 'Malformed credentials must be rejected.');
    check($client->request('POST', '/api/admin/auth/login', 'email=x', ['X-CSRF-Token' => $token, 'Content-Type' => 'application/x-www-form-urlencoded'])['status'] === 415, 'Login must require JSON.');
    $response = $client->request('POST', '/api/admin/auth/login', '{', ['X-CSRF-Token' => $token]);
    check($response['status'] === 400, 'Invalid JSON must return a client error.');
    check($response['headers']['cache-control'] === ['no-store'], 'Errors must not be cached.');

    $response = $client->request('POST', '/api/admin/auth/login', ['email' => 'unknown@example.com', 'password' => $password], ['X-CSRF-Token' => $token]);
    check($response['status'] === 401, 'Unknown admin must be rejected.');
    $invalid = $client->request('POST', '/api/admin/auth/login', ['email' => $credentials['email'], 'password' => 'incorrect'], ['X-CSRF-Token' => $token]);
    check($invalid['status'] === 401 && $invalid['json'] === $response['json'], 'Wrong email and password must have the same public error.');
    check($client->request('GET', '/api/admin/auth/session')['status'] === 401, 'Failed login must not authenticate the session.');

    $response = $client->request('POST', '/api/admin/auth/login', ['email' => ' ADMIN@EXAMPLE.COM ', 'password' => $password], ['X-CSRF-Token' => $token]);
    check($response['status'] === 200, 'Valid admin must be able to log in.');
    check($response['json']['user']['email'] === $credentials['email'], 'Login must return the admin identity.');
    check(!str_contains(json_encode($response['json']), $hash), 'Password hashes must never be returned.');
    check($anonymousId !== $client->cookies['abel_admin'], 'Login must rotate the session ID.');
    $authenticatedId = $client->cookies['abel_admin'];
    $newToken = $response['json']['csrfToken'];
    check($newToken !== $token, 'Login must rotate the CSRF token.');
    $session = $client->request('GET', '/api/admin/auth/session');
    check($session['status'] === 200 && $session['json']['csrfToken'] === $newToken, 'Session must survive subsequent requests.');
    check($client->request('POST', '/api/admin/auth/logout', [], ['X-CSRF-Token' => $token])['status'] === 403, 'Pre-login token must not allow logout.');
    check($client->request('POST', '/api/admin/auth/logout', [], ['X-CSRF-Token' => $newToken])['status'] === 200, 'Logout must work with the current token.');
    check(!isset($client->cookies['abel_admin']), 'Logout must delete the browser cookie.');
    $client->cookies['abel_admin'] = $authenticatedId;
    check($client->request('GET', '/api/admin/auth/session')['status'] === 401, 'A logged-out cookie must no longer authenticate.');

    for ($i = 0; $i < 2; $i++) {
        $fresh = new Client($url);
        $csrf = $fresh->request('GET', '/api/admin/auth/csrf')['json']['csrfToken'];
        check($fresh->request('POST', '/api/admin/auth/login', ['email' => $credentials['email'], 'password' => 'incorrect'], ['X-CSRF-Token' => $csrf])['status'] === 401, 'Initial attempts must reach credential validation.');
    }
    $fresh = new Client($url);
    $csrf = $fresh->request('GET', '/api/admin/auth/csrf')['json']['csrfToken'];
    $blocked = $fresh->request('POST', '/api/admin/auth/login', $credentials, ['X-CSRF-Token' => $csrf, 'X-Forwarded-For' => '198.51.100.7']);
    check($blocked['status'] === 429, 'A fresh session and spoofed forwarding header must not bypass throttling.');
    check((int) $blocked['headers']['retry-after'][0] > 0, 'Throttling must include Retry-After.');

    unlink($root . '/local/login-attempts.json');
    foreach (['lastSeenAt' => 1801, 'createdAt' => 28801] as $timestamp => $age) {
        $csrf = $client->request('GET', '/api/admin/auth/csrf')['json']['csrfToken'];
        check($client->request('POST', '/api/admin/auth/login', $credentials, ['X-CSRF-Token' => $csrf])['status'] === 200, 'Fresh login must work before an expiry check.');
        session_save_path($root . '/local/sessions');
        session_id($client->cookies['abel_admin']);
        session_start(['use_cookies' => 0, 'cache_limiter' => '']);
        $_SESSION['admin'][$timestamp] = time() - $age;
        session_write_close();
        check($client->request('GET', '/api/admin/auth/session')['status'] === 401, $timestamp . ' expiry must invalidate the session.');
    }

    $csrf = $client->request('GET', '/api/admin/auth/csrf')['json']['csrfToken'];
    check($client->request('POST', '/api/admin/auth/login', $credentials, ['X-CSRF-Token' => $csrf])['status'] === 200, 'Fresh login must work before credential revocation.');
    $revokedCookie = $client->cookies;
    $stop();
    $revoked = new Client($start('local', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)));
    $revoked->cookies = $revokedCookie;
    check($revoked->request('GET', '/api/admin/auth/session')['status'] === 401, 'Changing the configured password must revoke previous sessions.');
    $stop();

    $production = new Client($start('production'));
    $response = $production->request('GET', '/api/admin/auth/csrf');
    $cookie = implode('; ', $response['headers']['set-cookie']);
    check(str_contains($cookie, '__Host-abel_admin='), 'Production must use a host-bound cookie name.');
    check(str_contains(strtolower($cookie), '; secure'), 'Production cookies must be Secure.');
    check(str_contains(strtolower($cookie), 'path=/') && !str_contains(strtolower($cookie), 'domain='), '__Host cookie must have Path=/ and no Domain.');
    $stop();

    $unconfigured = new Client($start('local', ''));
    $csrf = $unconfigured->request('GET', '/api/admin/auth/csrf')['json']['csrfToken'];
    check($unconfigured->request('POST', '/api/admin/auth/login', $credentials, ['X-CSRF-Token' => $csrf])['status'] === 503, 'Missing credentials must fail closed.');
    check($unconfigured->request('GET', '/api/health')['status'] === 200, 'Health must work without admin credentials.');

    fwrite(STDOUT, "OK: {$checks} authentication checks passed.\n");
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    if (is_file($root . '/server.log')) fwrite(STDERR, file_get_contents($root . '/server.log'));
    $exitCode = 1;
} finally {
    $stop();
    removeDirectory($root);
}

exit($exitCode);
