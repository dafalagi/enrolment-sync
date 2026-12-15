<?php

declare(strict_types=1);

namespace App;

use PDO;

final class Database
{
    public static function connect(): PDO
    {
        $dotEnv = self::parseDotEnv(__DIR__ . '/../.env');

        $host = self::env('DB_HOST', $dotEnv, '127.0.0.1');
        $port = self::env('DB_PORT', $dotEnv, '5432');
        $name = self::env('DB_NAME', $dotEnv, 'sync');
        $user = self::env('DB_USER', $dotEnv, 'sync');
        $pass = self::env('DB_PASSWORD', $dotEnv, 'sync');

        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $name);

        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /**
     * @param array<string, string> $dotEnv
     */
    private static function env(string $key, array $dotEnv, string $default): string
    {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return $val;
        }

        return $dotEnv[$key] ?? $default;
    }

    /**
     * @return array<string, string>
     */
    private static function parseDotEnv(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        $vars = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $val] = explode('=', $line, 2);
            $vars[trim($key)] = trim($val);
        }

        return $vars;
    }
}