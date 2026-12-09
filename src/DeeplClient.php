<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Minimal, dependency-free DeepL API client for the text translation
 * endpoint (POST /v2/translate) plus the usage and language endpoints.
 *
 * Behavior follows the official DeepL guidance:
 *  - authentication via "Authorization: DeepL-Auth-Key <key>" header only
 *    (GET requests and auth_key body authentication are deprecated)
 *  - free-plan keys (suffix ":fx") use api-free.deepl.com, everything else
 *    api.deepl.com; a custom host (or full URL) can be forced via $host for
 *    proxies and tests
 *  - 429/529/500/503/504 and transport errors are retried with exponential
 *    backoff + jitter, honoring any "Retry-After" header
 *  - 456 (quota exhausted) is never retried and raises
 *    DeeplQuotaExceededException
 *  - every error carries the X-Trace-ID response header when present
 */
final class DeeplClient
{
    private const PRO_HOST = 'api.deepl.com';
    private const FREE_HOST = 'api-free.deepl.com';
    private const RETRYABLE_STATUSES = [429, 529, 500, 503, 504];
    private const USER_AGENT = 'deepl-srt-translator';

    private readonly string $baseUrl;
    private readonly int $maxRetries;
    private readonly float $timeout;
    private readonly float $retryBaseDelay;
    private readonly ?UsageJournal $journal;

    /** @var array{status: int, body: string, traceId: ?string, headers: array<string, string>} */
    private array $lastResponse = ['status' => 0, 'body' => '', 'traceId' => null, 'headers' => []];

