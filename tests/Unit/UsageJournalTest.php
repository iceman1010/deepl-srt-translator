<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Unit;

use DeeplSrtTranslator\UsageJournal;
use PHPUnit\Framework\TestCase;

final class UsageJournalTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'dst-journal-');
        unlink($this->path); // record() must create it on demand
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testRecordAppendsOneJsonLinePerRequest(): void
    {
        $journal = new UsageJournal($this->path);
        $at = new \DateTimeImmutable('2026-12-04T10:00:00+00:00');
        $journal->record(120, 'ES', 'EN', 30, $at);
        $journal->record(45, 'JA', 'UK', 5, $at);

        $lines = file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertCount(2, $lines);
        $first = json_decode($lines[0], true);
        self::assertSame(['ts' => '2026-12-04T10:00:00+00:00', 'billed_characters' => 120, 'target' => 'ES', 'source' => 'EN', 'texts' => 30], $first);
    }

    public function testRecordCreatesMissingDirectory(): void
    {
        $path = sys_get_temp_dir() . '/dst-journal-dir-' . getmypid() . '/nested/usage-log.jsonl';
        try {
            $journal = new UsageJournal($path);
            $journal->record(10, 'DE', 'EN', 1);

            self::assertFileExists($path);
        } finally {
            @unlink($path);
            @rmdir(dirname($path));
            @rmdir(dirname($path, 2));
        }
    }

    public function testSummarizeBucketsPerDay(): void
    {
        file_put_contents($this->path, implode("\n", [
            '{"ts":"2026-12-03T22:00:00+00:00","billed_characters":100,"target":"ES","source":"EN","texts":3}',
            '{"ts":"2026-12-04T08:30:00+00:00","billed_characters":50,"target":"ES","source":"EN","texts":2}',
            '{"ts":"2026-12-04T09:00:00+00:00","billed_characters":25,"target":"JA","source":"UK","texts":1}',
            'garbage line',
            '',
        ]));

        $summary = UsageJournal::summarize($this->path);

        self::assertSame(['requests' => 3, 'characters' => 175], $summary['total']);
        self::assertSame(['requests' => 1, 'characters' => 100], $summary['days']['2026-12-03']);
        self::assertSame(['requests' => 2, 'characters' => 75], $summary['days']['2026-12-04']);
    }

    public function testSummarizeRespectsSinceFilter(): void
    {
        file_put_contents($this->path, implode("\n", [
            '{"ts":"2026-12-01T00:00:00+00:00","billed_characters":999,"target":"ES","source":"EN","texts":9}',
            '{"ts":"2026-12-04T00:00:00+00:00","billed_characters":10,"target":"ES","source":"EN","texts":1}',
        ]));

        $summary = UsageJournal::summarize($this->path, new \DateTimeImmutable('2026-12-02T00:00:00+00:00'));

        self::assertSame(['requests' => 1, 'characters' => 10], $summary['total']);
    }

    public function testSummarizeOfMissingFileIsEmpty(): void
    {
        $summary = UsageJournal::summarize(sys_get_temp_dir() . '/dst-journal-does-not-exist.jsonl');

        self::assertSame(['requests' => 0, 'characters' => 0], $summary['total']);
        self::assertSame([], $summary['days']);
    }
}
