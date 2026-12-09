<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Http;

use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\DeeplException;
use DeeplSrtTranslator\DeeplQuotaExceededException;
use DeeplSrtTranslator\Tests\MockServer;
use PHPUnit\Framework\TestCase;

/**
 * DeeplClient behavior against the local mock server: transport, retry,
 * quota, error parsing and request shaping.
 */
final class DeeplClientTest extends TestCase
{
    protected function setUp(): void
    {
        MockServer::reset();
    }

    public static function setUpBeforeClass(): void
    {
        MockServer::url(); // start once for the whole class
    }

    private function client(array $options = []): DeeplClient
    {
        return new DeeplClient('mock-key', MockServer::url(), $options);
    }

    private function translateHits(): int
    {
        return (int) (MockServer::state()['counters']['translate_hits'] ?? 0);
    }

    public function testTranslateReturnsTextsInOrder(): void
    {
        $response = $this->client()->translate(['Hello world', 'Second text'], 'DE', 'EN');

        self::assertSame(['»Hello world«', '»Second text«'], $response->texts());
        self::assertCount(2, $response->translations);
        self::assertSame('EN', $response->detectedSourceLanguage());
        self::assertSame(22, $response->billedCharacters);
    }

    public function testTranslateRequestShapeIsSpecCompliant(): void
    {
        // the mock server itself enforces the Authorization header shape
        // (any mismatch would answer 403), so a 200 here proves the header
        $this->client()->translate(['a text'], 'DE', 'EN', ['context' => 'some context', 'split_sentences' => 'nonewlines']);

        $body = MockServer::state()['last_request']['body'];
        self::assertSame(['a text'], $body['text']);
        self::assertSame('DE', $body['target_lang']);
        self::assertSame('EN', $body['source_lang']);
        self::assertTrue($body['show_billed_characters']);
        self::assertTrue($body['preserve_formatting']);
        self::assertSame('some context', $body['context']);
        self::assertSame('nonewlines', $body['split_sentences']);
        self::assertArrayNotHasKey('model_type', $body); // not set: omitted, API default applies
    }

    public function testModelTypeIsForwarded(): void
    {
        $this->client()->translate(['a text'], 'DE', 'EN', ['model_type' => 'quality_optimized']);

        $body = MockServer::state()['last_request']['body'];
        self::assertSame('quality_optimized', $body['model_type']);
    }

    public function testAuthErrorsCarryStatusAndTrace(): void
    {
        $client = new DeeplClient('wrong-key', MockServer::url());
        try {
            $client->translate(['x'], 'DE', 'EN');
            self::fail('expected an exception');
        } catch (DeeplException $e) {
            self::assertSame(403, $e->statusCode);
            self::assertTrue($e->isAuthError());
        }
    }

    public function testRetriesRateLimitAndSucceeds(): void
    {
        MockServer::setState(['behavior' => 'status_once', 'status' => 429, 'times' => 1, 'retry_after' => '0', 'key' => 'mock-key']);

        $response = $this->client(['retry_base_delay' => 0.01])->translate(['retry me'], 'DE', 'EN');

        self::assertSame('»retry me«', $response->firstText());
        self::assertSame(2, $this->translateHits());
        self::assertMatchesRegularExpression('/^mock-trace-2$/', (string) $response->traceId);
    }

    public function testQuotaExceededIsNeverRetried(): void
    {
        MockServer::setState(['behavior' => 'status_always', 'status' => 456, 'key' => 'mock-key']);

        $this->expectException(DeeplQuotaExceededException::class);
        try {
            $this->client()->translate(['x'], 'DE', 'EN');
        } finally {
            self::assertSame(1, $this->translateHits());
        }
    }

    public function testGivesUpAfterConfiguredRetries(): void
    {
        MockServer::setState(['behavior' => 'status_always', 'status' => 500, 'key' => 'mock-key']);

        try {
            $this->client(['max_retries' => 2, 'retry_base_delay' => 0.01])->translate(['x'], 'DE', 'EN');
            self::fail('expected an exception');
        } catch (DeeplException $e) {
            self::assertSame(500, $e->statusCode);
            self::assertStringContainsString('giving up after 3 attempt(s)', $e->getMessage());
            self::assertSame(3, $this->translateHits());
        }
    }

    public function testCountMismatchIsRejected(): void
    {
        MockServer::setState(['behavior' => 'wrong_count', 'key' => 'mock-key']);

        $this->expectException(DeeplException::class);
        $this->expectExceptionMessage('returned 1 translations for 2 texts');
        $this->client()->translate(['one', 'two'], 'DE', 'EN');
    }

    public function testCorruptJsonBodyIsRejected(): void
    {
        MockServer::setState(['behavior' => 'corrupt_json', 'key' => 'mock-key']);

        $this->expectException(DeeplException::class);
        $this->expectExceptionMessage('invalid JSON');
        $this->client()->translate(['x'], 'DE', 'EN');
    }

    public function testEmptyTextListMakesNoRequest(): void
    {
        $response = $this->client()->translate([], 'DE', 'EN');

        self::assertSame([], $response->translations);
        self::assertSame(0, $this->translateHits());
    }

    public function testUsageEndpoint(): void
    {
        $usage = $this->client()->usage();

        self::assertSame(1234, $usage['character_count']);
        self::assertSame(500000, $usage['character_limit']);
    }

    public function testLanguagesEndpoint(): void
    {
        $languages = $this->client()->languages();

        self::assertIsArray($languages);
        // the real /v3/languages response keys entries by 'lang'
        self::assertContains('DE', array_column($languages, 'lang'));
    }

    public function testLanguageCodesReturnsPlainCodeList(): void
    {
        $codes = $this->client()->languageCodes();

        self::assertSame(['DE', 'EN-GB', 'EN-US', 'SL', 'FR'], $codes);
    }

    public function testFreeKeySelectsFreeHost(): void
    {
        self::assertSame('https://api-free.deepl.com', (new DeeplClient('abc:fx'))->baseUrl());
        self::assertTrue((new DeeplClient('abc:fx'))->usesFreeHost());
    }

    public function testProKeySelectsProHost(): void
    {
        self::assertSame('https://api.deepl.com', (new DeeplClient('abc123'))->baseUrl());
        self::assertFalse((new DeeplClient('abc123'))->usesFreeHost());
    }

    public function testExplicitHostWinsIncludingUrls(): void
    {
        self::assertSame('https://proxy.example.com', (new DeeplClient('abc123', 'proxy.example.com'))->baseUrl());
        self::assertSame('http://127.0.0.1:8080', (new DeeplClient('abc123', 'http://127.0.0.1:8080/'))->baseUrl());
    }

    public function testEmptyKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DeeplClient('   ');
    }

    public function testKeyFingerprintIsStableButNotTheKey(): void
    {
        $a = new DeeplClient('secret-key');
        $b = new DeeplClient('secret-key');
        $c = new DeeplClient('other-key');

        self::assertSame($a->authKeyFingerprint(), $b->authKeyFingerprint());
        self::assertNotSame($a->authKeyFingerprint(), $c->authKeyFingerprint());
        self::assertStringNotContainsString('secret-key', $a->authKeyFingerprint());
    }
}