    /**
     * @param array{max_retries?: int, timeout?: float, retry_base_delay?: float, usage_log?: ?string} $options
     *
     * `usage_log` points at a JSONL file that records every billed request
     * (see UsageJournal); default null = no journaling. The CLI sets it to
     * var/usage-log.jsonl unless --no-usage-log is given.
     */
    public function __construct(
        private readonly string $authKey,
        ?string $host = null,
        array $options = [],
    ) {
        if (trim($authKey) === '') {
            throw new \InvalidArgumentException('DeepL auth key is empty');
        }

        if ($host !== null && trim($host) !== '') {
            $host = trim($host);
            $scheme = preg_match('#^https?://#i', $host) ? '' : 'https://';
            $this->baseUrl = rtrim($scheme . $host, '/');
        } else {
            $planHost = str_ends_with($authKey, ':fx') ? self::FREE_HOST : self::PRO_HOST;
            $this->baseUrl = 'https://' . $planHost;
        }

        $this->maxRetries = max(0, (int) ($options['max_retries'] ?? 5));
        $this->timeout = max(1.0, (float) ($options['timeout'] ?? 30.0));
        $this->retryBaseDelay = max(0.0, (float) ($options['retry_base_delay'] ?? 0.4));
        $this->journal = isset($options['usage_log']) && is_string($options['usage_log']) && $options['usage_log'] !== ''
            ? new UsageJournal($options['usage_log'])
            : null;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function usesFreeHost(): bool
    {
        return str_contains($this->baseUrl, 'api-free.deepl.com');
    }

    /**
     * Non-reversible truncated hash of the auth key - lets caches detect a
     * key change without ever storing the key itself.
     */
    public function authKeyFingerprint(): string
    {
        return substr(hash('sha256', 'deepl-key:' . $this->baseUrl() . ':' . $this->authKey), 0, 16);
    }

    /**
     * Translate a list of texts. DeepL returns one translation per text,
     * in the same order; the count is verified and enforced.
     *
     * @param list<string> $texts
     * @param array{
     *     context?: string,
     *     split_sentences?: string,
     *     preserve_formatting?: bool,
     *     formality?: string,
     *     glossary_id?: string,
     *     tag_handling?: string,
     *     model_type?: string,
     * } $params
     * @throws DeeplException
     */
    public function translate(array $texts, string $targetLang, ?string $sourceLang = null, array $params = []): TranslateResponse
    {
        $texts = array_values($texts);
        if ($texts === []) {
            return new TranslateResponse([], 0, null);
        }

        $body = [
            'text' => $texts,
            'target_lang' => $targetLang,
            'show_billed_characters' => true,
            'preserve_formatting' => (bool) ($params['preserve_formatting'] ?? true),
        ];
        if ($sourceLang !== null && $sourceLang !== '') {
            $body['source_lang'] = $sourceLang;
        }
        if (array_key_exists('split_sentences', $params)) {
            $body['split_sentences'] = (string) $params['split_sentences'];
        }
        foreach (['context', 'formality', 'glossary_id', 'tag_handling', 'model_type'] as $key) {
            if (isset($params[$key])) {
                $body[$key] = $params[$key];
            }
        }

        $raw = $this->request('POST', '/v2/translate', $body);
        $json = $this->decodeJson($raw['body']);

        $translations = [];
        foreach (($json['translations'] ?? []) as $entry) {
            if (!is_array($entry) || !array_key_exists('text', $entry)) {
                continue;
            }
            $translations[] = [
                'text' => (string) $entry['text'],
                'detected_source_language' => isset($entry['detected_source_language']) ? (string) $entry['detected_source_language'] : null,
                'billed_characters' => isset($entry['billed_characters']) ? (int) $entry['billed_characters'] : null,
            ];
        }

        if (count($translations) !== count($texts)) {
            throw new DeeplException(sprintf(
                'DeepL returned %d translations for %d texts (trace %s)',
                count($translations),
                count($texts),
                $raw['traceId'] ?? 'n/a',
            ));
        }

        $billed = 0;
        foreach ($translations as $translation) {
            if ($translation['billed_characters'] !== null) {
                $billed += $translation['billed_characters'];
            }
        }

        $this->journal?->record($billed, $targetLang, $sourceLang, count($texts));

        return new TranslateResponse($translations, $billed, $raw['traceId']);
    }

    /**
     * GET /v2/usage - current billing-period consumption.
     *
     * @return array{character_count?: int, character_limit?: int, ...}
     * @throws DeeplException
     */
    public function usage(): array
    {
        $raw = $this->request('GET', '/v2/usage');

        return $this->decodeJson($raw['body']);
    }

    /**
     * GET /v3/languages - live language list for a resource. Each entry has
     * at least 'lang' and 'name'; the API adds 'usable_as_source' /
     * 'usable_as_target' flags and 'features' depending on the resource.
     *
     * @return list<array{lang: string, name: string, ...}>
     * @throws DeeplException
     */
    public function languages(string $resource = 'translate_text'): array
    {
        $raw = $this->request('GET', '/v3/languages', null, ['resource' => $resource]);
        $json = $this->decodeJson($raw['body']);

        return is_array($json) ? $json : [];
    }

    /**
     * GET /v3/languages - just the language codes DeepL currently supports,
     * as a plain list (e.g. ['ace', 'af', ..., 'DE', 'EN-GB', ...]).
     *
     * @return list<string>
     * @throws DeeplException
     */
    public function languageCodes(string $resource = 'translate_text'): array
    {
        $codes = [];
        foreach ($this->languages($resource) as $language) {
            $code = is_array($language) ? ($language['lang'] ?? null) : null;
            if (is_string($code) && $code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Last raw response meta (status, headers, trace id) - useful for tests
     * and debugging after a successful call.
     *
     * @return array{status: int, body: string, traceId: ?string, headers: array<string, string>}
     */
    public function lastResponse(): array
    {
        return $this->lastResponse;
    }

    /**
     * @param array<string, mixed> $jsonBody
     * @return array{status: int, body: string, traceId: ?string, headers: array<string, string>}
     * @throws DeeplException
     */
    private function request(string $method, string $path, ?array $jsonBody = null, array $query = []): array
    {
        $url = $this->baseUrl . $path . ($query !== [] ? '?' . http_build_query($query) : '');
        $payload = null;
        if ($jsonBody !== null) {
            try {
                $payload = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new DeeplException('cannot encode request body: ' . $e->getMessage(), 0, null);
            }
        }

        $headers = [
            'Authorization: DeepL-Auth-Key ' . $this->authKey,
            'Accept: application/json',
            'User-Agent: ' . self::USER_AGENT,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $attempt = 0;
        $lastError = null;

        while (true) {
            [$response, $transportError] = $this->send($method, $url, $headers, $payload);

            if ($transportError === null) {
                $this->lastResponse = $response;
                $status = $response['status'];

                if ($status >= 200 && $status < 300) {
                    return $response;
                }

                $message = $this->errorMessage($response['body']);

                if ($status === 456) {
                    $suffix = $response['traceId'] !== null ? sprintf(' (trace %s)', $response['traceId']) : '';
                    throw new DeeplQuotaExceededException(
                        'DeepL quota exceeded - the usage limit of this account/key is exhausted; retrying cannot succeed. ' . $message . $suffix,
                        456,
                        $response['traceId'],
                    );
                }

                $lastError = DeeplException::forStatus($status, $message, $response['traceId']);
                if (!in_array($status, self::RETRYABLE_STATUSES, true)) {
                    throw $lastError;
                }
            } else {
                $lastError = new DeeplException('network error: ' . $transportError, 0, null);
            }

            if ($attempt >= $this->maxRetries) {
                $prefix = sprintf('giving up after %d attempt(s): ', $attempt + 1);
                throw new DeeplException($prefix . $lastError->getMessage(), $lastError->statusCode, $lastError->traceId);
            }

            usleep((int) round($this->backoffDelaySeconds($attempt, $response ?? null) * 1_000_000));
            $attempt++;
        }
    }

    /**
     * Exponential backoff with jitter; honors "Retry-After" (seconds or
     * HTTP-date) when the server sent one. Capped at 60 s per attempt.
     */
    private function backoffDelaySeconds(int $attempt, ?array $response): float
    {
        if ($response !== null) {
            $retryAfter = $response['headers']['retry-after'] ?? null;
            if (is_string($retryAfter) && $retryAfter !== '') {
                if (preg_match('/^\d+$/', trim($retryAfter)) === 1) {
                    return min(60.0, max(0.0, (float) trim($retryAfter)));
                }
                $httpDate = strtotime($retryAfter);
                if ($httpDate !== false) {
                    return min(60.0, max(0.0, (float) ($httpDate - time())));
                }
            }
        }

        $jitter = mt_rand(0, 250) / 1000.0;

        return min(60.0, $this->retryBaseDelay * (2 ** $attempt) + $jitter);
    }

    /**
     * @param list<string> $headers
     * @return array{0: array{status: int, body: string, traceId: ?string, headers: array<string, string>}|null, 1: ?string}
     */
    private function send(string $method, string $url, array $headers, ?string $payload): array
    {
        if (function_exists('curl_init')) {
            return $this->sendWithCurl($method, $url, $headers, $payload);
        }

        return $this->sendWithStreams($method, $url, $headers, $payload);
    }

    /**
     * @param list<string> $headers
     * @return array{0: array{status: int, body: string, traceId: ?string, headers: array<string, string>}|null, 1: ?string}
     */
    private function sendWithCurl(string $method, string $url, array $headers, ?string $payload): array
    {
        $responseHeaders = [];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => (int) ceil($this->timeout),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($line, 0, $pos)));
                    $value = trim(substr($line, $pos + 1));
                    if ($name !== '') {
                        $responseHeaders[$name] = $value;
                    }
                }

                return strlen($line);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            return [null, $error !== '' ? $error : "curl error {$errno}"];
        }

        $traceId = $responseHeaders['x-trace-id'] ?? null;

        return [
            ['status' => $status, 'body' => (string) $body, 'traceId' => is_string($traceId) ? $traceId : null, 'headers' => $responseHeaders],
            null,
        ];
    }

    /**
     * Fallback transport for systems without ext-curl.
     *
     * @param list<string> $headers
     * @return array{0: array{status: int, body: string, traceId: ?string, headers: array<string, string>}|null, 1: ?string}
     */
    private function sendWithStreams(string $method, string $url, array $headers, ?string $payload): array
    {
        $options = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout' => $this->timeout,
            ],
        ];
        if ($payload !== null) {
            $options['http']['content'] = $payload;
        }

