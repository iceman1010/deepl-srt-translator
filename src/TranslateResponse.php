<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Typed result of one POST /v2/translate call.
 */
final class TranslateResponse
{
    /**
     * @param list<array{text: string, detected_source_language: ?string, billed_characters: ?int}> $translations
     */
    public function __construct(
        public readonly array $translations,
        public readonly int $billedCharacters,
        public readonly ?string $traceId,
    ) {
    }

    /**
     * @return list<string>
     */
    public function texts(): array
    {
        return array_map(static fn (array $translation): string => $translation['text'], $this->translations);
    }

    public function firstText(): string
    {
        return $this->translations[0]['text'] ?? '';
    }

    public function detectedSourceLanguage(): ?string
    {
        return $this->translations[0]['detected_source_language'] ?? null;
    }

    public function count(): int
    {
        return count($this->translations);
    }
}
