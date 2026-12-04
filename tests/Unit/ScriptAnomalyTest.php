<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Unit;

use DeeplSrtTranslator\ScriptAnomaly;
use PHPUnit\Framework\TestCase;

final class ScriptAnomalyTest extends TestCase
{
    public function testAllowedScriptsPerTarget(): void
    {
        // Latin targets: Latin only (brand names allowed everywhere)
        self::assertSame(['Latin'], ScriptAnomaly::allowedFor('NL'));
        self::assertSame(['Latin'], ScriptAnomaly::allowedFor('de'));
        // Cyrillic targets
        self::assertSame(['Cyrillic', 'Latin'], ScriptAnomaly::allowedFor('RU'));
        // Japanese mixes three scripts + Latin
        self::assertSame(['Hiragana', 'Katakana', 'Han', 'Latin'], ScriptAnomaly::allowedFor('JA'));
        // Korean: Hangul + Han + Latin
        self::assertSame(['Hangul', 'Han', 'Latin'], ScriptAnomaly::allowedFor('KO'));
        // unknown code falls back to Latin
        self::assertSame(['Latin'], ScriptAnomaly::allowedFor('XX'));
    }

    public function testDetectsCrossScriptChimera(): void
    {
        // the live en->nl #27 artifact
        $hit = ScriptAnomaly::findAnomalous('van een uitgebreid toxкологически onderzoek,', ['Latin']);

        self::assertNotNull($hit);
        self::assertSame('Cyrillic', $hit['script']);
        self::assertSame(11, $hit['letters']);
        self::assertStringContainsString('к', $hit['examples']);
    }

    public function testJapanesePunctuationIsNotAnomalous(): void
    {
        // live it->ja regression (2026-12-04): \p{Hangul} (and every CJK
        // script property) also matches Script=Common punctuation on
        // current PCRE builds, so every ja caption containing 、。「」・ was
        // flagged as "Hangul characters unexpected for JA" and retried
        // context-free - 705 billed retries on one file. Punctuation is
        // scriptless; only letters may be anomalous.
        self::assertNull(ScriptAnomaly::findAnomalous('それで、今日はどうする?。', ['Hiragana', 'Katakana', 'Han']));
        self::assertNull(ScriptAnomaly::findAnomalous('「確認」・「実行」', ['Hiragana', 'Katakana', 'Han']));
        self::assertNull(ScriptAnomaly::findAnomalous('、。「」・', ['Hangul', 'Han']));
    }

    public function testInheritedScriptIsNotAnomalous(): void
    {
        // the source caption already used Cyrillic (e.g. a quoted Russian
        // word) - the same characters in the output are in context
        $hit = ScriptAnomaly::findAnomalous(
            'van een uitgebreid toxкологически onderzoek,',
            ['Latin'],
            'on an expanded токсикологически screen,',
        );

        self::assertNull($hit);
    }

    public function testJapaneseOutputMayContainLatinAndHan(): void
    {
        $allowed = ScriptAnomaly::allowedFor('JA');
        self::assertNull(ScriptAnomaly::findAnomalous('TOXスクリーンの結果待ち', $allowed));
        self::assertNull(ScriptAnomaly::findAnomalous('Waiting for the tox screen', $allowed));
    }

    public function testExpectedScriptIsNotAnomalousForItsOwnTarget(): void
    {
        self::assertNull(ScriptAnomaly::findAnomalous('привет, как дела', ScriptAnomaly::allowedFor('RU')));
        self::assertNull(ScriptAnomaly::findAnomalous('gewoon Nederlandse tekst', ScriptAnomaly::allowedFor('NL')));
    }

    public function testGreekInLatinOutputIsAnomalous(): void
    {
        $hit = ScriptAnomaly::findAnomalous('das Ergebnis der Σχόλια', ScriptAnomaly::allowedFor('DE'));

        self::assertNotNull($hit);
        self::assertSame('Greek', $hit['script']);
    }

    public function testTextWithoutLettersIsNeverAnomalous(): void
    {
        self::assertNull(ScriptAnomaly::findAnomalous('123 ... !?', ['Latin']));
        self::assertNull(ScriptAnomaly::findAnomalous('', ['Latin']));
    }
}
