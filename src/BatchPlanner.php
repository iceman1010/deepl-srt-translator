<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Splits caption texts into API-safe batches.
 *
 * Hard limits from the DeepL API: at most 50 `text` parameters per request
 * and at most 128 KiB total request body. The planner budgets a smaller
 * text-only payload (default 96 KiB) and adds per-entry slack for the JSON
 * envelope, so the encoded request stays comfortably below the limit.
 *
 * A single text that alone exceeds the byte budget is still emitted as its
 * own chunk - the API (or a 413 response) decides whether it goes through.
 */
final class BatchPlanner
{
    public const MAX_TEXTS_PER_REQUEST = 50;
    public const MAX_PAYLOAD_BYTES = 98304; // 96 KiB of text (128 KiB hard limit minus envelope margin)

    /**
     * Character budget for joined chunks. Live evidence (2026-12-04,
     * en->es #127 hostile region, whole-file joins to 16KB):
     *
     *   ¶ fails from ~900 chars (100% of batches in hostile regions)
     *   § fails at 7784 chars
     *   ### (probe default since cache v4) clean 884-15994 chars, plus the
     *       uk->es and en->nl fragile pairs - the fragment canary caught
     *       nothing either (6 targets)
     *
     * 4000 chars is ~4x below ###'s lowest clean volume and ~4x above the
     * old 900-char stopgap: more in-batch context per request, still far
     * inside the proven envelope. The per-batch recovery (half-splits)
     * and multi fallback absorb residual content-specific failures.
     * ja/ko engines defeat every separator at volume - the probe returns
     * no separator there and the pipeline uses multi mode instead, so
     * this budget only ever applies to targets where a separator was
     * certified at >= this size.
     */
    public const MAX_CHARS_PER_JOINED_CHUNK = 4000;

    /**
     * Floor for the adaptive budget: when joined batches keep failing the
     * budget halves (4000 -> 2000 -> 1000 -> 500) but never below this -
     * at 500 chars the in-batch context is negligible and multi mode with
     * context is the better tool.
     */
    public const MIN_ADAPTIVE_BUDGET = 500;

    private readonly int $maxTextsPerRequest;
    private readonly int $maxPayloadBytes;
    private readonly int $maxCuesPerJoinedChunk;
    private readonly int $maxCharsPerJoinedChunk;

    /**
     * @param array{max_texts_per_request?: int, max_payload_bytes?: int, max_cues_per_joined_chunk?: int, max_chars_per_joined_chunk?: int} $options
     */
    public function __construct(array $options = [])
    {
        $this->maxTextsPerRequest = max(1, (int) ($options['max_texts_per_request'] ?? self::MAX_TEXTS_PER_REQUEST));
        $this->maxPayloadBytes = max(2048, (int) ($options['max_payload_bytes'] ?? self::MAX_PAYLOAD_BYTES));
        // Cue-count ceiling as a secondary guard (an 80-cue batch of very
        // short cues stays bounded even though the char budget would allow
        // more); the character budget below is what binds on normal
        // dialogue.
        $this->maxCuesPerJoinedChunk = max(1, (int) ($options['max_cues_per_joined_chunk'] ?? 80));
        $this->maxCharsPerJoinedChunk = max(64, (int) ($options['max_chars_per_joined_chunk'] ?? self::MAX_CHARS_PER_JOINED_CHUNK));
    }

    /**
     * Batch texts for the multi-text request mode (`text[]` array).
     *
     * @param list<string> $texts
     * @return list<list<string>>
     */
    public function planMulti(array $texts): array
    {
        $chunks = [];
        $current = [];
        $bytes = 0;

        foreach ($texts as $text) {
            $cost = strlen($text) + 16; // 16 B: JSON quotes, comma, escape slack
            if ($current !== [] && (count($current) >= $this->maxTextsPerRequest || $bytes + $cost > $this->maxPayloadBytes)) {
                $chunks[] = $current;
                $current = [];
                $bytes = 0;
            }
            $current[] = $text;
            $bytes += $cost;
        }

        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * Batch texts for the joined mode (texts are later fused with a separator
     * into a single `text` value). Chunks are additionally capped by cue
     * count so a separator failure only falls back for a bounded batch.
     *
     * @param list<string> $texts
     * @return list<list<string>>
     */
    public function planJoined(array $texts, string $separator): array
    {
        $separatorBytes = strlen($separator);
        $separatorChars = mb_strlen($separator);
        $chunks = [];
        $current = [];
        $bytes = 0;
        $chars = 0;

        foreach ($texts as $text) {
            $textBytes = strlen($text);
            $textChars = mb_strlen($text);
            $sepBytes = $current === [] ? 0 : $separatorBytes;
            $sepChars = $current === [] ? 0 : $separatorChars;
            $cost = $textBytes + $sepBytes;
            if ($current !== [] && (
                count($current) >= $this->maxCuesPerJoinedChunk
                || $chars + $textChars + $sepChars > $this->maxCharsPerJoinedChunk
                || $bytes + $cost + 64 > $this->maxPayloadBytes
            )) {
                $chunks[] = $current;
                $current = [];
                $bytes = 0;
                $chars = 0;
                $cost = $textBytes;
                $sepChars = 0;
            }
            $current[] = $text;
            $bytes += $cost;
            $chars += $textChars + $sepChars;
        }

        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }
}
