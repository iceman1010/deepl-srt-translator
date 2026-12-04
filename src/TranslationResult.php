<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Immutable result/summary of one translation run.
 *
 * Available properties (read via ->name, listed in toArray()):
 *  - mode, separator                effective translation strategy
 *  - input_file, output_file, format
 *  - target_language, source_language (declared), detected_source_languages (observed)
 *  - cues_total, cues_translated, cues_dropped_empty, cues_identical (after retry)
 *  - requests, requests_fallback, batches
 *  - source_characters (own count), billed_characters (DeepL's count)
 *  - elapsed_seconds, warnings
 */
final class TranslationResult
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        private readonly array $data,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function __get(string $name): mixed
    {
        return $this->data[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->data[$name]);
    }
}
