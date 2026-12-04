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

    public function testJoinedModeDefaultCueCapIs30(): void
    {
        // live-measured: the engine starts merging adjacent cues above
        // ~30-40 joined cues, so the default cap keeps batches succeeding
        $planner = new BatchPlanner();
        $texts = array_map(static fn (int $i): string => "line {$i}", range(1, 45));

        $chunks = $planner->planJoined($texts, '|');

        self::assertCount(2, $chunks);
        self::assertCount(30, $chunks[0]);
        self::assertCount(15, $chunks[1]);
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

    public function testSingleTextYieldsSingleChunk(): void
    {
        $planner = new BatchPlanner();

        self::assertSame([['hello']], $planner->planMulti(['hello']));
        self::assertSame([['hello']], $planner->planJoined(['hello'], "\n"));
    }
}
