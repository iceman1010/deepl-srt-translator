<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Legacy;

use DeeplSrtTranslator\CaptionTranslator;
use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\DeeplQuotaExceededException;
use DeeplSrtTranslator\SeparatorProber;
use DeeplSrtTranslator\SubtitlesBridge;
use DeeplSrtTranslator\Tests\MockServer;
use PHPUnit\Framework\TestCase;

/**
 * Full-pipeline smoke tests on the 0.3.10 parser: the 1:1 cue-mapping
 * promise must hold on the legacy line exactly as it does on 1.x.
 */
final class CaptionTranslatorLegacyTest extends TestCase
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

        return new CaptionTranslator($client, new SeparatorProber($client, null));
    }

    private function fixture(string $name): string
    {
        return __DIR__ . '/../fixtures/' . $name;
    }

    public function testWholePipelineKeepsOneToOneTimings(): void
    {
        $input = $this->fixture('basic.srt');
        $output = tempnam(sys_get_temp_dir(), 'dst-legacy-tr-') . '.srt';

        $result = $this->translator()->translateFile($input, $output, 'DE', 'EN', ['separator' => '¶']);

        $data = $result->toArray();
        self::assertSame('joined', $data['mode']);
        self::assertSame(8, $data['cues_translated']);
        self::assertSame(0, $data['requests_fallback']);

        $bridge = new SubtitlesBridge();
        $inputCues = $bridge->load($input);
        $outputCues = $bridge->load($output);
        self::assertCount(count($inputCues), $outputCues);
        foreach ($inputCues as $i => $cue) {
            self::assertEqualsWithDelta($cue['start'], $outputCues[$i]['start'], 0.001);
            self::assertEqualsWithDelta($cue['end'], $outputCues[$i]['end'], 0.001);
        }
        self::assertStringStartsWith('»', $outputCues[0]['lines'][0]);
        unlink($output);
    }

    public function testSeparatorFallbackWorksOnLegacyParser(): void
    {
        MockServer::setState(['behavior' => 'drop_separator', 'separator' => '¶', 'key' => 'mock-key']);
        $output = tempnam(sys_get_temp_dir(), 'dst-legacy-tr-') . '.srt';

        $result = $this->translator()->translateFile($this->fixture('multiline.srt'), $output, 'DE', 'EN', ['separator' => '¶']);

        $data = $result->toArray();
        // parent joined + two half-joins fail, two floor multis translate
        self::assertSame(3, $data['requests_fallback']);
        self::assertSame(5, $data['cues_translated']);

        $cues = (new SubtitlesBridge())->load($output);
        self::assertCount(2, $cues[0]['lines']); // multi-line cue survived the fallback
        unlink($output);
    }

    public function testEmptyCuesAreCountedAndDropped(): void
    {
        $output = tempnam(sys_get_temp_dir(), 'dst-legacy-tr-') . '.srt';

        $result = $this->translator()->translateFile($this->fixture('empty-cues.srt'), $output, 'DE', 'EN', ['separator' => '¶']);

        $data = $result->toArray();
        self::assertSame(4, $data['cues_total']);   // 0.3.10 keeps the whitespace cue
        self::assertSame(1, $data['cues_dropped_empty']);
        self::assertSame(3, $data['cues_translated']);

        self::assertCount(3, (new SubtitlesBridge())->load($output));
        unlink($output);
    }

    public function testQuotaExceededStillAborts(): void
    {
        MockServer::setState(['behavior' => 'status_always', 'status' => 456, 'key' => 'mock-key']);
        $output = tempnam(sys_get_temp_dir(), 'dst-legacy-tr-') . '.srt';

        $this->expectException(DeeplQuotaExceededException::class);
        try {
            $this->translator()->translateFile($this->fixture('basic.srt'), $output, 'DE', 'EN', ['separator' => '¶']);
        } finally {
            @unlink($output);
        }
    }
}
