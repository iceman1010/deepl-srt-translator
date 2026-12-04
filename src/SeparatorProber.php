<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Discovers, live, which separator character survives a DeepL text
 * translation unharmed - the "special character" used to fuse caption
 * blocks into one text value (giving the engine full dialogue context)
 * and to split them back apart afterwards.
 *
 * Every candidate is probed with a fixed English canary dialogue against
 * each configured target language (default: the language pairs that
 * dominate the production failure catalog). A candidate passes when:
 *   - the separator appears exactly (texts - 1) times in the translation,
 *   - no segment around it is empty,
 *   - every segment contains at least one letter (rules out misplaced
 *     separators - observed live: a JA translation moved "#" inside a
 *     quotation bracket, leaving a letterless first segment),
 *   - the translation differs from the input (rules out a silent echo).
 *
 * Results are cached (default: var/probe-cache.json) keyed to a fingerprint
 * of the API key and a FORMAT_VERSION stamp, so probing normally happens
 * once per key; stale results (older acceptance rules, or older than 30
 * days) are discarded and re-probed.
 */
final class SeparatorProber
{
    /**
     * Cache-format stamp. Bump whenever probe acceptance rules change, so
     * results cached under the old rules are discarded (see readCache()).
     */
    private const CACHE_VERSION = 2;

    /**
     * Cached probe results expire: DeepL's separator handling has been
     * observed to change server-side over time (a separator stable for
     * years suddenly failing), so the choice is re-verified periodically.
     */
    private const CACHE_TTL_SECONDS = 30 * 86400;

    /**
     * Probing priority order. A non-newline separator is preferred: it
     * preserves the two-line structure inside cues, while "\n" as separator
     * forces cues to be flattened first. "\n" therefore comes last, as a
     * final fallback, and is only ever trusted after a successful probe.
     */
    public const CANDIDATES = ['|', '¶', '§', '#', '␟', '⁋', "\n"];

    /**
     * Fallback order when no probe was run. Identical to CANDIDATES: every
     * candidate is equally unverified without a live probe, and the
     * per-file collision check plus the batch fallback protect the run.
     */
    public const UNPROBED_CANDIDATES = self::CANDIDATES;

    /**
     * English canary dialogue - sentence fragments spanning cues, like a
     * real subtitle file, with none of the candidate separators inside.
     */
    private const CANARIES = [
        'I thought you said',
        'the meeting was tomorrow.',
        'Where did you put the keys?',
        'Do not tell me you lost them again!',
        'Because that would be the third time this week.',
    ];

    private const DEFAULT_TARGETS = ['DE', 'FR', 'NL', 'SL'];

    private ?string $cacheFile;

    public function __construct(
        private readonly DeeplClient $client,
        ?string $cacheFile = null,
    ) {
        $this->cacheFile = $cacheFile;
    }

    /**
     * Cached probe result for this API key, if one exists.
     *
     * @return array{separator: ?string, checked_at: string, targets: list<string>, details: array}|null
     */
    public function cached(): ?array
    {
        $data = $this->readCache();
        if ($data === null || ($data['separator'] ?? false) === false) {
            return null;
        }

        return $data;
    }

    /**
     * Run the probe (or return a fresh cache hit) and pick a separator.
     *
     * @param list<string> $targets DeepL target language codes
     * @param bool $probeAll test every candidate even after a success
     *                       (diagnostics mode used by the CLI `probe` command)
     * @return array{separator: ?string, checked_at: string, targets: list<string>, details: array, newlines_preserved: bool}
     */
    public function probe(array $targets = [], bool $force = false, ?array $candidates = null, bool $probeAll = false): array
    {
        $targets = $targets !== [] ? array_values($targets) : self::DEFAULT_TARGETS;
        $candidates = $candidates ?? self::CANDIDATES;

        if (!$force) {
            $cached = $this->readCache();
            if ($cached !== null && ($cached['targets'] ?? null) === $targets && isset($cached['separator'])) {
                return $cached;
            }
        }

        $details = [];
        $separator = null;
        foreach ($candidates as $candidate) {
            $candidateResults = [];
            $allPassed = true;
            foreach ($targets as $target) {
                $result = $this->probeCandidate($candidate, $target);
                $candidateResults[$target] = $result;
                if (!$result['ok']) {
                    $allPassed = false;
                    break; // one failed target disqualifies the candidate
                }
            }
            $details[$this->label($candidate)] = [
                'separator' => $candidate,
                'targets' => $candidateResults,
            ];
            if ($allPassed && $separator === null) {
                $separator = $candidate; // first reliable candidate wins
                if (!$probeAll) {
                    break;
                }
            }
        }

        $newlinesPreserved = $targets !== [] && $this->probeNewlinePreservation($targets[0]);

        $result = [
            'separator' => $separator,
            'checked_at' => gmdate('c'),
            'targets' => $targets,
            'details' => $details,
            'newlines_preserved' => $newlinesPreserved,
        ];

        if ($separator !== null) {
            $this->writeCache($result);
        }

        return $result;
    }