        $context = stream_context_create($options);
        $body = @file_get_contents($url, false, $context);
        $rawHeaders = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : [];

        if ($body === false) {
            $last = error_get_last();

            return [null, $last['message'] ?? 'request failed'];
        }

        $status = 0;
        $parsed = [];
        foreach ($rawHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
                $parsed = [];
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $parsed[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
        $traceId = $parsed['x-trace-id'] ?? null;

        return [
            ['status' => $status, 'body' => (string) $body, 'traceId' => is_string($traceId) ? $traceId : null, 'headers' => $parsed],
            null,
        ];
    }

    /**
     * @throws DeeplException
     */
    private function decodeJson(string $body): array
    {
        if (trim($body) === '') {
            throw new DeeplException('DeepL API returned an empty body');
        }

        try {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new DeeplException('DeepL API returned invalid JSON: ' . substr($body, 0, 200));
        }

        if (!is_array($json)) {
            throw new DeeplException('DeepL API returned an unexpected JSON structure');
        }

        return $json;
    }

    /**
     * Error bodies are {"message": ...} (API) or {"error": {"message": ...}}
     * (edge infrastructure) - both shapes are handled.
     */
    private function errorMessage(string $body): string
    {
        try {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return trim(substr($body, 0, 200));
        }

        if (is_array($json)) {
            if (isset($json['message']) && is_string($json['message'])) {
                return $json['message'];
            }
            if (isset($json['error']['message']) && is_string($json['error']['message'])) {
                return $json['error']['message'];
            }
        }

        return trim(substr($body, 0, 200));
    }
}
