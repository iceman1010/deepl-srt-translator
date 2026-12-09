<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Integration;

use DeeplSrtTranslator\BatchPlanner;
use DeeplSrtTranslator\CaptionTranslator;
use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\DeeplQuotaExceededException;
use DeeplSrtTranslator\SeparatorProber;
use DeeplSrtTranslator\SubtitlesBridge;
use DeeplSrtTranslator\TranslationResult;
use DeeplSrtTranslator\Tests\MockServer;
use PHPUnit\Framework\TestCase;

/**
 * Whole-pipeline tests: real SRT/VTT fixtures, mock DeepL server, real
 * files written. Verifies the core promise - 1:1 cue mapping with
 * timings that DeepL never saw.
 */
final class CaptionTranslatorTest extends TestCase
{
    protected function setUp(): void
    {
        MockServer::reset();
    }

    public static function setUpBeforeClass(): void
    {
        MockServer::url();
    }

    private function translator(?string $cacheFile = null): CaptionTranslator
    {
        $client = new DeeplClient('mock-key', MockServer::url(), ['retry_base_delay' => 0.01]);

        return new CaptionTranslator($client, new SeparatorProber($client, $cacheFile));
    }

    private function tempOutput(string $ext = 'srt'): string
    {
        return tempnam(sys_get_temp_dir(), 'dst-out-') . '.' . $ext;
    }

    private function fixture(string $name): string
    {
        return __DIR__ . '/../fixtures/' . $name;
    }

    public function testJoinedModeTranslatesEveryCueWithIdenticalTimings(): void
    {
        $input = $this->fixture('basic.srt');
        $output = $this->tempOutput();
        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            // the mock only marks the first/last cue of a joined batch, so
            // middle cues translate "identically" - retry behavior is
            // covered separately by testEchoedTranslationTriggersFallback
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        self::assertSame('joined', $data['mode']);
        self::assertSame(8, $data['cues_translated']);
        self::assertSame(8, $data['cues_total']);
        self::assertSame(1, $data['batches']);
        self::assertSame(1, $data['requests']);
        self::assertSame(0, $data['requests_fallback']);
        self::assertGreaterThan(0, $data['billed_characters']);
        self::assertFileExists($output);

        // the promise: timings are 1:1 with the input
        $bridge = new SubtitlesBridge();
        $inputCues = $bridge->load($input);
        $outputCues = $bridge->load($output);
        self::assertCount(count($inputCues), $outputCues);
        foreach ($inputCues as $i => $cue) {
            self::assertEqualsWithDelta($cue['start'], $outputCues[$i]['start'], 0.001, "start of cue #{$i}");
            self::assertEqualsWithDelta($cue['end'], $outputCues[$i]['end'], 0.001, "end of cue #{$i}");
        }

        // and the text actually went through the (mock) engine
        self::assertStringStartsWith('»', $outputCues[0]['lines'][0]);
        unlink($output);
    }

    public function testTranslateToStringReturnsContentWithoutWritingAFile(): void
    {
        $input = $this->fixture('basic.srt');
        $options = ['separator' => '¶', 'retry_identical' => false];

        // reference output: the same translation via translateFile()
        $output = $this->tempOutput();
        $this->translator()->translateFile($input, $output, 'DE', 'EN', $options);
        $fileContent = (string) file_get_contents($output);
        unlink($output);

        $sentDir = sys_get_temp_dir();
        $before = scandir($sentDir) ?: [];

        $resultRef = null;
        $content = $this->translator()->translateToString($input, 'DE', 'EN', $options, $resultRef);

        // the content is exactly what translateFile() would have written
        self::assertNotSame('', $content);
        self::assertSame($fileContent, $content);

        // and nothing landed on disk
        $after = scandir($sentDir) ?: [];
        self::assertSame($before, $after);

        // the optional by-reference TranslationResult carries the same
        // stats translateFile() returns
        self::assertInstanceOf(TranslationResult::class, $resultRef);
        self::assertSame(8, $resultRef->cues_translated);
        self::assertSame(8, $resultRef->cues_total);
        self::assertGreaterThan(0, $resultRef->billed_characters);
        self::assertSame('joined', $resultRef->mode);
    }

