<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Maps common subtitle-language codes (ISO 639-1, BCP-47-ish) to DeepL API
 * language codes and validates them.
 *
 * DeepL specifics:
 *  - target_lang requires regional variants for English and Portuguese
 *    ("EN-US / EN-GB, PT-BR / PT-PT); "EN"/"PT" are not valid targets.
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
        'en' => 'EN-US', 'en-gb' => 'EN-GB', 'en-us' => 'EN-US',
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

        // flexible fallback via whitecube/lingua: language names ("German"),
        // native names ("Deutsch"), unusual spellings. First try the
        // canonical W3C form against the snapshot ...
        $canonical = self::linguaCanonical($normalized);
        if ($canonical !== null && isset(self::TARGETS[$canonical])) {
            return self::TARGETS[$canonical];
        }

        // ... then the ISO-639-3 code: DeepL's newer target languages use
        // exactly those lowercase three-letter codes ("ace"); macro-language
        // results like "zho + 13" collapse to their base code
        if ($canonical !== null) {
            try {
                $iso3 = strtolower(trim(explode(' +', (string) \WhiteCube\Lingua\Service::create($normalized)->toISO_639_3())[0]));
                if (preg_match('/^[a-z]{3}$/', $iso3) === 1) {
                    return $iso3;
                }
            } catch (\Throwable) {
                // fall through to the error below
            }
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

        // flexible fallback via whitecube/lingua: names and native names
        // ("German", "nederlands") resolved to their canonical code first
        $canonical = self::linguaCanonical($normalized);
        if ($canonical !== null && isset(self::SOURCES[$canonical])) {
            return self::SOURCES[$canonical];
        }

        throw new \InvalidArgumentException(sprintf(
            "unsupported source language \"%s\". Supported: %s (or \"auto\").",
            $code,
            implode(' ', array_unique(array_values(self::SOURCES))),
        ));
    }

    /**
     * Best-effort canonicalization through whitecube/lingua: accepts language
     * names ("German"), native names ("Deutsch"), W3C/BCP-47 strings and
     * PHP locale strings. Returns a normalized snapshot lookup key
     * (lowercase, dashes) or null when Lingua cannot identify the input.
     */
    private static function linguaCanonical(string $code): ?string
    {
        try {
            $canonical = self::normalize((string) \WhiteCube\Lingua\Service::create($code)->toW3C());
        } catch (\Throwable) {
            return null;
        }

        return $canonical !== '' ? $canonical : null;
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
