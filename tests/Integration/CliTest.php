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
    private string $probeCache;
    private string $usageLog;

    protected function setUp(): void
    {
        MockServer::reset();
        $this->bin = dirname(__DIR__, 2) . '/bin/deepl-srt-translate';
        // CLI subprocess runs must never touch the project's real var/ state
        // (probe cache, usage journal) - quarantine both per test. Scratch
        // lives in the git-ignored var/tmp/ inside the project, never in
        // agent-specific or machine-specific paths.
        $this->probeCache = tempnam($this->scratchDir(), 'dst-cli-cache-');
        $this->usageLog = tempnam($this->scratchDir(), 'dst-cli-journal-');
        @unlink($this->probeCache);
        @unlink($this->usageLog);
    }

    protected function tearDown(): void
    {
        @unlink($this->probeCache);
        @unlink($this->usageLog);
        // sweep any scratch files this test left behind (var/tmp is
        // git-ignored, but a tidy test cleans up after itself)
        foreach (glob($this->scratchDir() . '/dst-cli-*') ?: [] as $file) {
            @unlink((string) $file);
        }
    }

    public static function setUpBeforeClass(): void
    {
        MockServer::url();
    }

    private function tempOutput(string $ext = 'srt'): string
    {
        return tempnam($this->scratchDir(), 'dst-cli-out-') . '.' . $ext;
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runCli(array $args, bool $journal = true): array
    {
        // DEEPL_USAGE_LOG is the opt-in trigger for the journal - pass it
        // explicitly to exercise journaling (the CLI default is off)
        $command = 'env -u DEEPL_API_KEY -u DEEPL_HOST'
            . ' DEEPL_PROBE_CACHE=' . escapeshellarg($this->probeCache)
            . ($journal ? ' DEEPL_USAGE_LOG=' . escapeshellarg($this->usageLog) : '')
            . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->bin);
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }

        // per-run temp file for stderr capture - a hardcoded scratch path
        // broke CI (the shell then failed the whole command with exit 2 and
        // empty stdout before the CLI even started)
        $stderrFile = tempnam($this->scratchDir(), 'dst-cli-err-');
        $stdout = $stderr = '';
        exec($command . ' 2>' . escapeshellarg((string) $stderrFile), $outputLines, $exitCode);
        $stdout = implode("\n", $outputLines);
        $stderr = (string) file_get_contents((string) $stderrFile);
        @unlink((string) $stderrFile);

        return ['exit' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Git-ignored scratch directory inside the project (var/tmp). Test
     * scratch must never live in machine- or agent-specific absolute paths.
     */
    private function scratchDir(): string
    {
        $dir = dirname(__DIR__, 2) . '/var/tmp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    /**
     * Scratch path inside the project (need not exist; the directory is
     * created on demand).
     */
    private function scratch(string $name): string
    {
        return $this->scratchDir() . '/' . $name;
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
            '--env-file=' . $this->scratch('no.env'),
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

    public function testModelTypeOptionReachesTheApiRequest(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--model-type=quality_optimized']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('quality_optimized', MockServer::state()['last_request']['body']['model_type'] ?? null);
        unlink($output);
    }

    public function testInvalidModelTypeIsRejectedBeforeAnyApiCall(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--model-type=best']);

        self::assertSame(2, $result['exit']); // EXIT_USAGE
        self::assertStringContainsString('invalid --model-type', $result['stderr']);
        self::assertSame(0, MockServer::state()['counters']['translate_hits'] ?? 0);
    }

    public function testBareEnglishTargetDefaultsToEnUs(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--target-lang=en']);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('EN-US', MockServer::state()['last_request']['body']['target_lang']);

        // the explicit --target-variant-en override still wins
        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--target-lang=en', '--target-variant-en=EN-GB']);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('EN-GB', MockServer::state()['last_request']['body']['target_lang']);
        unlink($output);
    }

    public function testLanguageNamesAreAcceptedAsTargetLang(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--target-lang=German']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('DE', MockServer::state()['last_request']['body']['target_lang']);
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
            '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=' . $this->scratch('no.env'),
        ]);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('--target-lang', $result['stderr']);
    }

    public function testMissingApiKeyIsAConfigError(): void
    {
        $output = $this->tempOutput();

        $result = $this->runCli([
            'translate', $this->fixture('basic.srt'), $output,
            '--target-lang=de', '--env-file=' . $this->scratch('no.env'),
        ]);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('DEEPL_API_KEY', $result['stderr']);
    }

    public function testUnsupportedTargetLangIsAUsageError(): void
    {
        $output = $this->tempOutput();

        $result = $this->runCli([
            'translate', $this->fixture('basic.srt'), $output,
            '--target-lang=xx', '--api-key=mock-key', '--env-file=' . $this->scratch('no.env'),
        ]);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('unsupported target language', $result['stderr']);
    }

    public function testInputFileNotFoundIsAUsageError(): void
    {
        $result = $this->runCli([
            'translate', $this->scratch('missing.srt'), $this->tempOutput(),
            '--target-lang=de', '--api-key=mock-key', '--env-file=' . $this->scratch('no.env'),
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
        $result = $this->runCli(['usage', '--json', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=' . $this->scratch('no.env')]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $json = json_decode($result['stdout'], true);
        self::assertTrue($json['ok']);
        self::assertSame(1234, $json['usage']['character_count']);
    }

    public function testUsageAccountPrintsRawEndpointResponse(): void
    {
        $result = $this->runCli(['usage', '--account', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=' . $this->scratch('no.env')]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        // exactly the /v2/usage response, nothing else - no envelope, no
        // journal summary, no human-readable decoration
        $decoded = json_decode($result['stdout'], true);
        self::assertIsArray($decoded);
        self::assertSame(['character_count' => 1234, 'character_limit' => 500000], $decoded);
    }

    public function testLanguagesCommand(): void
    {
        $result = $this->runCli(['languages', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=' . $this->scratch('no.env')]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('DE', $result['stdout']);
        self::assertStringContainsString('Slovenian', $result['stdout']);
        // the real /v3/languages response uses the 'lang' key - the table
        // must show codes, not '?'
        self::assertStringNotContainsString('  ?', $result['stdout']);
    }

    public function testLanguagesCodesFlagPrintsOnlyCodes(): void
    {
        $result = $this->runCli(['languages', '--codes', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=' . $this->scratch('no.env')]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame(['DE', 'EN-GB', 'EN-US', 'SL', 'FR'], explode("\n", rtrim($result['stdout'], "\n")));
    }

    public function testProbeCommandReportsTheChosenSeparator(): void
    {
        $result = $this->runCli(['probe', '--targets=DE', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=' . $this->scratch('no.env')]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('chosen separator', $result['stdout']);
        self::assertFileExists($this->probeCache);
    }

    public function testCliRunsKeepProjectStateQuarantined(): void
    {
        // probe runs must never leak into the project's real journal or cache
        $projectCache = dirname(__DIR__, 2) . '/var/probe-cache.json';
        $projectJournal = dirname(__DIR__, 2) . '/var/usage-log.jsonl';
        $cacheMtime = is_file($projectCache) ? filemtime($projectCache) : null;
        $journalSize = is_file($projectJournal) ? filesize($projectJournal) : null;

        $this->runCli(['probe', '--targets=DE', '--api-key=mock-key', '--host=' . MockServer::url(), '--env-file=' . $this->scratch('no.env')]);
        $this->runTranslate($this->fixture('basic.srt'), $this->tempOutput());

        clearstatcache(true, $projectCache);
        clearstatcache(true, $projectJournal);
        self::assertSame($cacheMtime, is_file($projectCache) ? filemtime($projectCache) : null);
        self::assertSame($journalSize, is_file($projectJournal) ? filesize($projectJournal) : null);
        // while the quarantined files did receive the traffic
        self::assertFileExists($this->probeCache);
        self::assertFileExists($this->usageLog);
    }

    public function testTranslateUsesProbedSeparatorWhenNoneIsGiven(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--separator=']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertFileExists($output);
        self::assertFileExists($this->probeCache);
        unlink($output);
    }

    public function testTranslateDoesNotJournalByDefault(): void
    {
        // neither --usage-log nor DEEPL_USAGE_LOG given: no journal file may
        // be created anywhere (scratch or the project's real var/ dir)
        $projectJournal = dirname(__DIR__, 2) . '/var/usage-log.jsonl';
        $journalSize = is_file($projectJournal) ? filesize($projectJournal) : null;
        $output = $this->tempOutput();

        $result = $this->runCli([
            'translate', $this->fixture('basic.srt'), $output,
            '--target-lang=de',
            '--separator=¶',
            '--api-key=mock-key',
            '--host=' . MockServer::url(),
            '--env-file=' . $this->scratch('no.env'),
        ], journal: false);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertFileDoesNotExist($this->usageLog);
        clearstatcache(true, $projectJournal);
        self::assertSame($journalSize, is_file($projectJournal) ? filesize($projectJournal) : null);
        unlink($output);
    }

    public function testTranslateWithUsageLogJournalsBilledRequests(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertFileExists($this->usageLog);
        $lines = file($this->usageLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertNotFalse($lines);
        // request 1: the joined batch; request 2: the identical-caption retry
        // round (the mock only marks the first/last joined segment, so the
        // 6 middle captions come back identical and are retried as text[])
        self::assertCount(2, $lines);
        $first = json_decode((string) $lines[0], true);
        $second = json_decode((string) $lines[1], true);
        self::assertSame(1, $first['texts']);
        self::assertSame('DE', $first['target']);
        self::assertSame(6, $second['texts']);
        unlink($output);
    }

    public function testUnsupportedSourceLanguageWarnsAndFallsBackToAuto(): void
    {
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['--source-lang=sr', '--target-lang=sl']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringContainsString('unsupported source language "sr"', $result['stderr']);
        self::assertStringContainsString('auto-detection', $result['stderr']);
        self::assertFileExists($output);
        unlink($output);
    }

    public function testHelpExitsZero(): void
    {
        $result = $this->runCli(['help']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Usage:', $result['stdout']);
    }

    public function testShortFlagsBehaveLikeTheirLongForms(): void
    {
        // space form (-t de) and equals form (-t=de) must both work, and
        // bool aliases (-j) must be recognized like their long forms
        MockServer::setState(['behavior' => 'ok', 'key' => 'mock-key']);
        $output = $this->tempOutput();

        $result = $this->runTranslate($this->fixture('basic.srt'), $output, ['-t', 'de', '-j']);
        self::assertSame(0, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true)['result'] ?? null;
        self::assertNotNull($payload, 'short -t/-j must produce the JSON summary');
        unlink($output);

        $output2 = $this->tempOutput();
        $result2 = $this->runTranslate($this->fixture('basic.srt'), $output2, ['-t=de']);
        self::assertSame(0, $result2['exit'], $result2['stderr']);
        self::assertFileExists($output2);
        unlink($output2);
    }

    public function testShortVersionFlag(): void
    {
        $result = $this->runCli(['-v']);

        self::assertSame(0, $result['exit']);
        // bare version number only, no name and no "v" prefix - so scripts
        // can compare it directly against release tags
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $result['stdout']);
    }

    public function testUnknownCommandIsAUsageError(): void
    {
        $result = $this->runCli(['frobnicate']);

        self::assertSame(2, $result['exit']);
    }

    public function testEnvFileProvidesTheApiKey(): void
    {
        $envFile = $this->scratch('test.env');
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
