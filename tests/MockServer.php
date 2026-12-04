<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests;

/**
 * Starts and controls the mock DeepL server (tests/mock-server/router.php)
 * on a locally bound port for the HTTP/Integration test-suites.
 */
final class MockServer
{
    private const STATE_FILE = __DIR__ . '/.mock-state.json';
    private static ?array $server = null;

    /**
     * Base URL of the running mock server (starts it on first use).
     */
    public static function url(): string
    {
        if (self::$server !== null) {
            return self::$server['url'];
        }

        $port = self::freePort();
        $router = __DIR__ . '/mock-server/router.php';

        // array-form command: no shell in between, so the pid is the PHP
        // server process itself; stdout/stderr (access log) go to /dev/null
        // so the pipes can never fill up and block the server.
        $env = getenv();
        $env['MOCK_STATE_FILE'] = self::STATE_FILE;
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
            ],
            $pipes,
            __DIR__,
            $env,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('cannot start mock server');
        }

        self::$server = ['process' => $process, 'url' => 'http://127.0.0.1:' . $port];
        register_shutdown_function(static fn () => self::stop());

        // wait until the server answers /health
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $probe = @file_get_contents(self::$server['url'] . '/health', false, stream_context_create(['http' => ['timeout' => 0.3]]));
            if (is_string($probe) && str_contains($probe, '"ok"')) {
                return self::$server['url'];
            }
            usleep(50_000);
        }

        throw new \RuntimeException('mock server did not become ready within 5 s');
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function setState(array $state): void
    {
        @file_put_contents(self::STATE_FILE, json_encode($state, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<string, mixed>
     */
    public static function state(): array
    {
        if (!is_file(self::STATE_FILE)) {
            return [];
        }

        return json_decode((string) file_get_contents(self::STATE_FILE), true) ?: [];
    }

    /**
     * Reset to default (success) behavior and clear recorded requests.
     */
    public static function reset(): void
    {
        self::setState(['behavior' => 'ok', 'key' => 'mock-key', 'counters' => [], 'last_request' => null]);
    }

    public static function stop(): void
    {
        if (self::$server === null) {
            return;
        }
        $status = proc_get_status(self::$server['process']);
        if (is_array($status) && isset($status['pid']) && $status['running']) {
            // array-form proc_open: the pid is the PHP server process itself
            @exec('kill ' . (int) $status['pid'] . ' 2>/dev/null');
        }
        proc_terminate(self::$server['process']);
        proc_close(self::$server['process']);
        self::$server = null;
        @unlink(self::STATE_FILE);
    }

    public static function stateFile(): string
    {
        return self::STATE_FILE;
    }

    private static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!is_resource($socket)) {
            throw new \RuntimeException('cannot bind a local port for the mock server: ' . $errstr);
        }
        $address = stream_socket_get_name($socket, false);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        fclose($socket);

        return $port;
    }
}
