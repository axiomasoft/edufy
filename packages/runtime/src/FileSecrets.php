<?php

declare(strict_types=1);

namespace Edufy\Runtime;

use JsonException;
use RuntimeException;
use stdClass;

/** Read the secrets mounted for this application before Laravel reads its configuration. */
final class FileSecrets
{
    public static function load(?string $directory = null): void
    {
        if (getenv('EDUFY_RUNTIME_SECRET_FILES') !== '1') {
            return;
        }

        if ($directory === null || $directory === '') {
            $configured = getenv('EDUFY_RUNTIME_SECRETS_DIR');
            $directory = $configured === false || $configured === '' ? '/run/secrets' : $configured;
        }

        $key = self::resolveSecretFile($directory, 'APP_KEY', 'app_key');
        if (! str_starts_with($key, 'base64:') || strlen((string) base64_decode(substr($key, 7), true)) !== 32) {
            throw new RuntimeException('Invalid mounted application key.');
        }
        $secrets = ['APP_KEY' => $key];
        if (getenv('DB_CONNECTION') === 'pgsql') {
            $password = self::resolveSecretFile($directory, 'DB_PASSWORD', 'db_password');
            if (strpbrk($password, "\r\n") !== false) {
                throw new RuntimeException('Invalid mounted database password.');
            }
            $secrets['DB_PASSWORD'] = $password;
        }
        $allowed = explode(',', (string) getenv('EDUFY_WIRE_CREDENTIAL_NAMES'));
        try {
            $wire = json_decode(self::read($directory.'/wire.json'), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid wire credential document.');
        }
        if (! $wire instanceof stdClass) {
            throw new RuntimeException('Wire credential document must be an object.');
        }
        foreach ($wire as $name => $value) {
            if (! preg_match('/\A[A-Z][A-Z0-9_]*_CREDENTIAL\z/D', $name) || ! in_array($name, $allowed, true)
                || ! is_string($value) || strlen($value) < 32 || strpbrk($value, "\0\r\n") !== false) {
                throw new RuntimeException('Invalid or undeclared wire credential.');
            }
            $secrets[$name] = $value;
        }
        foreach ($secrets as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    private static function resolveSecretFile(string $directory, string $canonicalName, string $legacyName): string
    {
        $canonical = $directory.'/'.$canonicalName;
        $legacy = $directory.'/'.$legacyName;
        if (file_exists($canonical) || is_link($canonical)) {
            return self::read($canonical, file_exists($legacy) || is_link($legacy) ? $legacy : null);
        }

        return self::read(file_exists($legacy) || is_link($legacy) ? $legacy : $canonical);
    }

    private static function read(string $path, ?string $duplicate = null): string
    {
        $value = self::readBytes($path);
        if ($duplicate !== null) {
            $other = self::readBytes($duplicate);
            if (trim($value) !== trim($other)) {
                throw new RuntimeException('Ambiguous duplicate secret file: '.basename($path).'/'.basename($duplicate).'.');
            }
        }
        if (trim($value) === '') {
            throw new RuntimeException('Missing or invalid mounted secret: '.basename($path));
        }

        return rtrim($value, "\r\n");
    }

    private static function readBytes(string $path): string
    {
        $value = is_file($path) ? @file_get_contents($path) : false;
        if ($value === false || str_contains($value, "\0")) {
            throw new RuntimeException('Missing or invalid mounted secret: '.basename($path));
        }

        return $value;
    }
}