    public function testSourceLanguageAutoEqualsNull(): void
    {
        $input = $this->fixture('basic.srt');
        $options = ['separator' => '¶', 'retry_identical' => false];

        $withNull = $this->translator()->translateToString($input, 'DE', null, $options);
        self::assertNotSame('', $withNull);

        // 'auto' (any case) must behave exactly like null: auto-detection
        self::assertSame($withNull, $this->translator()->translateToString($input, 'DE', 'auto', $options));
        self::assertSame($withNull, $this->translator()->translateToString($input, 'DE', 'AUTO', $options));
    }

    public function testTranslateToStringFormatFollowsInputExtension(): void
    {
        $content = $this->translator()->translateToString($this->fixture('basic.vtt'), 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        self::assertStringStartsWith('WEBVTT', $content);
    }

    public function testOnlyCaptionTextIsEverSent(): void
    {
        $output = $this->tempOutput();
        $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'DE', 'EN', ['separator' => '¶']);

        $body = MockServer::state()['last_request']['body'];
        $sent = implode("\n", $body['text']);
        // timings and cue numbers must never appear in the request
        self::assertStringNotContainsString('-->', $sent);
        self::assertStringNotContainsString('00:00', $sent);
        self::assertStringNotContainsString("\n1\n", "\n" . $sent . "\n");
        unlink($output);
    }

    public function testJoinedBatchRecoversViaHalfSplitsWhenSeparatorIsLost(): void
    {
        MockServer::setState(['behavior' => 'drop_separator', 'separator' => '¶', 'key' => 'mock-key']);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'DE', 'EN', ['separator' => '¶']);

