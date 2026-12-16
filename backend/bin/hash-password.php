<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Read from standard input so the password is not passed in a process argument.
fwrite(STDERR, "Jelszó (helyi terminálban látható lehet a beírt szöveg): ");
$input = fgets(STDIN);
if ($input === false) {
    fwrite(STDERR, "Nem érkezett jelszó a standard bemenetről. Futtasd közvetlenül: php bin/hash-password.php\n");
    exit(1);
}

$password = rtrim($input, "\r\n");
if (strlen($password) < 12 || strlen($password) > 72) {
    fwrite(STDERR, "12–72 bájt hosszú jelszó szükséges.\n");
    exit(1);
}

fwrite(STDOUT, password_hash($password, PASSWORD_DEFAULT) . PHP_EOL);
