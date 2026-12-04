<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Integration;

use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\SeparatorProber;
use DeeplSrtTranslator\Tests\MockServer;
use PHPUnit\Framework\TestCase;

/**
 * Separator probing against the mock server: candidate selection, cache
 * behavior, and the failure modes that disqualify a candidate.
 */
final class SeparatorProberTest extends TestCase
{
    private string $cacheFile;

    protected function setUp(): void
    {
        MockServer::reset();
        $this->cacheFile = tempnam(sys_get_temp_dir(), 'dst-probe-');
    }

    protected function tearDown(): void
    {
        @unlink($this->cacheFile);
    }

    public static function setUpBeforeClass(): void
    {
        MockServer::url();
    }

    private function prober(): SeparatorProber
    {
        return new SeparatorProber(
            new DeeplClient('mock-key', MockServer::url(), ['retry_base_delay' => 0.01]),
            $this->cacheFile,
        );
    }

    private function translateHits(): int
    {
        return (int) (MockServer::state()['counters']['translate_hits'] ?? 0);
    }

    public function testPicksTheFirstSurvivingCandidate(): void
    {
        $result = $this->prober()->probe(['DE'], false, null, true);

        self::assertSame('###', $result['separator']);
        self::assertSame(['DE'], $result['targets']);
        self::assertTrue($result['newlines_preserved']);
        self::assertArrayHasKey('###', $result['details']);
        self::assertTrue($result['details']['###']['targets']['DE']['ok']);
    }

    public function testStopsAtFirstSuccessInRuntimeMode(): void
    {
        $result = $this->prober()->probe(['DE']);

        self::assertSame('###', $result['separator']);
        self::assertCount(1, $result['details']); // only the winner was probed
    }

    public function testResultIsCachedPerKeyAndTargets(): void
    {
        $first = $this->prober()->probe(['DE'], false, null, true);
        $hitsAfterFirst = $this->translateHits();

        $second = $this->prober()->probe(['DE']);

        self::assertSame($hitsAfterFirst, $this->translateHits()); // no new requests
        self::assertSame($first['separator'], $second['separator']);
        self::assertSame($first['checked_at'], $second['checked_at']);

        // different targets: no cache hit, probes again
        // (### fragment + volume leg + newline-preservation check)
        $this->prober()->probe(['FR']);
        self::assertSame($hitsAfterFirst + 3, $this->translateHits());
    }

    public function testForceRerunsDespiteCache(): void
    {
        $this->prober()->probe(['DE']);
        $hits = $this->translateHits();

        $this->prober()->probe(['DE'], true);

        self::assertSame($hits + 3, $this->translateHits());
    }

    public function testCachedSeparatorOutsideRequestedCandidatesTriggersReprobe(): void
    {
        $this->prober()->probe(['DE'], false, null, true); // caches '###'
        $hits = $this->translateHits();

        // a file whose source content bans ### must not be served the
        // cached ### - the cache entry only counts when its separator is
        // inside the requested candidate subset
        $second = $this->prober()->probe(['DE'], false, ['§', '|']);

        self::assertSame('§', $second['separator']);
        self::assertSame($hits + 3, $this->translateHits()); // § fragment + volume + newline check
        self::assertSame('§', $this->prober()->cached()['separator']); // cache re-written for the subset
    }

    public function testLostSeparatorDisqualifiesCandidateAndMovesOn(): void
    {
        MockServer::setState(['behavior' => 'drop_separator', 'separator' => '|', 'key' => 'mock-key']);

        $result = $this->prober()->probe(['DE'], true, null, true);

        self::assertSame('###', $result['separator']); // '|' is damaged later in the order
        $reason = $result['details']['|']['targets']['DE']['reason'];
        self::assertStringContainsString('mismatch', $reason);
    }

    public function testEchoedTranslationDisqualifiesEveryCandidate(): void
    {
        MockServer::setState(['behavior' => 'echo', 'key' => 'mock-key']);

        $result = $this->prober()->probe(['DE'], true, null, true);

        self::assertNull($result['separator']);
        // no-survivor results are cached (null separator): without this,
        // every ja/ko file re-paid the whole probe (~7-12 requests) since
        // those engines defeat every candidate at volume
        $cached = $this->prober()->cached();
        self::assertNotNull($cached);
        self::assertNull($cached['separator']);
    }

    public function testApiErrorProbeIsNotCached(): void
    {
        // a transient outage must not pin a target to multi mode for the
        // cache TTL - only genuine separator-survival failures cache
        MockServer::setState(['behavior' => 'status_always', 'status' => 500, 'key' => 'mock-key']);

        $result = $this->prober()->probe(['DE'], true, null, true);

        self::assertNull($result['separator']);
        self::assertNull($this->prober()->cached());
    }

    public function testNewlineCollapseIsReportedButDoesNotBlockPipes(): void
    {
        MockServer::setState(['behavior' => 'collapse_newlines', 'key' => 'mock-key']);

        $result = $this->prober()->probe(['DE'], false, null, true);

        self::assertSame('###', $result['separator']); // canaries carry no newlines
        self::assertFalse($result['newlines_preserved']);
        // the newline candidate itself must have failed the count check
        self::assertFalse($result['details']['newline (\n)']['targets']['DE']['ok']);
    }

    public function testNewlineSeparatorOnlyPassesWhenNewlinesSurvive(): void
    {
        $result = $this->prober()->probe(['DE'], true, ["\n"]);

        self::assertSame("\n", $result['separator']);
        self::assertTrue($result['newlines_preserved']);
    }

    public function testMisplacedSeparatorDisqualifiesCandidate(): void
    {
        // count stays correct but the separator lands directly after the
        // first output character, leaving a letterless first segment -
        // the live-observed JA "#" misplacement
        MockServer::setState(['behavior' => 'shift_separator', 'separator' => '#', 'key' => 'mock-key']);

        $result = $this->prober()->probe(['DE'], true, ['#'], false);

        self::assertNull($result['separator']);
        self::assertFalse($result['details']['#']['targets']['DE']['ok']);
        self::assertStringContainsString('letterless', $result['details']['#']['targets']['DE']['reason']);
        // survival failures cache as no-survivor (deterministic, like the
        // live JA misplacement) - only API errors leave the cache empty
        $cached = $this->prober()->cached();
        self::assertNotNull($cached);
        self::assertNull($cached['separator']);
    }

    public function testStaleCacheIsReProbed(): void
    {
        $this->prober()->probe(['DE']);
        $hits = $this->translateHits();

        // age the cached result beyond the 30-day TTL
        $data = json_decode((string) file_get_contents($this->cacheFile), true);
        $data['checked_at'] = gmdate('c', time() - 31 * 86400);
        file_put_contents($this->cacheFile, json_encode($data, JSON_PRETTY_PRINT));

        $this->prober()->probe(['DE']);

        self::assertGreaterThan($hits, $this->translateHits()); // re-probed
    }

    public function testCachedAccessorReturnsNullWithoutProbe(): void
    {
        $prober = $this->prober();

        self::assertNull($prober->cached());
    }

    public function testCachedAccessorReturnsResultAfterProbe(): void
    {
        $prober = $this->prober();
        $prober->probe(['DE']);

        $cached = $prober->cached();

        self::assertNotNull($cached);
        self::assertSame('###', $cached['separator']);
    }
}
