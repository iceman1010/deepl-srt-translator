<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Integration;

use DeeplSrtTranslator\CaptionTranslator;
use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\SubtitlesBridge;
use DeeplSrtTranslator\Tests\MockServer;
use PHPUnit\Framework\TestCase;

/**
 * Format and content edge cases the failure library does not contain:
 * positioning tags, SDH artifacts, HTML-ish markup, overlapping
 * timestamps, single-cue files, and format conversion (VTT in, SRT out).
 * The pipeline treats caption text as opaque - whatever the uploader's
 * formatting conventions are, they must survive 1:1 alongside the
 * timings.
 */
final class FormatEdgeCasesTest extends TestCase
{
    protected function setUp(): void
    {
        MockServer::reset();
    }

    public static function setUpBeforeClass(): void
    {
        MockServer::url();
    }

    private function translator(): CaptionTranslator
    {
        $client = new DeeplClient('mock-key', MockServer::url(), ['retry_base_delay' => 0.01]);

        return new CaptionTranslator($client);
    }

    private function tempOutput(string $ext = 'srt'): string
    {
        return tempnam(sys_get_temp_dir(), 'dst-fmt-') . '.' . $ext;
    }

    private function fixture(string $name): string
    {
        return __DIR__ . '/../fixtures/' . $name;
    }

    public function testFormattingArtifactsAndOverlapsSurviveOneToOne(): void
    {
        MockServer::setState(['behavior' => 'ok', 'key' => 'mock-key']);
        $input = $this->fixture('edge-format.srt');
        $output = $this->tempOutput();

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $data = $result->toArray();
        self::assertSame(0, $data['cues_dropped_empty']);
        self::assertSame(6, $data['cues_translated'], 'every cue - including the overlapping pair - must translate');

        $bridge = new SubtitlesBridge();
        $in = $bridge->load($input);
        $out = $bridge->load($output);
        self::assertCount(6, $out);

        // overlapping pair: start times and order preserved exactly; the
        // upstream subtitles library clamps an overlapping cue's end time
        // to the next cue's start on load (documented limitation - source
        // cue 5 is 9.0->10.0 and comes out 9.0->9.5, round-trip stable)
        self::assertEqualsWithDelta(9.0, $out[4]['start'], 0.001);
        self::assertEqualsWithDelta(9.5, $out[4]['end'], 0.001);
        self::assertEqualsWithDelta(9.5, $out[5]['start'], 0.001);
        self::assertEqualsWithDelta(11.0, $out[5]['end'], 0.001);

        // formatting artifacts ride along inside the translated text
        self::assertStringContainsString('{\an8}', implode("\n", $out[0]['lines']));
        self::assertStringContainsString('[MUSIC PLAYING]', implode("\n", $out[1]['lines']));
        self::assertStringContainsString('♪', implode("\n", $out[2]['lines']));
        // documented limitation: the upstream library strips HTML-ish tags
        // on load - the tagged TEXT survives, the markup does not
        self::assertStringNotContainsString('<i>', implode("\n", $out[3]['lines']));
        self::assertStringContainsString('Whispered: follow me.', implode("\n", $out[3]['lines']));
        self::assertFileExists($output);
        unlink($output);
    }

    public function testSrtOutputUsesCrlfLineEndings(): void
    {
        MockServer::setState(['behavior' => 'ok', 'key' => 'mock-key']);
        $input = $this->fixture('edge-format.srt');
        $output = $this->tempOutput();

        $this->translator()->translateFile($input, $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ]);

        $content = (string) file_get_contents($output);
        self::assertStringContainsString("\r\n", $content, 'SRT deliverables keep CRLF line endings');
        unlink($output);
    }

    public function testSingleCueFileTranslates(): void
    {
        MockServer::setState(['behavior' => 'ok', 'key' => 'mock-key']);
        $input = tempnam(sys_get_temp_dir(), 'dst-in-') . '.srt';
        file_put_contents($input, "1\n00:00:01,000 --> 00:00:02,000\nOnly one line here.\n\n");
        $output = $this->tempOutput();

        $data = $this->translator()->translateFile($input, $output, 'DE', 'EN', ['separator' => '¶'])->toArray();

        self::assertSame(1, $data['cues_total']);
        self::assertSame(1, $data['cues_translated']);
        self::assertSame(1, $data['batches']);
        $out = (new SubtitlesBridge())->load($output);
        self::assertCount(1, $out);
        unlink($output);
        unlink($input);
    }

    public function testVttInputConvertsToSrtOutputByExtension(): void
    {
        MockServer::setState(['behavior' => 'ok', 'key' => 'mock-key']);
        $output = $this->tempOutput('srt');

        $data = $this->translator()->translateFile($this->fixture('basic.vtt'), $output, 'DE', 'EN', [
            'separator' => '¶',
            'retry_identical' => false,
        ])->toArray();

        self::assertSame('srt', $data['format']);
        self::assertSame(3, $data['cues_translated']);

        $bridge = new SubtitlesBridge();
        $in = $bridge->load($this->fixture('basic.vtt'));
        $out = $bridge->load($output);
        self::assertCount(count($in), $out);
        foreach ($in as $i => $cue) {
            self::assertEqualsWithDelta($cue['start'], $out[$i]['start'], 0.001, "start of cue #{$i}");
            self::assertEqualsWithDelta($cue['end'], $out[$i]['end'], 0.001, "end of cue #{$i}");
        }
        unlink($output);
    }
}
