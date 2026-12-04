<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Minimal .env loader - no external dependencies.
 *
 * Supported syntax:
 *   KEY=VALUE                unquoted (trailing " # comment" is stripped)
 *   KEY="quoted value"       double quotes, \n \t \" escapes interpreted
 *   KEY='literal value'      single quotes, taken verbatim
 *   # comment line / blank lines
 *
 * Variables already present in the real environment always win; .env values
 * are only exported for keys that are not already set.
 */
final class Dotenv
{
    /**
     * @param list<string> $candidates paths in priority order
     */
    public static function find(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<string, string> parsed variables in file order
     */
    public static function load(string $path, bool $override = false): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return [];
        }

        $vars = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            if ($name === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $name)) {
                continue;
            }

            $value = self::unquote(trim($value));

            $vars[$name] = $value;
            if ($override || getenv($name) === false) {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }

        return $vars;
    }

    /**
     * Read a configuration value with CLI-overrides handled by the caller:
     * $_SERVER/$_ENV (filled from .env and the real environment) then putenv.
     */
    public static function get(string $name, ?string $default = null): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
        if ($value === false || $value === null || $value === '') {
            return $default;
        }

        return (string) $value;
    }

    private static function unquote(string $value): string
    {
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $quote = $value[0];
            if (strlen($value) >= 2 && substr($value, -1) === $quote) {
                $value = substr($value, 1, -1);
                if ($quote === '"') {
                    $value = str_replace(['\\n', '\\t', '\\"', '\\\\'], ["\n", "\t", '"', '\\'], $value);
                }

                return $value;
            }
        }

        // unquoted value: strip a trailing inline comment
        $pos = strpos($value, ' #');
        if ($pos !== false) {
            $value = rtrim(substr($value, 0, $pos));
        }

        return $value;
    }
}
