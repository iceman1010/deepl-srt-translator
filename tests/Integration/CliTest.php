<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Integration;

use DeeplSrtTranslator\Tests\MockServer;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end CLI tests: the real bin/deepl-srt-translate script against the
 * mock DeepL server. Never touches the real API (no key required).
 */
final class CliTest extends TestCase
{
    private string $bin;

    protected function setUp(): void
    {
        MockServer::reset();
        $this->bin = dirname(__DIR__, 2) . '/bin/deepl-srt-translate';
    }

    public static function setUpBeforeClass(): void
    {
        MockServer::url();
    }

    private function tempOutput(string $ext = 'srt'): string
    {
        return tempnam(sys_get_temp_dir(), 'dst-cli-') . '.' . $ext;
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runCli(array $args): array
    {
        $command = 'env -u DEEPL_API_KEY -u DEEPL_HOST '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->bin);
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }

        $stdout = $stderr = '';
        exec($command . ' 2>/tmp/opencode/dst-cli-stderr', $outputLines, $exitCode);
        $stdout = implode("\n", $outputLines);
        $stderr = (string) file_get_contents('/tmp/opencode/dst-cli-stderr');
        @unlink('/tmp/opencode/dst-cli-stderr');

        return ['exit' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @param array<string, string> $extra
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runTranslate(string $input, string $output, array $extra = []): array
    {
        return $this->runCli(array_merge([
            'translate', $input, $output,
            '--target-lang=de',
            '--separator=¶',
            '--api-key=mock-key',
            '--host=' . MockServer::url(),
            '--env-file=/tmp/opencode/dst-no.env',
        ], $extra));
    }

    private function fixture(string $name): string
    {
        return dirname(__DIR__) . '/fixtures/' . $name;
    }

    public function testTranslateWritesTranslatedFileAndExitsZero(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertFileExists($output);
        $content = (string) file_get_contents($output);
        self::assertStringContainsString('»Where are the keys?', $content);
        self::assertStringContainsString('00:00:01,000 --> 00:00:03,500', $content);
        self::assertStringContainsString('Translated 8/8 captions', $result['stdout']);
        self::assertStringContainsString('mode: joined (separator "¶")', $result['stdout']);
        unlink($output);
    }

    public function testJsonSummaryIsMachineReadable(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--json']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $json = json_decode($result['stdout'], true);
        self::assertIsArray($json);
        self::assertTrue($json['ok']);
        self::assertSame(8, $json['result']['cues_translated']);
        self::assertSame('joined', $json['result']['mode']);
        unlink($output);
    }

    public function testDryRunPerformsNoRequests(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--dry-run']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertFileDoesNotExist($output);
        self::assertSame(0, (int) (MockServer::state()['counters']['translate_hits'] ?? 0));
    }

    public function testMissingTargetLangIsAUsageError(): void
    {
        $output = $this->tempOutput();

        $result = $this->runCli([
            'translate', $this->fixture('basic.srt'), $output,
            '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=/tmp/opencode/dst-no.env',
        ]);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('--target-lang', $result['stderr']);
    }

    public function testMissingApiKeyIsAConfigError(): void
    {
        $output = $this->tempOutput();

        $result = $this->runCli([
            'translate', $this->fixture('basic.srt'), $output,
            '--target-lang=de', '--env-file=/tmp/opencode/dst-no.env',
        ]);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('DEEPL_API_KEY', $result['stderr']);
    }

    public function testUnsupportedTargetLangIsAUsageError(): void
    {
        $output = $this->tempOutput();

        $result = $this->runCli([
            'translate', $this->fixture('basic.srt'), $output,
            '--target-lang=xx', '--api-key=mock-key', '--env-file=/tmp/opencode/dst-no.env',
        ]);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('unsupported target language', $result['stderr']);
    }

    public function testInputFileNotFoundIsAUsageError(): void
    {
        $result = $this->runCli([
            'translate', '/tmp/opencode/dst-missing.srt', $this->tempOutput(),
            '--target-lang=de', '--api-key=mock-key', '--env-file=/tmp/opencode/dst-no.env',
        ]);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('not found', $result['stderr']);
    }

    public function testQuotaExhaustionFailsWithExitOne(): void
    {
        MockServer::setState(['behavior' => 'status_always', 'status' => 456, 'key' => 'mock-key']);
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('quota', $result['stderr']);
        self::assertFileDoesNotExist($output);
    }

    public function testUsageCommand(): void
    {
        $result = $this->runCli(['usage', '--json', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=/tmp/opencode/dst-no.env']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $json = json_decode($result['stdout'], true);
        self::assertTrue($json['ok']);
        self::assertSame(1234, $json['usage']['character_count']);
    }

    public function testLanguagesCommand(): void
    {
        $result = $this->runCli(['languages', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=/tmp/opencode/dst-no.env']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('DE', $result['stdout']);
        self::assertStringContainsString('Slovenian', $result['stdout']);
    }

    public function testProbeCommandReportsTheChosenSeparator(): void
    {
        $probeCache = dirname(__DIR__, 2) . '/var/probe-cache.json';
        @unlink($probeCache);

        $result = $this->runCli(['probe', '--targets=DE', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=/tmp/opencode/dst-no.env']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('chosen separator', $result['stdout']);
        self::assertFileExists($probeCache);
        @unlink($probeCache);
    }

    public function testTranslateUsesProbedSeparatorWhenNoneIsGiven(): void
    {
        $probeCache = dirname(__DIR__, 2) . '/var/probe-cache.json';
        @unlink($probeCache);
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--separator=']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertFileExists($output);
        unlink($output);
        @unlink($probeCache);
    }

    public function testHelpExitsZero(): void
    {
        $result = $this->runCli(['help']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Usage:', $result['stdout']);
    }

    public function testUnknownCommandIsAUsageError(): void
    {
        $result = $this->runCli(['frobnicate']);

        self::assertSame(2, $result['exit']);
    }

    public function testEnvFileProvidesTheApiKey(): void
    {
        $envFile = '/tmp/opencode/dst-test.env';
        file_put_contents($envFile, 'DEEPL_API_KEY=mock-key' . "\n" . 'DEEPL_HOST=' . MockServer::url() . "\n");
        $output = $this->tempOutput();

        $result = $this->runCli([
            'translate', $this->fixture('basic.srt'), $output,
            '--target-lang=de', '--separator=¶', '--env-file=' . $envFile,
        ]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertFileExists($output);
        unlink($output);
        unlink($envFile);
    }
}
