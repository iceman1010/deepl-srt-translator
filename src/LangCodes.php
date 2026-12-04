<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Maps common subtitle-language codes (ISO 639-1, BCP-47-ish) to DeepL API
 * language codes and validates them.
 *
 * DeepL specifics:
 *  - target_lang requires regional variants for English and Portuguese
 *    (EN-GB / EN-US, PT-BR / PT-PT); "EN"/"PT" are not valid targets.
 *  - source_lang accepts the base codes (EN, PT) and may be omitted entirely
 *    ("auto") so DeepL detects the language per request.
 *
 * The map is a conservative static snapshot; run the CLI `languages` command
 * to query the live list from GET /v3/languages for anything exotic.
 */
final class LangCodes
{
    /**
     * DeepL target languages (uppercase codes as accepted by the API).
     */
    private const TARGETS = [
        'ar' => 'AR', 'bg' => 'BG', 'cs' => 'CS', 'da' => 'DA', 'de' => 'DE', 'el' => 'EL',
        'en' => 'EN-GB', 'en-gb' => 'EN-GB', 'en-us' => 'EN-US',
        'es' => 'ES', 'et' => 'ET', 'fi' => 'FI', 'fr' => 'FR', 'hu' => 'HU', 'id' => 'ID',
        'it' => 'IT', 'ja' => 'JA', 'ko' => 'KO', 'lt' => 'LT', 'lv' => 'LV',
        'nb' => 'NB', 'no' => 'NB', 'nl' => 'NL', 'pl' => 'PL',
        'pt' => 'PT-BR', 'pt-br' => 'PT-BR', 'pt-pt' => 'PT-PT',
        'ro' => 'RO', 'ru' => 'RU', 'sk' => 'SK', 'sl' => 'SL', 'sv' => 'SV',
        'tr' => 'TR', 'uk' => 'UK', 'zh' => 'ZH', 'zh-cn' => 'ZH', 'zh-hans' => 'ZH', 'zh-sg' => 'ZH',
    ];

    /**
     * DeepL source languages: base codes only (regional variants collapse).
     */
    private const SOURCES = [
        'ar' => 'AR', 'bg' => 'BG', 'cs' => 'CS', 'da' => 'DA', 'de' => 'DE', 'el' => 'EL',
        'en' => 'EN', 'en-gb' => 'EN', 'en-us' => 'EN',
        'es' => 'ES', 'et' => 'ET', 'fi' => 'FI', 'fr' => 'FR', 'hu' => 'HU', 'id' => 'ID',
        'it' => 'IT', 'ja' => 'JA', 'ko' => 'KO', 'lt' => 'LT', 'lv' => 'LV',
        'nb' => 'NB', 'no' => 'NB', 'nl' => 'NL', 'pl' => 'PL',
        'pt' => 'PT', 'pt-br' => 'PT', 'pt-pt' => 'PT',
        'ro' => 'RO', 'ru' => 'RU', 'sk' => 'SK', 'sl' => 'SL', 'sv' => 'SV',
        'tr' => 'TR', 'uk' => 'UK', 'zh' => 'ZH', 'zh-cn' => 'ZH', 'zh-hans' => 'ZH',
    ];

    /**
     * Normalize and validate a target language code.
     *
     * @throws \InvalidArgumentException when the language is not supported
     */
    public static function target(string $code): string
    {
        $normalized = self::normalize($code);
        if (isset(self::TARGETS[$normalized])) {
            return self::TARGETS[$normalized];
        }

        // allow callers that already pass DeepL-style codes ("DE", "EN-GB")
        $upper = strtoupper($normalized);
        if (in_array($upper, self::TARGETS, true)) {
            return $upper;
        }

        throw new \InvalidArgumentException(sprintf(
            "unsupported target language \"%s\". Supported: %s. Run the `languages` command for the live list.",
            $code,
            implode(' ', array_unique(array_values(self::TARGETS))),
        ));
    }

    /**
     * Normalize and validate a source language code.
     * Returns null for "auto"/empty (let DeepL detect).
     *
     * @throws \InvalidArgumentException when the language is not supported
     */
    public static function source(?string $code): ?string
    {
        if ($code === null || trim($code) === '' || strcasecmp(trim($code), 'auto') === 0) {
            return null;
        }

        $normalized = self::normalize($code);
        if (isset(self::SOURCES[$normalized])) {
            return self::SOURCES[$normalized];
        }

        $upper = strtoupper($normalized);
        if (in_array($upper, array_unique(array_values(self::SOURCES)), true)) {
            return $upper;
        }

        throw new \InvalidArgumentException(sprintf(
            "unsupported source language \"%s\". Supported: %s (or \"auto\").",
            $code,
            implode(' ', array_unique(array_values(self::SOURCES))),
        ));
    }

    public static function isSupportedTarget(string $code): bool
    {
        try {
            self::target($code);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public static function isSupportedSource(?string $code): bool
    {
        try {
            self::source($code);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Base code (first two letters, uppercase) used for same-language checks.
     */
    public static function baseCode(string $deeplCode): string
    {
        return strtoupper(substr($deeplCode, 0, 2));
    }

    /**
     * @return list<string> all valid DeepL target codes, sorted
     */
    public static function supportedTargets(): array
    {
        $codes = array_unique(array_values(self::TARGETS));
        sort($codes);

        return $codes;
    }

    private static function normalize(string $code): string
    {
        $code = trim($code);
        $code = str_replace('_', '-', $code);

        return strtolower($code);
    }
}
