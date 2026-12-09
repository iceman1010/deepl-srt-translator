<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Unit;

use DeeplSrtTranslator\LangCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LangCodesTest extends TestCase
{
    public function testMapsCommonIsoCodesToDeeplTargets(): void
    {
        self::assertSame('DE', LangCodes::target('de'));
        self::assertSame('SL', LangCodes::target('sl'));
        self::assertSame('FR', LangCodes::target('fr'));
        self::assertSame('EN-US', LangCodes::target('en'));
        self::assertSame('EN-US', LangCodes::target('en-us'));
        self::assertSame('PT-BR', LangCodes::target('pt'));
        self::assertSame('PT-PT', LangCodes::target('pt-pt'));
        self::assertSame('NB', LangCodes::target('nb'));
        self::assertSame('NB', LangCodes::target('no'));
    }

    #[DataProvider('targetInputProvider')]
    public function testAcceptsCaseAndSeparatorVariants(string $input, string $expected): void
    {
        self::assertSame($expected, LangCodes::target($input));
    }

    /**
     * @return list<array{string, string}>
     */
    public static function targetInputProvider(): array
    {
        return [
            ['DE', 'DE'],
            ['De', 'DE'],
            ['en_US', 'EN-US'],
            ['en_GB', 'EN-GB'],
            ['pt-BR', 'PT-BR'],
            ['SL', 'SL'],
            [' zh ', 'ZH'],
        ];
    }

    public function testAcceptsDeeplStyleTargetCodesDirectly(): void
    {
        self::assertSame('EN-US', LangCodes::target('EN-US'));
        self::assertSame('PT-PT', LangCodes::target('PT-PT'));
    }

    public function testAcceptsLanguageNamesViaLingua(): void
    {
        // English names
        self::assertSame('DE', LangCodes::target('German'));
        self::assertSame('FR', LangCodes::target('french'));
        self::assertSame('JA', LangCodes::target('japanese'));
        // native names
        self::assertSame('DE', LangCodes::target('Deutsch'));
        self::assertSame('NL', LangCodes::target('nederlands'));
        // same flexibility for the source language
        self::assertSame('DE', LangCodes::source('German'));
        self::assertSame('NL', LangCodes::source('nederlands'));
    }

    public function testRejectsUnresolvableLanguageStrings(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LangCodes::target('American English');
    }

    public function testRejectsUnsupportedTargetWithHelpfulMessage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unsupported target language "xx"');
        LangCodes::target('xx');
    }

    public function testSourceAutoReturnsNull(): void
    {
        self::assertNull(LangCodes::source(null));
        self::assertNull(LangCodes::source(''));
        self::assertNull(LangCodes::source('auto'));
        self::assertNull(LangCodes::source('AUTO'));
    }

    public function testSourceCollapsesRegionalVariantsToBase(): void
    {
        self::assertSame('EN', LangCodes::source('en'));
        self::assertSame('EN', LangCodes::source('en-US'));
        self::assertSame('EN', LangCodes::source('en-gb'));
        self::assertSame('PT', LangCodes::source('pt-BR'));
        self::assertSame('SL', LangCodes::source('sl'));
    }

    public function testSourceAcceptsDeeplStyleCodes(): void
    {
        self::assertSame('DE', LangCodes::source('DE'));
    }

    public function testRejectsUnsupportedSource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LangCodes::source('xx');
    }

    public function testIsSupportedSource(): void
    {
        self::assertTrue(LangCodes::isSupportedSource('en'));
        self::assertTrue(LangCodes::isSupportedSource('DE'));
        self::assertTrue(LangCodes::isSupportedSource('auto'));
        self::assertTrue(LangCodes::isSupportedSource(null));
        self::assertFalse(LangCodes::isSupportedSource('sr'));
        self::assertFalse(LangCodes::isSupportedSource('xx'));
        // source-style variants map onto the base code
        self::assertTrue(LangCodes::isSupportedSource('EN-GB'));
    }

    public function testBaseCodeComparesLanguages(): void
    {
        self::assertSame('EN', LangCodes::baseCode('EN-GB'));
        self::assertSame('PT', LangCodes::baseCode('pt-BR'));
    }

    public function testSupportedTargetsListIsSortedAndUnique(): void
    {
        $targets = LangCodes::supportedTargets();
        $sorted = $targets;
        sort($sorted);
        self::assertSame($sorted, $targets);
        self::assertSame(count($targets), count(array_unique($targets)));
        self::assertContains('EN-GB', $targets);
        self::assertContains('PT-PT', $targets);
    }
}
