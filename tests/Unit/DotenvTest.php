<?php

declare(strict_types=1);

namespace DeeplSrtTranslator\Tests\Unit;

use DeeplSrtTranslator\Dotenv;
use PHPUnit\Framework\TestCase;

final class DotenvTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = __DIR__ . '/.tmp-dotenv';
        if (!is_dir($this->tmpDir)) {
            mkdir($this->tmpDir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    private function envPath(string $name): string
    {
        return $this->tmpDir . '/' . $name;
    }

    public function testParsesPlainQuotedAndCommentedValues(): void
    {
        $path = $this->envPath('basic.env');
        file_put_contents($path, implode("\n", [
            '# leading comment',
            'DEEPL_API_KEY=abc123',
            'DEEPL_HOST="api.example.com"',
            "DEEPL_NOTE='taken \\n literally'",
            'DEEPL_TIMEOUT=30 # inline comment',
            '',
            'QUOTED_ESCAPES="line1\\nline2"',
        ]));

        $vars = Dotenv::load($path);

        self::assertSame('abc123', $vars['DEEPL_API_KEY']);
        self::assertSame('api.example.com', $vars['DEEPL_HOST']);
        self::assertSame('taken \\n literally', $vars['DEEPL_NOTE']);
        self::assertSame('30', $vars['DEEPL_TIMEOUT']);
        self::assertSame("line1\nline2", $vars['QUOTED_ESCAPES']);
    }

    public function testRealEnvironmentWinsOverDotenv(): void
    {
        $name = 'DEEPL_TEST_EXISTING_' . mt_rand(100, 999);
        putenv($name . '=from-environment');
        putenv('DEEPL_TEST_OVERWRITE=before');

        $path = $this->envPath('precedence.env');
        file_put_contents($path, "{$name}=from-file\nDEEPL_TEST_OVERWRITE=after\n");

        Dotenv::load($path);

        // variables that already exist in the environment keep their value
        self::assertSame('from-environment', getenv($name));
        self::assertSame('before', getenv('DEEPL_TEST_OVERWRITE'));

        putenv($name);
        putenv('DEEPL_TEST_OVERWRITE');
    }

    public function testLoadMissingFileReturnsEmptyArray(): void
    {
        self::assertSame([], Dotenv::load($this->envPath('does-not-exist.env')));
    }

    public function testFindReturnsFirstExistingCandidate(): void
    {
        $existing = $this->envPath('find.env');
        file_put_contents($existing, 'X=1');

        self::assertSame($existing, Dotenv::find([$this->envPath('no.env'), $existing]));
        self::assertNull(Dotenv::find([$this->envPath('no.env')]));
    }

    public function testSkipsMalformedLines(): void
    {
        $path = $this->envPath('malformed.env');
        file_put_contents($path, "BROKEN LINE WITHOUT EQUALS\n1234START=bad\nGOOD=1\n");

        $vars = Dotenv::load($path);

        self::assertSame(['GOOD' => '1'], $vars);
    }
}