        $data = $result->toArray();
        // parent joined (fail) + two half-joins (fail) + two floor multis
        self::assertSame(3, $data['requests_fallback']);
        self::assertSame(5, $data['requests']);
        self::assertSame(8, $data['cues_translated']);
        self::assertStringContainsString('reducing joined batches to 2000 chars/40 cues', implode("\n", $data['warnings']));
        unlink($output);
    }

    public function testJoinedBatchFallsBackWhenSegmentIsLetterless(): void
    {
        // separator count stays correct but the boundary is misplaced
        // (letterless first segment) - must be treated as corruption
        MockServer::setState(['behavior' => 'shift_separator', 'separator' => '¶', 'key' => 'mock-key']);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        self::assertSame(3, $data['requests_fallback']);
        self::assertSame(5, $data['requests']);
        self::assertSame(8, $data['cues_translated']);
        unlink($output);
    }

    public function testLetterlessSourceCuesDoNotTriggerFallback(): void
    {
        // music-note captions translate to letterless segments legitimately;
        // live proxy forensics (#127, 2026-12-04) showed the old blanket
        // letterless rejection burned recovery requests on perfect batches
        $cues = [];
        foreach (range(1, 8) as $i) {
            $lines = [$i === 4 ? '♪ ♪ ♪' : "Synthetic caption number {$i}."];
            $cues[] = ['start' => (float) $i, 'end' => (float) $i + 1, 'lines' => $lines];
        }
        $input = $this->tempOutput();
        $output = $this->tempOutput();
        (new SubtitlesBridge())->save($cues, $input);

        MockServer::setState(['behavior' => 'ok', 'key' => 'mock-key']);
        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        self::assertSame(1, $data['batches']);
        self::assertSame(0, $data['requests_fallback']);
        self::assertSame(1, $data['requests']);
        self::assertSame(8, $data['cues_translated']);
        unlink($output);
        unlink($input);
    }

    public function testStickyMultiAfterTwoConsecutiveJoinedFailures(): void
    {
        // 250 cues of ~30 chars -> 4 joined chunks of 80 under the default
        // 80-cue cap (the 4000-char budget would allow more); every joined
        // attempt loses its first separator, so after two consecutive failed
        // batches the remaining chunks go multi directly (no third doomed
        // attempt). Sticky chunks are re-planned through multi's 50-text
        // request cap.
        MockServer::setState(['behavior' => 'drop_separator', 'separator' => '¶', 'key' => 'mock-key']);
        $input = $this->writeCueFile(250);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        // adaptive: b1 (80 cues) fails -> budget halves to 2000/40; b2 (40)
        // fails too -> sticky multi for the remaining 130 cues
        self::assertSame(6, $data['batches']);
        self::assertSame(250, $data['cues_translated']);
        // b1 + b2: 7 joined failures each; batches 3-6 skip joined entirely
        self::assertSame(14, $data['requests_fallback']);
        // b1: 7 joined + 4 multi (quarters of 20), b2: 7 joined + 4 multi
        // (quarters of 10), then sticky multi re-plan: 40+40+40+10
        self::assertSame(26, $data['requests']);
        self::assertStringContainsString('joined mode failed twice in a row', implode("\n", $data['warnings']));
        unlink($output);
        unlink($input);
    }

    public function testSourceContentBansCollidingSeparatorCandidate(): void
    {
        // a literal '#' in caption text (hashtag dialogue) - live forensics
        // (uk->es #042, 2026-12-04) showed '#' remnants in the payload
        // corrupting ### joins at EVERY batch size. The candidate must be
        // excluded before any billing, and the next candidate certified.
        $cache = tempnam(sys_get_temp_dir(), 'dst-probe-');
        $cues = [];
        foreach (range(1, 8) as $i) {
            $text = $i === 3 ? 'Follow the stream #cannabisnews today.' : "Synthetic caption number {$i}.";
            $cues[] = ['start' => (float) $i, 'end' => (float) $i + 1, 'lines' => [$text]];
        }
        $input = $this->tempOutput();
        $output = $this->tempOutput();
        (new SubtitlesBridge())->save($cues, $input);

        MockServer::setState(['behavior' => 'ok', 'key' => 'mock-key']);
        $result = $this->translator($cache)->translateFile($input, $output, 'DE', 'EN', ['retry_identical' => false]);

        $data = $result->toArray();
        self::assertSame('"§"', $data['separator']); // ### banned by content, § certified next
        $warnings = implode("\n", $data['warnings']);
        self::assertStringContainsString('excluding separator candidate(s)', $warnings);
        self::assertSame(1, $data['batches']);
        self::assertSame(0, $data['requests_fallback']);
        unlink($output);
        unlink($input);
        unlink($cache);
    }

    public function testProbedNewlineSurvivorFallsToMultiMode(): void
    {
        // newline is the probe's last-resort candidate: its join flattens
        // cue-internal line structure and engines inflate CJK newline
        // counts at volume. When newline is the ONLY survivor the file
        // goes straight to multi instead of paying for doomed joined
        // batches (live it->ja: newline "won", 3 joined batches failed,
        // then sticky multi anyway).
        $cache = tempnam(sys_get_temp_dir(), 'dst-probe-');
        MockServer::setState(['behavior' => 'drop_separator', 'drop_any' => true, 'skip_multiline' => true, 'key' => 'mock-key']);
        $output = $this->tempOutput();

        $result = $this->translator($cache)->translateFile($this->fixture('basic.srt'), $output, 'DE', 'EN', ['retry_identical' => false]);

        $data = $result->toArray();
        self::assertSame('multi', $data['mode']);
        self::assertNull($data['separator']);
        self::assertSame(0, $data['requests_fallback']); // never attempted joined
        self::assertSame(8, $data['cues_translated']);
        self::assertStringContainsString('only survivor is newline', implode("\n", $data['warnings']));
        unlink($output);
        unlink($cache);
    }

    public function testScatteredJoinedFailuresSwitchRemainderToMulti(): void
    {
        // markers at cues 30, 170, 230: three joined batches fail with
        // clean batches in between, so the consecutive-failure trigger
        // never fires - the total-failure trigger (3 in one file) must
        // switch the remainder to multi mode instead of paying for a
        // fourth doomed joined attempt.
        MockServer::setState(['behavior' => 'drop_separator', 'separator' => '¶', 'pattern' => '/QZX/', 'key' => 'mock-key']);
        $cues = [];
        foreach (range(1, 250) as $i) {
            $text = in_array($i, [30, 170, 230], true)
                ? "QZX marker, cue {$i} wants translation"
                : "cue number {$i} wants translation";
            $cues[] = ['start' => (float) $i, 'end' => (float) $i + 1, 'lines' => [$text]];
        }
        $input = $this->tempOutput();
        $output = $this->tempOutput();
        (new SubtitlesBridge())->save($cues, $input);

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        // b1 (1-80) fails -> budget halves to 2000/40; b2-b3 pass; b4
        // (161-200) fails -> halves to 1000/20; b5 passes; b6 (221-240)
        // fails -> third total failure -> sticky multi for b7 (241-250)
        self::assertSame(7, $data['batches']);
        self::assertSame(250, $data['cues_translated']);
        // per failed batch: parent + 2 halves + failing quarter join(s),
        // each recovered chunk bottoms out in one multi request
        self::assertSame(9, $data['requests_fallback']);
        self::assertSame(22, $data['requests']);
        $warnings = implode("\n", $data['warnings']);
        self::assertStringContainsString('reducing joined batches to 2000 chars/40 cues', $warnings);
        self::assertStringContainsString('3 joined batches failed in this file', $warnings);
        self::assertStringNotContainsString('twice in a row', $warnings);
        unlink($output);
        unlink($input);
    }

    public function testFailedBatchRecoversViaJoinedHalvesWhenSmallBatchesSurvive(): void
    {
        // mimics the live engine: large joined batches lose separators,
        // half-sized ones survive. The failed batch must recover through
        // joined halves (context preserved), NOT fall to multi mode.
        MockServer::setState(['behavior' => 'drop_separator', 'separator' => '¶', 'min_chars' => 1500, 'key' => 'mock-key']);
        $input = $this->writeCueFile(90);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        self::assertSame(2, $data['batches']); // 80 + 10 under the 80-cue cap
        self::assertSame(90, $data['cues_translated']);
        self::assertSame(1, $data['requests_fallback']); // only the 80-cue parent failed
        // parent joined (fail) + 2 joined halves (pass) + chunk 2 joined (pass)
        self::assertSame(4, $data['requests']);
        $warnings = implode("\n", $data['warnings']);
        self::assertStringContainsString('reducing joined batches to 2000 chars/40 cues', $warnings);
        self::assertStringNotContainsString('multi mode', $warnings);
        unlink($output);
        unlink($input);
    }

    public function testAdaptiveBudgetKeepsJoinedModeWhenSmallBatchesSurvive(): void
    {
        // the hostile size (80-cue batches ~2500 chars) fails once, the
        // adaptive budget halves, and every smaller batch then passes
        // joined - context is preserved for the whole file without multi
        MockServer::setState(['behavior' => 'drop_separator', 'separator' => '¶', 'min_chars' => 1500, 'key' => 'mock-key']);
        $input = $this->writeCueFile(250);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        // b1 (80) at 4000/80, then remaining 170 cues in chunks of 40
        self::assertSame(6, $data['batches']);
        self::assertSame(250, $data['cues_translated']);
        self::assertSame(1, $data['requests_fallback']);
        self::assertSame(8, $data['requests']); // b1 joined + 2 halves + 5 later batches
        $warnings = implode("\n", $data['warnings']);
        self::assertStringContainsString('reducing joined batches to 2000 chars/40 cues', $warnings);
        self::assertStringNotContainsString('multi mode', $warnings);
        unlink($output);
        unlink($input);
    }

    public function testDeepRecoveryFallsToMultiWhenEveryJoinSizeFails(): void
    {
        // 10 cues -> halves (5+5) -> quarters (3+2, 3+2) at the depth cap:
        // every joined size fails, so multi must take over below the floor
        MockServer::setState(['behavior' => 'drop_separator', 'separator' => '¶', 'key' => 'mock-key']);
        $input = $this->writeCueFile(10);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        self::assertSame(1, $data['batches']);
        self::assertSame(10, $data['cues_translated']);
        // joined: parent + 2 halves + 4 quarters = 7 failures, then 4 multi
        self::assertSame(7, $data['requests_fallback']);
        self::assertSame(11, $data['requests']);
        unlink($output);
        unlink($input);
    }

    public function testUnsupportedSourceLanguageDegradesToAutoDetection(): void
    {
        // DeepL cannot accept Serbian as source_lang - the translator must
        // warn and proceed with auto-detection instead of refusing
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'SL', 'sr', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        self::assertStringContainsString('source language sr is not supported by DeepL', implode("\n", $data['warnings']));
        self::assertNull($data['source_language']);
        self::assertSame(8, $data['cues_translated']);
        unlink($output);
    }

    public function testScriptAnomalyIsRetriedContextFree(): void
    {
        // the en->nl #27 scenario: a caption translated mid-batch comes back
        // with Cyrillic contamination; the isolated (context-free) retry is
        // the verified clean path, and the gate must use it
        MockServer::setState([
            'behavior' => 'script_anomaly',
            'separator' => '¶',
            'anomaly_marker' => 'cue number 2 wants translation',
            'key' => 'mock-key',
        ]);
        $input = $this->writeCueFile(3);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
        ]);

        $data = $result->toArray();
        self::assertSame(2, $data['requests']); // joined batch + context-free retry
        self::assertSame(1, $data['script_anomalies_retried']);
        self::assertSame(0, $data['script_anomalies_remaining']);
        self::assertStringContainsString('contain scripts unexpected for DE - retrying them context-free', implode("\n", $data['warnings']));

        // the delivered caption is the clean retry - no Cyrillic left
        $outCues = (new SubtitlesBridge())->load($output);
        self::assertDoesNotMatchRegularExpression('/\p{Cyrillic}/u', implode("\n", $outCues[1]['lines']));
        unlink($output);
        unlink($input);
    }

    public function testScriptAnomalySurvivingRetryWarnsAndKeepsTranslation(): void
    {
        MockServer::setState([
            'behavior' => 'script_anomaly',
            'separator' => '¶',
            'anomaly_marker' => 'cue number 2 wants translation',
            'anomaly_always' => 1,
            'key' => 'mock-key',
        ]);
        $input = $this->writeCueFile(3);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
        ]);

        $data = $result->toArray();
        self::assertSame(1, $data['script_anomalies_remaining']);
        self::assertStringContainsString('cue #2: output still contains Cyrillic characters unexpected for DE', implode("\n", $data['warnings']));
        // honest delivery: the anomaly stays in the output but is reported
        $outCues = (new SubtitlesBridge())->load($output);
        self::assertMatchesRegularExpression('/\p{Cyrillic}/u', implode("\n", $outCues[1]['lines']));
        unlink($output);
        unlink($input);
    }

    public function testScriptAnomalyGateCanBeDisabled(): void
    {
        MockServer::setState([
            'behavior' => 'script_anomaly',
            'separator' => '¶',
            'anomaly_marker' => 'cue number 2 wants translation',
            'key' => 'mock-key',
        ]);
        $input = $this->writeCueFile(3);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_script_anomaly' => false,
        ]);

        $data = $result->toArray();
        self::assertSame(1, $data['requests']); // only the joined batch
        self::assertArrayNotHasKey('script_anomalies_retried', $data);
        unlink($output);
        unlink($input);
    }

    private function writeCueFile(int $count): string
    {
        $lines = [];
        for ($i = 1; $i <= $count; $i++) {
            $lines[] = (string) $i;
            $lines[] = sprintf(
                '%02d:%02d:%02d,%03d --> %02d:%02d:%02d,%03d',
                intdiv($i, 3600), intdiv($i, 60) % 60, $i % 60, 0,
                intdiv($i + 1, 3600), intdiv($i + 1, 60) % 60, ($i + 1) % 60, 0,
            );
            $lines[] = 'cue number ' . $i . ' wants translation';
            $lines[] = '';
        }

        $path = tempnam(sys_get_temp_dir(), 'dst-in-') . '.srt';
        file_put_contents($path, implode("\n", $lines));

        return $path;
    }

    public function testEchoedTranslationTriggersFallback(): void
    {
        MockServer::setState(['behavior' => 'echo', 'key' => 'mock-key']);
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'DE', 'EN', ['separator' => '¶']);

        $data = $result->toArray();
        // parent joined (echo) + 2 half-joins (echo) + 2 floor multis,
        // then the identical-retry round (echo again)
        self::assertSame(3, $data['requests_fallback']);
        self::assertSame(6, $data['requests']);
        self::assertSame(8, $data['cues_identical']);
        self::assertSame(8, $data['cues_translated']);
        unlink($output);
    }

    public function testMultiModeSendsCaptionArrayWithContext(): void
    {
        // 60 cues => two batches (50 + 10); the second batch must carry
        // the surrounding captions as context (unbilled, per the API)
        $cues = [];
        foreach (range(1, 60) as $i) {
            $cues[] = ['start' => (float) $i, 'end' => (float) $i + 1, 'lines' => ["Synthetic caption number {$i}."]];
        }
        $input = $this->tempOutput();
        $output = $this->tempOutput();
        (new SubtitlesBridge())->save($cues, $input);

        $this->translator()->translateFile($input, $output, 'DE', 'EN', ['mode' => 'multi']);

        $body = MockServer::state()['last_request']['body'];
        self::assertIsArray($body['text']);
        self::assertCount(10, $body['text']); // second batch
        self::assertSame('Synthetic caption number 51.', $body['text'][0]);
        self::assertNotSame('', $body['context']);
        self::assertStringContainsString('Synthetic caption number 49.', $body['context']);
        unlink($input);
        unlink($output);
    }

    public function testMultiModeSplitsIntoBatchesOf50(): void
    {
        // build a 120-cue synthetic file
        $cues = [];
        foreach (range(1, 120) as $i) {
            $cues[] = ['start' => (float) $i, 'end' => (float) $i + 1, 'lines' => ["Synthetic caption number {$i}."]];
        }
        $input = $this->tempOutput();
        $output = $this->tempOutput();
        (new SubtitlesBridge())->save($cues, $input);

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', ['mode' => 'multi']);

        $data = $result->toArray();
        self::assertSame(120, $data['cues_translated']);
        self::assertSame(3, $data['batches']);
        $lastBody = MockServer::state()['last_request']['body'];
        self::assertLessThanOrEqual(BatchPlanner::MAX_TEXTS_PER_REQUEST, count($lastBody['text']));
        unlink($input);
        unlink($output);
    }

    public function testEmptyCuesAreDroppedFromOutput(): void
    {
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($this->fixture('empty-cues.srt'), $output, 'DE', 'EN', ['separator' => '¶']);

        $data = $result->toArray();
        self::assertSame(3, $data['cues_translated']);
        $outputCues = (new SubtitlesBridge())->load($output);
        self::assertCount(3, $outputCues);
        self::assertStringStartsWith('»', $outputCues[0]['lines'][0]);
        self::assertStringEndsWith('text.', $outputCues[0]['lines'][0]);
        unlink($output);
    }

    public function testQuotaExceededAbortsTheRun(): void
    {
        MockServer::setState(['behavior' => 'status_always', 'status' => 456, 'key' => 'mock-key']);
        $output = $this->tempOutput();

        $this->expectException(DeeplQuotaExceededException::class);
        try {
            $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'DE', 'EN', ['separator' => '¶']);
        } finally {
            self::assertFileDoesNotExist($output);
            @unlink($output);
        }
    }

    public function testDryRunMakesNoRequestsAndWritesNoFile(): void
    {
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile(
            $this->fixture('basic.srt'),
            $output,
            'DE',
            'EN',
            ['separator' => '¶', 'dry_run' => true],
        );

        $data = $result->toArray();
        self::assertSame(0, $data['requests']);
        self::assertSame(8, $data['cues_total']);
        self::assertSame(8, $data['cues_translated']); // planned, not executed
        self::assertFileDoesNotExist($output);
    }

    public function testSameSourceAndTargetLanguageWarns(): void
    {
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'EN-GB', 'EN', ['separator' => '¶']);

        $warnings = implode("\n", $result->toArray()['warnings']);
        self::assertStringContainsString('are the same', $warnings);
        unlink($output);
    }

    public function testBareEnglishTargetMapsToEnUs(): void
    {
        $output = $this->tempOutput();

        $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'en', null, ['separator' => '¶']);

        // bare 'en' (any case) resolves to the US variant by default
        $body = MockServer::state()['last_request']['body'];
        self::assertSame('EN-US', $body['target_lang']);
        unlink($output);
    }

    public function testMultilineCuesKeepTheirLineStructure(): void
    {
        $output = $this->tempOutput();

        $this->translator()->translateFile($this->fixture('multiline.srt'), $output, 'DE', 'EN', ['separator' => '¶']);

        $cues = (new SubtitlesBridge())->load($output);
        self::assertCount(5, $cues);
        self::assertCount(2, $cues[0]['lines']);
        self::assertCount(2, $cues[1]['lines']);
        // the mock wraps the whole joined batch: the leading marker lands on
        // the first cue, the trailing one on the last
        self::assertSame('»I told you', $cues[0]['lines'][0]);
        self::assertSame('not to touch anything here.', $cues[0]['lines'][1]);
        self::assertSame('the whole manual first.«', $cues[4]['lines'][1]);
        unlink($output);
    }

    public function testVttInputTranslatesToSrtOutput(): void
    {
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($this->fixture('basic.vtt'), $output, 'DE', 'EN', ['separator' => '¶']);

        self::assertSame('srt', $result->toArray()['format']);
        $cues = (new SubtitlesBridge())->load($output);
        self::assertCount(3, $cues);
        unlink($output);
    }

    public function testExplicitSeparatorCollidingWithTextFallsBackToAnotherCandidate(): void
    {
        // craft a file that actually contains the separator character
        $cues = [
            ['start' => 1.0, 'end' => 2.0, 'lines' => ['Look at this ¶ symbol in the text.']],
            ['start' => 2.0, 'end' => 3.0, 'lines' => ['And a plain second cue.']],
        ];
        $input = $this->tempOutput();
        $output = $this->tempOutput();
        (new SubtitlesBridge())->save($cues, $input);

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', ['separator' => '¶']);

        $warnings = implode("\n", $result->toArray()['warnings']);
        self::assertStringContainsString('collides with caption text', $warnings);
        self::assertSame(2, $result->toArray()['cues_translated']);
        unlink($input);
        unlink($output);
    }

    public function testProbedSeparatorIsUsedAndCachedForTheRuntimeLanguage(): void
    {
        $cache = tempnam(sys_get_temp_dir(), 'dst-probe-');
        $output = $this->tempOutput();

        // no explicit separator: the runtime probe must run against DE (the
        // file's actual target language) and pick the first surviving candidate
        $result = $this->translator($cache)->translateFile($this->fixture('basic.srt'), $output, 'DE', 'EN');

        $data = $result->toArray();
        self::assertSame('joined', $data['mode']);
        self::assertSame('"###"', $data['separator']);
        self::assertStringContainsString('separator probe selected', implode("\n", $data['warnings']));
        self::assertFileExists($cache);
        unlink($output);
        unlink($cache);
    }

    public function testSourceCharactersAreCountedOnce(): void
    {
        $output = $this->tempOutput();
        $bridge = new SubtitlesBridge();
        $input = $this->fixture('basic.srt');

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', ['separator' => '¶']);

        $expected = 0;
        foreach ($bridge->load($input) as $cue) {
            $expected += mb_strlen(implode("\n", $cue['lines']));
        }
        self::assertSame($expected, $result->toArray()['source_characters']);
        unlink($output);
    }
}
