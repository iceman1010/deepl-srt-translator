<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Script-anomaly detection: flags translated captions whose letters use a
 * script that is neither legitimate for the target language nor inherited
 * from the source caption.
 *
 * This exists because of live-observed DeepL behavior (en->nl #27, error
 * library example 027): an English medical fragment ("on an expanded tox
 * screen,") translated as a dangling cue with drug-test framing produced
 * the chimera "toxкологически" - Latin fused with Cyrillic. Reproduced
 * deterministically through the text endpoint on 2026-12-04; a
 * context-free retry of the isolated caption returns the clean
 * translation. See srt-translation-validator docs/knowledge/models/deepl.md
 * ("Script contamination").
 *
 * Out-of-context foreign script is a hard verdict failure in the validator
 * (policy 2026-11-17), so the pipeline must catch it before delivery:
 * anomalous captions are retried once without context, and survivors are
 * reported as warnings instead of silently shipping a file the validator
 * would reject.
 */
final class ScriptAnomaly
{
    /**
     * Scripts a target language's output legitimately contains, beyond
     * Latin (brand names, technical abbreviations - allowed in every
     * target). Keyed by DeepL base target code.
     */
    private const TARGET_SCRIPTS = [
        'AR' => ['Arabic'],
        'BG' => ['Cyrillic'],
        'EL' => ['Greek'],
        'JA' => ['Hiragana', 'Katakana', 'Han'],
        'KO' => ['Hangul', 'Han'],
        'RU' => ['Cyrillic'],
        'UK' => ['Cyrillic'],
        'ZH' => ['Han'],
    ];

    /**
     * Scripts the detector knows how to identify via PCRE Unicode script
     * properties. Everything else (punctuation, digits, symbols) is
     * scriptless and ignored - only letters are inspected.
     */
    private const KNOWN_SCRIPTS = [
        'Arabic', 'Armenian', 'Cyrillic', 'Georgian', 'Greek', 'Han',
        'Hangul', 'Hiragana', 'Hebrew', 'Katakana', 'Latin', 'Thai',
    ];

    /**
     * @return list<string> scripts allowed in output for this target
     */
    public static function allowedFor(string $baseCode): array
    {
        return array_values(array_unique([
            ...(self::TARGET_SCRIPTS[strtoupper($baseCode)] ?? []),
            'Latin',
        ]));
    }

    /**
     * First script in $text that is neither allowed for the target nor
     * inherited from the source caption. Returns null when clean.
     *
     * @param list<string> $allowed allowed script names for the target
     * @param string|null $sourceText the source caption (inheritance excuse:
     *        a script the source already used cannot be "out of context")
     * @return array{script: string, examples: string, letters: int}|null
     */
    public static function findAnomalous(string $text, array $allowed, ?string $sourceText = null): ?array
    {
        if (preg_match('/\p{L}/u', $text) !== 1) {
            return null;
        }

        foreach (self::KNOWN_SCRIPTS as $script) {
            if (in_array($script, $allowed, true)) {
                continue;
            }
            $letters = self::scriptLetters($text, $script);
            if ($letters === []) {
                continue;
            }
            if ($sourceText !== null && self::scriptLetters($sourceText, $script) !== []) {
                continue; // inherited from the source caption
            }

            return [
                'script' => $script,
                'examples' => implode(' ', array_slice($letters, 0, 8)),
                'letters' => count($letters),
            ];
        }

        return null;
    }

    /**
     * All letters of $text belonging to $script.
     *
     * @return list<string>
     */
    private static function scriptLetters(string $text, string $script): array
    {
        if (preg_match_all('/\p{' . $script . '}/u', $text, $m) === false) {
            return [];
        }

        return $m[0];
    }
}
