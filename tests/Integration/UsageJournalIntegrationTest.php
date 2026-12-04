<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Integration;

use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\Tests\MockServer;
use DeeplSrtTranslator\UsageJournal;
use PHPUnit\Framework\TestCase;

/**
 * The client's usage journal: one line per billed request, nothing for
 * unbilled endpoints, nothing when disabled.
 */
final class UsageJournalIntegrationTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        MockServer::reset();
        $this->path = tempnam(sys_get_temp_dir(), 'dst-journal-');
        unlink($this->path);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public static function setUpBeforeClass(): void
    {
        MockServer::url();
    }

    private function client(): DeeplClient
    {
        return new DeeplClient('mock-key', MockServer::url(), [
            'retry_base_delay' => 0.01,
            'usage_log' => $this->path,
        ]);
    }

    public function testTranslateAppendsJournalEntryWithBilledCharacters(): void
    {
        // mock bills mb_strlen of each text
        $this->client()->translate(['hello world', 'second text'], 'DE', 'EN');

        $summary = UsageJournal::summarize($this->path);
        self::assertSame(['requests' => 1, 'characters' => 22], $summary['total']);

        $entry = json_decode((string) file_get_contents($this->path), true);
        self::assertSame('DE', $entry['target']);
        self::assertSame('EN', $entry['source']);
        self::assertSame(2, $entry['texts']);
    }

    public function testUnbilledEndpointsDoNotJournal(): void
    {
        $client = $this->client();
        $client->usage();
        $client->languages();

        self::assertFileDoesNotExist($this->path);
    }

    public function testNoJournalWithoutUsageLogOption(): void
    {
        $client = new DeeplClient('mock-key', MockServer::url(), ['retry_base_delay' => 0.01]);
        $client->translate(['hello'], 'DE', 'EN');

        self::assertFileDoesNotExist($this->path);
    }
}
