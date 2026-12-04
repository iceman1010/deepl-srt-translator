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

    private readonly int $maxTextsPerRequest;
    private readonly int $maxPayloadBytes;
    private readonly int $maxCuesPerJoinedChunk;

    /**
     * @param array{max_texts_per_request?: int, max_payload_bytes?: int, max_cues_per_joined_chunk?: int} $options
     */
    public function __construct(array $options = [])
    {
        $this->maxTextsPerRequest = max(1, (int) ($options['max_texts_per_request'] ?? self::MAX_TEXTS_PER_REQUEST));
        $this->maxPayloadBytes = max(2048, (int) ($options['max_payload_bytes'] ?? self::MAX_PAYLOAD_BYTES));
        // Live-measured against the DeepL engine: above roughly 30-40 joined
        // cues per batch it starts merging adjacent short captions across
        // separator boundaries (swallowing them), which forces a per-batch
        // fallback to multi mode. 30 keeps joined batches succeeding; a
        // failure only costs a bounded batch (blast-radius bound).
        $this->maxCuesPerJoinedChunk = max(1, (int) ($options['max_cues_per_joined_chunk'] ?? 30));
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
        $separatorCost = strlen($separator);
        $chunks = [];
        $current = [];
        $bytes = 0;

        foreach ($texts as $text) {
            $cost = strlen($text) + ($current === [] ? 0 : $separatorCost);
            if ($current !== [] && (count($current) >= $this->maxCuesPerJoinedChunk || $bytes + $cost + 64 > $this->maxPayloadBytes)) {
                $chunks[] = $current;
                $current = [];
                $bytes = 0;
                $cost = strlen($text);
            }
            $current[] = $text;
            $bytes += $cost;
        }

        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }
}