    /**
     * @return array{ok: bool, reason: string, input: string, output: string}
     */
    private function probeCandidate(string $separator, string $target): array
    {
        $joined = implode($separator, self::CANARIES);
        $input = $joined;

        try {
            $response = $this->client->translate([$input], $target, 'EN', [
                'split_sentences' => 'nonewlines',
                'preserve_formatting' => true,
            ]);
        } catch (DeeplException $e) {
            return ['ok' => false, 'reason' => 'API error: ' . $e->getMessage(), 'input' => $input, 'output' => ''];
        }

        $output = $response->firstText();

        if (trim($output) === '' ) {
            return ['ok' => false, 'reason' => 'empty translation', 'input' => $input, 'output' => $output];
        }
        if (trim($output) === trim($input)) {
            return ['ok' => false, 'reason' => 'translation echoed the input (separator survival unproven)', 'input' => $input, 'output' => $output];
        }

        $parts = explode($separator, $output);
        if (count($parts) !== count(self::CANARIES)) {
            return [
                'ok' => false,
                'reason' => sprintf('separator count mismatch: expected %d segments, got %d', count(self::CANARIES), count($parts)),
                'input' => $input,
                'output' => $output,
            ];
        }
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                return ['ok' => false, 'reason' => 'empty segment after split', 'input' => $input, 'output' => $output];
            }
            if (preg_match('/\p{L}/u', $part) !== 1) {
                return [
                    'ok' => false,
                    'reason' => 'letterless segment after split (misplaced separator)',
                    'input' => $input,
                    'output' => $output,
                ];
            }
        }

        return ['ok' => true, 'reason' => 'separator survived, all segments non-empty and lettered', 'input' => $input, 'output' => $output];
    }

    /**
     * Advisory check: does a two-line text keep its newline in the output
     * with split_sentences=nonewlines? Reported, not gating.
     */
    private function probeNewlinePreservation(string $target): bool
    {
        try {
            $response = $this->client->translate(["Hello there\nmy old friend"], $target, 'EN', [
                'split_sentences' => 'nonewlines',
                'preserve_formatting' => true,
            ]);
        } catch (DeeplException) {
            return false;
        }

        return str_contains($response->firstText(), "\n");
    }

    private function label(string $separator): string
    {
        return match ($separator) {
            "\n" => 'newline (\\n)',
            default => $separator,
        };
    }

    private function readCache(): ?array
    {
        if ($this->cacheFile === null || !is_file($this->cacheFile)) {
            return null;
        }

        $raw = file_get_contents($this->cacheFile);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['key_fingerprint'] ?? '') !== $this->keyFingerprint()) {
            return null;
        }
        // results probed under older acceptance rules are not trusted
        if ((int) ($data['format_version'] ?? 0) < self::CACHE_VERSION) {
            return null;
        }
        // and neither are results past the TTL (engine behavior drifts)
        $checkedAt = strtotime((string) ($data['checked_at'] ?? ''));
        if ($checkedAt === false || (time() - $checkedAt) > self::CACHE_TTL_SECONDS) {
            return null;
        }

        return $data;
    }

    private function writeCache(array $result): void
    {
        if ($this->cacheFile === null) {
            return;
        }

        $result['format_version'] = self::CACHE_VERSION;
        $result['key_fingerprint'] = $this->keyFingerprint();
        $dir = dirname($this->cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        // LOCK_EX: parallel sweep workers may probe and re-cache concurrently
        @file_put_contents($this->cacheFile, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    }

    /**
     * Non-reversible fingerprint prefix of the API key so cached probe
     * results are invalidated when the key changes.
     */
    private function keyFingerprint(): string
    {
        return $this->client->authKeyFingerprint();
    }
}
