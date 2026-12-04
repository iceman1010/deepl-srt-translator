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
    private const CACHE_VERSION = 4; // 4: volume leg added to probe, evidence-based candidate order (2026-12-04)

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
    /**
     * Probe candidates in preference order. The first candidate that
     * survives BOTH live canaries for all probe targets wins:
     *
     *   1. fragment canary  - 5 sentence fragments (small size, mid-sentence
     *      cue boundaries, the classic SDH pattern)
     *   2. volume canary    - ~60 lines of varied dialogue at ~3300 chars,
     *      the operating size of joined batches
     *
     * Both legs are required: separators fail in opposite directions at
     * the two scales (2026-12-04 live sweeps).
     *
     * Evidence per candidate:
     *
     *   ###   multi-char token, hardest to swallow: fragment canary clean on
     *         6 targets, real hostile content clean 884-15994 chars (en->es
     *         #127 whole-file), uk->es and en->nl fragile pairs clean. BUT
     *         eaten by ja/ko engines at >= ~900 chars (full-width conversion)
     *   §     clean to 5829 chars on hostile content, merged at 7784 - use
     *         as fallback; probe's volume leg catches it per target
     *   ⁋     like §
     *   |     eaten by the ES fragment canary (cues merge across pipes)
     *   ¶     paragraph mark: passes fragments, but merges adjacent cues on
     *         real dialogue from ~900 chars (en->es, 100% of batches in
     *         hostile regions) and is catastrophic on ja/ko (-6..-30 per
     *         batch) - each failure re-bills the batch via recovery, so ¶
     *         is the most expensive choice despite identical billing
     *   \n    structurally preserved, but engines ADD newlines to CJK
     *         output at volume (+1..+3); also flattens cue-internal
     *         newlines in joined mode - last resort
     *
     * ␟ was removed: eaten by the fragment canary on every tested target.
     */
    public const CANDIDATES = ['###', '§', '⁋', '|', '¶', "\n"];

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

    /**
     * Volume canary: varied dialogue at joined-batch operating size. The
     * fragment canary above cannot see volume-driven separator loss - the
     * ¶ failures on real content start around ~900 chars while the tiny
     * canary passes - so a candidate must ALSO survive this batch-sized
     * leg. Lines are deliberately varied (length, mood, structure):
     * repetitive blocks do not reproduce the engine's merging behaviour.
     */
    private const VOLUME_CANARIES = [
        'You are not going to believe what happened at the office today.',
        'I told them twice, and they still sent the wrong invoice.',
        'Can you pass me the file from the top shelf?',
        'The train leaves at six, so we have plenty of time.',
        'Do not touch that button until I say so.',
        'My neighbor adopted a dog that barks at absolutely everything.',
        'We should have left an hour ago, and the taxi is not here yet.',
        'She writes better reports than anyone in the department.',
        'Where did you put the spare keys to the garden shed?',
        'The coffee machine on the third floor is broken again.',
        'I have never seen the sea so calm in the middle of winter.',
        'He promised to call the moment the results arrived.',
        'Turn left at the church and follow the road until the river.',
        'This is the best meal I have had in a very long time.',
        'They cancelled the meeting without telling anyone.',
        'How much does it cost to repair a cracked windscreen?',
        'The children planted tomatoes in the small garden behind school.',
        'Nobody expected the storm to arrive that early in the season.',
        'Please switch your phone to silent before the performance starts.',
        'I read the whole novel on the flight to Lisbon.',
        'The bakery on the corner sells out before nine most mornings.',
        'Do you remember the name of the hotel near the old bridge?',
        'His explanation was confusing, but nobody dared to ask twice.',
        'The committee will announce its decision next Tuesday.',
        'Watch your step, the pavement is covered with ice.',
        'She has been teaching chemistry for almost thirty years.',
        'We moved the furniture around and the room feels much bigger.',
        'The courier left the parcel with the woman downstairs.',
        'It takes roughly forty minutes to walk from here to the harbour.',
        'Stop the car, I think I dropped my wallet at the petrol station.',
        'The museum closes early on Mondays during the winter months.',
        'He fixed the leaking tap without a single tool.',
        'Are you sure this is the right platform for the midnight train?',
        'The agency sent three candidates and hired none of them.',
        'The recipe uses twice as much butter as mine does.',
        'They rebuilt the pier after the storm destroyed it.',
        'I would rather stay home and cook than queue for a table.',
        'The lights in the stairwell have been flickering all week.',
        'Give me five minutes to change, and we can leave.',
        'The library extended its opening hours for the exam period.',
        'Nobody answered, so I left a message on the answering machine.',
        'The ferry to the islands runs twice a day in summer.',
        'She apologised, but she did not explain why she was late.',
        'Our team lost the final match in the last minute.',
        'Do not forget to water the plants while we are away.',
        'The architect presented three plans, and the council chose the cheapest.',
        'He turned the radio on and listened to the news in silence.',
        'The market is quieter on Fridays than on Saturdays.',
        'Everything tastes better when somebody else does the cooking.',
        'The lift broke down between the second and third floor.',
        'We printed two hundred posters and distributed them this morning.',
        'Her voice sounded different on the phone than in person.',
        'The dog waited by the door until the whole family came home.',
        'Take the shortcut through the park, it saves ten minutes.',
        'The power cut lasted three hours and spoiled everything in the fridge.',
        'They filmed the entire scene in a single afternoon.',
        'I checked the timetable twice, but the bus still never came.',
        'The new manager wants the reports before eight in the morning.',
        'Softly, she closed the door behind the last visitor.',
        'How long does the exam take, and can we leave early if we finish?',
        'The fishermen returned before dawn with a full cargo.',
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
        // array_key_exists, not isset: no-survivor results (null
        // separator) are cached too
        if ($data === null || !array_key_exists('separator', $data)) {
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
     * @param list<string>|null $candidates candidate subset to probe
     *                      (per-file content collision filtering); a cached
     *                      separator outside this subset does not count as a
     *                      hit - the cache is re-probed for the subset
     * @return array{separator: ?string, checked_at: string, targets: list<string>, details: array, newlines_preserved: bool}
     */
    public function probe(array $targets = [], bool $force = false, ?array $candidates = null, bool $probeAll = false): array
    {
        $targets = $targets !== [] ? array_values($targets) : self::DEFAULT_TARGETS;
        $candidates = $candidates !== null && $candidates !== [] ? array_values($candidates) : self::CANDIDATES;

        if (!$force) {
            $cached = $this->readCache();
            // array_key_exists, not isset: no-survivor results (null
            // separator) are cached too, and isset(null) is false
            if ($cached !== null && ($cached['targets'] ?? null) === $targets && array_key_exists('separator', $cached)
                && in_array($cached['separator'] ?? '', $candidates, true)) {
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

        // Cache no-survivor results too, but never API-error runs (a
        // transient outage must not pin a target to multi for the TTL).
        // ja/ko defeat every separator at volume, so without this every
        // ja/ko file re-paid the whole probe (~7-12 requests).
        $probeHitApiError = $this->detailsHitApiError($details);
        if ($separator !== null || ($details !== [] && !$probeHitApiError)) {
            $this->writeCache($result);
        }

        return $result;
    }

    /**
     * True when at least one candidate failed with an API error (as
     * opposed to a genuine separator-survival failure).
     *
     * @param array<string, mixed> $details
     */
    private function detailsHitApiError(array $details): bool
    {
        foreach ($details as $candidate) {
            foreach ((array) ($candidate['targets'] ?? []) as $result) {
                if (str_contains((string) ($result['reason'] ?? ''), 'API error')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{ok: bool, reason: string, input: string, output: string}
     */
    private function probeCandidate(string $separator, string $target): array
    {
        $fragment = $this->probeSeparatorSurvival($separator, $target, self::CANARIES);
        if (!$fragment['ok']) {
            return $fragment;
        }

        // fragment survived - now certify the candidate at joined-batch
        // operating size (a separator can behave perfectly on fragments
        // and still lose cues at volume, per the 2026-12-04 sweeps)
        $volume = $this->probeSeparatorSurvival($separator, $target, self::VOLUME_CANARIES);
        if (!$volume['ok']) {
            return [
                'ok' => false,
                'reason' => 'fragment canary passed but volume canary failed: ' . $volume['reason'],
                'input' => $volume['input'],
                'output' => $volume['output'],
            ];
        }

        return ['ok' => true, 'reason' => 'fragment and volume canaries passed', 'input' => $fragment['input'], 'output' => $fragment['output']];
    }

    /**
     * @param list<string> $lines
     * @return array{ok: bool, reason: string, input: string, output: string}
     */
    private function probeSeparatorSurvival(string $separator, string $target, array $lines): array
    {
        $joined = implode($separator, $lines);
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
        if (count($parts) !== count($lines)) {
            return [
                'ok' => false,
                'reason' => sprintf(
                    'separator count mismatch: expected %d segments, got %d (%s chars joined)',
                    count($lines),
                    count($parts),
                    mb_strlen($input),
                ),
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

        return ['ok' => true, 'reason' => sprintf('separator survived (%d segments, %s chars)', count($lines), mb_strlen($input)), 'input' => $input, 'output' => $output];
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
