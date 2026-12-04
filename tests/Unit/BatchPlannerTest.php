<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Unit;

use DeeplSrtTranslator\BatchPlanner;
use PHPUnit\Framework\TestCase;

final class BatchPlannerTest extends TestCase
{
    public function testMultiModeRespectsThe50TextCap(): void
    {
        $planner = new BatchPlanner();
        $texts = array_map(static fn (int $i): string => "caption number {$i}", range(1, 120));

        $chunks = $planner->planMulti($texts);

        self::assertCount(3, $chunks);
        self::assertCount(50, $chunks[0]);
        self::assertCount(50, $chunks[1]);
        self::assertCount(20, $chunks[2]);
        self::assertSame($texts, array_merge(...$chunks));
    }

    public function testMultiModeRespectsTheByteBudget(): void
    {
        $planner = new BatchPlanner(['max_payload_bytes' => 4096]);
        $text = str_repeat('a', 1000);
        $texts = array_fill(0, 20, $text); // 20,000 bytes total

        $chunks = $planner->planMulti($texts);

        foreach ($chunks as $chunk) {
            $bytes = array_sum(array_map('strlen', $chunk)) + 16 * count($chunk);
            self::assertLessThanOrEqual(4096, $bytes);
        }
        self::assertSame($texts, array_merge(...$chunks));
    }

    public function testMultiModeSingleOversizedTextStillEmitted(): void
    {
        $planner = new BatchPlanner(['max_payload_bytes' => 2048]);
        $texts = [str_repeat('x', 10_000)];

        $chunks = $planner->planMulti($texts);

        self::assertCount(1, $chunks);
        self::assertSame($texts, $chunks[0]);
    }

    public function testJoinedModeRespectsCueCap(): void
    {
        $planner = new BatchPlanner(['max_cues_per_joined_chunk' => 10]);
        $texts = array_map(static fn (int $i): string => "line {$i}", range(1, 25));

        $chunks = $planner->planJoined($texts, '|');

        self::assertCount(3, $chunks);
        self::assertSame($texts, array_merge(...$chunks));
    }

    public function testJoinedModeDefaultCueCapIs80(): void    {
        // secondary guard: an 80-cue batch of very short cues stays bounded
        // even though the 4000-char budget would allow more
        $planner = new BatchPlanner();
        $texts = array_map(static fn (int $i): string => "line {$i}", range(1, 100));

        $chunks = $planner->planJoined($texts, '|');

        self::assertCount(2, $chunks);
        self::assertCount(80, $chunks[0]);
        self::assertCount(20, $chunks[1]);
        self::assertSame($texts, array_merge(...$chunks));
    }

    public function testJoinedModeRespectsByteBudgetIncludingSeparators(): void
    {
        $planner = new BatchPlanner(['max_payload_bytes' => 4096]);
        $text = str_repeat('w', 900);
        $texts = array_fill(0, 30, $text);

        $chunks = $planner->planJoined($texts, '¶');

        foreach ($chunks as $chunk) {
            $joined = implode('¶', $chunk);
            self::assertLessThanOrEqual(4096, strlen($joined) + 64);
        }
        self::assertSame($texts, array_merge(...$chunks));
    }

    public function testEmptyInputYieldsNoChunks(): void
    {
        $planner = new BatchPlanner();

        self::assertSame([], $planner->planMulti([]));
        self::assertSame([], $planner->planJoined([], '|'));
    }

    public function testJoinedModeDefaultCharBudgetIs4000(): void
    {
        $planner = new BatchPlanner();
        // 100 cues of 50 chars each (plus separators) ~ 5099 chars - the
        // char budget (4000) must bind before the 80-cue cue cap
        $texts = array_map(static fn (int $i): string => str_repeat('x', 50) . " $i", range(1, 100));
        $chunks = $planner->planJoined($texts, '|');

        $total = count($texts);
        foreach ($chunks as $chunk) {
            $joined = implode('|', $chunk);
            self::assertLessThanOrEqual(4000, mb_strlen($joined), 'joined chunk within the char budget');
            $total -= count($chunk);
        }
        self::assertSame(0, $total, 'every text planned exactly once');
        self::assertGreaterThan(1, count($chunks), 'the char budget must split the batch');
    }

    public function testJoinedModeCharBudgetCountsMultibyteAsCharsNotBytes(): void
    {
        $planner = new BatchPlanner();
        // Cyrillic text: 2 bytes/char - 200 chars = 400 bytes; the budget
        // must allow 4000 CHARS, not 4000 bytes (~2000 chars)
        $texts = array_map(static fn (int $i): string => str_repeat('ж', 200), range(1, 30));
        $chunks = $planner->planJoined($texts, '|');

        $perChunkCues = array_map(static fn (array $chunk): int => count($chunk), $chunks);
        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(4000, mb_strlen(implode('|', $chunk)));
        }
        self::assertGreaterThan(1, count($chunks));
        self::assertSame(30, array_sum($perChunkCues));
    }

    public function testJoinedModeCharBudgetIsConfigurable(): void
    {
        $planner = new BatchPlanner(['max_chars_per_joined_chunk' => 100]);
        $chunks = $planner->planJoined([str_repeat('x', 60), str_repeat('x', 60), str_repeat('x', 60)], '|');

        self::assertSame([[str_repeat('x', 60)], [str_repeat('x', 60)], [str_repeat('x', 60)]], $chunks);
    }

    public function testSingleTextYieldsSingleChunk(): void
    {
        $planner = new BatchPlanner();

        self::assertSame([['hello']], $planner->planMulti(['hello']));
        self::assertSame([['hello']], $planner->planJoined(['hello'], "\n"));
    }
}
