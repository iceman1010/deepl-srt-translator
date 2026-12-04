<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Unit;

use DeeplSrtTranslator\SubtitlesBridge;
use PHPUnit\Framework\TestCase;

/**
 * Bridge tests against the package version installed in the ROOT vendor
 * tree (mantas-done/subtitles 1.x). The same file layout is exercised
 * against 0.3.10 by tests/Legacy (run via `composer test-legacy`).
 */
final class SubtitlesBridgeTest extends TestCase
{
    private SubtitlesBridge $bridge;

    protected function setUp(): void
    {
        $this->bridge = new SubtitlesBridge();
    }

    public function testDetectsInstalledLibraryVersion(): void
    {
        // the root fixture installs 1.x; the legacy suite overrides this expectation
        self::assertSame('1.x', SubtitlesBridge::libraryVersion());
        self::assertFalse(SubtitlesBridge::isLegacy());
    }

    public function testLoadsSrtIntoInternalFormat(): void
    {
        $cues = $this->bridge->load(__DIR__ . '/../fixtures/basic.srt');

        self::assertCount(8, $cues);
        self::assertArrayHasKey('start', $cues[0]);
        self::assertArrayHasKey('end', $cues[0]);
        self::assertArrayHasKey('lines', $cues[0]);
        self::assertSame(1.0, $cues[0]['start']);
        self::assertSame(3.5, $cues[0]['end']);
        self::assertSame(['Where are the keys?'], $cues[0]['lines']);
        self::assertSame(['I thought you said', 'the meeting was tomorrow.'], $cues[1]['lines']);
    }

    public function testSrtRoundTripKeepsCueCountAndTimings(): void
    {
        $input = __DIR__ . '/../fixtures/basic.srt';
        $output = tempnam(sys_get_temp_dir(), 'bridge-out-') . '.srt';

        $cues = $this->bridge->load($input);
        foreach ($cues as $i => $cue) {
            $cues[$i]['lines'] = array_map(static fn (string $line): string => '»' . $line . '«', $cue['lines']);
        }
        $this->bridge->save($cues, $output);

        $reloaded = $this->bridge->load($output);
        self::assertCount(count($cues), $reloaded);
        foreach ($cues as $i => $cue) {
            self::assertEqualsWithDelta($cue['start'], $reloaded[$i]['start'], 0.001, "start of cue {$i}");
            self::assertEqualsWithDelta($cue['end'], $reloaded[$i]['end'], 0.001, "end of cue {$i}");
        }
        unlink($output);
    }

    public function testLoadsVtt(): void
    {
        $cues = $this->bridge->load(__DIR__ . '/../fixtures/basic.vtt');

        self::assertCount(3, $cues);
        self::assertSame(['Where are the keys?'], $cues[0]['lines']);
        self::assertSame(['I thought you said', 'the meeting was tomorrow.'], $cues[1]['lines']);
    }

    public function testLoadFromStringSniffsVttWithoutFormatHint(): void
    {
        $content = (string) file_get_contents(__DIR__ . '/../fixtures/basic.vtt');
        $cues = $this->bridge->loadFromString($content);

        self::assertCount(3, $cues);
    }

    public function testEmptyTextCuesAreDroppedWhenRendering(): void
    {
        $cues = $this->bridge->load(__DIR__ . '/../fixtures/empty-cues.srt');

        // 1.x already drops empty cues while loading; both versions agree on output
        $nonEmpty = array_values(array_filter($cues, static fn (array $cue): bool => $cue['lines'] !== []));
        self::assertCount(3, $nonEmpty);

        $output = tempnam(sys_get_temp_dir(), 'bridge-empty-') . '.srt';
        $this->bridge->save($nonEmpty, $output);
        $reloaded = $this->bridge->load($output);
        self::assertCount(3, $reloaded);
        unlink($output);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(\DeeplSrtTranslator\SubtitleParseException::class);
        $this->expectExceptionMessage('not found');
        $this->bridge->load(__DIR__ . '/../fixtures/does-not-exist.srt');
    }

    public function testEmptyContentThrows(): void
    {
        $this->expectException(\DeeplSrtTranslator\SubtitleParseException::class);
        $this->bridge->loadFromString("   \n\n  ");
    }

    public function testPlainTextContentIsToleratedAsTxtCues(): void
    {
        // 1.x content sniffing falls back to the plaintext converter: a
        // non-subtitle text file does not crash the run, it becomes one
        // caption per line. Documented behavior, not a bug.
        $cues = $this->bridge->loadFromString('just a plain line of text');

        self::assertCount(1, $cues);
        self::assertSame(['just a plain line of text'], $cues[0]['lines']);
    }

    public function testAttributedMarkupTagsAreStrippedBeforeParsing(): void
    {
        // live regression (uk->es #042, 2026-12-04): the reader library
        // only partially strips attributed tags - '<font ' was consumed
        // but 'color=#00FF00>' leaked into payloads, the engine copied the
        // garbage into translated captions, and the '#' remnants corrupted
        // ### separator joins at every batch size. Stripping happens
        // BEFORE the library parses.
        $content = "1\n00:00:01,000 --> 00:00:02,000\n<font color=#00FF00><b>Unclosed attributed tag here\n\n"
            . "2\n00:00:02,000 --> 00:00:03,000\n<font color=#80FF80>Closed tag</font>\n\n"
            . "3\n00:00:03,000 --> 00:00:04,000\nplain text, keeps 'a < b' intact\n";
        $cues = $this->bridge->loadFromString($content, 'srt');

        self::assertCount(3, $cues);
        self::assertSame(['Unclosed attributed tag here'], $cues[0]['lines']);
        self::assertSame(['Closed tag'], $cues[1]['lines']);
        self::assertSame(["plain text, keeps 'a < b' intact"], $cues[2]['lines']);
    }
}
