<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Legacy;

use DeeplSrtTranslator\SubtitlesBridge;
use PHPUnit\Framework\TestCase;

/**
 * The bridge against mantas-done/subtitles 0.3.10 (the legacy static-API
 * line). Runs in its own phpunit process with ONLY the 0.3.10 vendor tree
 * loaded - see tests/legacy-bootstrap.php.
 */
final class SubtitlesBridgeLegacyTest extends TestCase
{
    private SubtitlesBridge $bridge;

    protected function setUp(): void
    {
        $this->bridge = new SubtitlesBridge();
    }

    private function fixture(string $name): string
    {
        return __DIR__ . '/../fixtures/' . $name;
    }

    public function testLegacyVersionIsDetected(): void
    {
        self::assertSame('0.3.x', SubtitlesBridge::libraryVersion());
        self::assertTrue(SubtitlesBridge::isLegacy());
    }

    public function testLoadsSrtIntoTheSameInternalFormat(): void
    {
        $cues = $this->bridge->load($this->fixture('basic.srt'));

        self::assertCount(8, $cues);
        self::assertSame(1.0, $cues[0]['start']);
        self::assertSame(3.5, $cues[0]['end']);
        self::assertSame(['Where are the keys?'], $cues[0]['lines']);
        self::assertSame(['I thought you said', 'the meeting was tomorrow.'], $cues[1]['lines']);
    }

    public function testLoadsVttThroughTheExplicitFormatPath(): void
    {
        $cues = $this->bridge->load($this->fixture('basic.vtt'));

        self::assertCount(3, $cues);
        self::assertSame(['I thought you said', 'the meeting was tomorrow.'], $cues[1]['lines']);
    }

    public function testEmptyCuesSurviveParsingButAreDroppedOnRender(): void
    {
        // 0.3.10 keeps the whitespace-only cue at load time (unlike 1.x,
        // which drops it while parsing) - the bridge must normalize both
        // to the same output
        $cues = $this->bridge->load($this->fixture('empty-cues.srt'));
        self::assertCount(4, $cues);
        self::assertSame([], $cues[1]['lines']);

        $output = tempnam(sys_get_temp_dir(), 'dst-legacy-') . '.srt';
        $this->bridge->save($cues, $output);

        $rendered = $this->bridge->load($output);
        self::assertCount(3, $rendered);
        self::assertSame(['First caption with text.'], $rendered[0]['lines']);
        unlink($output);
    }

    public function testRoundTripPreservesTimingsOneToOne(): void
    {
        $input = $this->fixture('basic.srt');
        $output = tempnam(sys_get_temp_dir(), 'dst-legacy-') . '.srt';

        $cues = $this->bridge->load($input);
        foreach ($cues as $i => $cue) {
            $cues[$i]['lines'] = array_map(static fn (string $l): string => '«' . $l . '»', $cue['lines']);
        }
        $this->bridge->save($cues, $output);

        $reloaded = $this->bridge->load($output);
        self::assertCount(count($cues), $reloaded);
        foreach ($cues as $i => $cue) {
            self::assertEqualsWithDelta($cue['start'], $reloaded[$i]['start'], 0.001, "start of cue #{$i}");
            self::assertEqualsWithDelta($cue['end'], $reloaded[$i]['end'], 0.001, "end of cue #{$i}");
        }
        unlink($output);
    }

    public function testMissingFileThrowsSubtitleParseException(): void
    {
        $this->expectException(\DeeplSrtTranslator\SubtitleParseException::class);
        $this->bridge->load($this->fixture('does-not-exist.srt'));
    }
}
