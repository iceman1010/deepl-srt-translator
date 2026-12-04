<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Compatibility bridge over mantas-done/subtitles.
 *
 * Supports both lines of the "^0.3.10 || ^1.0" constraint:
 *  - 0.3.x: static API (Subtitles::load / loadString), classmap autoload,
 *    no content sniffing, keeps empty-text cues, no strict mode.
 *  - 1.x:  instance/static loadFromFile / loadFromString(content detection),
 *    sanitizes input (drops empty cues, merges same-start cues) and offers
 *    a strict mode that throws UserException on damaged uploads.
 *
 * Both versions share the exact same internal format:
 *   list<array{start: float, end: float, lines: list<string>}>
 *
 * The bridge detects the installed version at runtime via method_exists()
 * and exposes one normalized API for both.
 */
final class SubtitlesBridge
{
    private const SUBTITLES_CLASS = '\Done\Subtitles\Subtitles';

    /**
     * "1.x" or "0.3.x" of the installed mantas-done/subtitles package.
     */
    public static function libraryVersion(): string
    {
        self::assertAvailable();

        return method_exists(self::SUBTITLES_CLASS, 'loadFromString') ? '1.x' : '0.3.x';
    }

    public static function isLegacy(): bool
    {
        return self::libraryVersion() === '0.3.x';
    }

    /**
     * Load a subtitle file into the normalized internal format.
     *
     * @return list<array{start: float, end: float, lines: list<string>}>
     * @throws SubtitleParseException
     */
    public function load(string $path): array
    {
        if (!is_file($path)) {
            throw new SubtitleParseException("subtitle file not found: {$path}");
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new SubtitleParseException("cannot read subtitle file: {$path}");
        }
        $format = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $this->loadFromString($content, $format !== '' ? $format : null);
    }

    /**
     * Load subtitle content from a string.
     *
     * @param string|null $format format hint ("srt", "vtt", ...). Required on
     *                             0.3.x for non-SRT content; sniffed when null.
     * @return list<array{start: float, end: float, lines: list<string>}}>
     * @throws SubtitleParseException
     */
    public function loadFromString(string $content, ?string $format = null): array
    {
        self::assertAvailable();

        $content = self::stripMarkupTags($content);

        try {
            if (method_exists(self::SUBTITLES_CLASS, 'loadFromString')) {
                /** @var \Done\Subtitles\Subtitles $subtitles */
                $subtitles = \Done\Subtitles\Subtitles::loadFromString($content, false);
            } else {
                $format = $format ?? self::sniffFormat($content);
                /** @var \Done\Subtitles\Subtitles $subtitles */
                $subtitles = \Done\Subtitles\Subtitles::loadString($content, $format);
            }
        } catch (\Exception $e) {
            throw new SubtitleParseException('subtitle parse failed: ' . $e->getMessage(), 0, $e);
        }

        return self::normalizeInternal($subtitles->getInternalFormat() ?? [], false);
    }

    /**
     * Write the internal format to a file. Empty-text cues are dropped so
     * the output is always a strictly well-formed subtitle file.
     *
     * @param list<array{start: float, end: float, lines: list<string>}} $internal
     * @throws SubtitleParseException
     */
    public function save(array $internal, string $path, ?string $format = null): void
    {
        if ($format === null) {
            $format = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        }
        $content = $this->content($internal, $format !== '' ? $format : 'srt');

        if (file_put_contents($path, $content) === false) {
            throw new SubtitleParseException("cannot write subtitle file: {$path}");
        }
    }

    /**
     * Render the internal format to file content.
     *
     * @param list<array{start: float, end: float, lines: list<string>}} $internal
     * @throws SubtitleParseException
     */
    public function content(array $internal, string $format): string
    {
        self::assertAvailable();

        $class = self::SUBTITLES_CLASS;
        try {
            /** @var \Done\Subtitles\Subtitles $subtitles */
            $subtitles = new $class();
            $subtitles->setInternalFormat(self::normalizeInternal($internal, true));

            return (string) $subtitles->content(strtolower(trim($format, '.')));
        } catch (\Exception $e) {
            throw new SubtitleParseException('subtitle render failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * VTT is the only format sniffed without a hint (0.3.x needs an
     * extension and has no content detection). Everything else defaults
     * to SRT, which covers the production traffic of this kit.
     */
    private static function sniffFormat(string $content): string
    {
        return preg_match('/^\xEF\xBB\xBF?\s*WEBVTT/i', ltrim($content)) === 1 ? 'vtt' : 'srt';
    }

    /**
     * Remove markup tags BEFORE the reader library parses the content.
     * The library strips unattributed tags (<i>, <b>) but only partially
     * handles tags with attributes: live traffic (#042 uk->es, 2026-12-04)
     * showed '<font color=#00FF00>' losing its '<font ' while leaking
     * 'color=#00FF00>' into the translation payload - the engine then
     * copied that garbage into 10 translated captions, and '#' remnants
     * corrupted ### separator joins at every batch size.
     *
     * Only '<' followed by a letter opens a tag here: '<3', '<-', 'a < b'
     * in dialogue text are untouched. Timing lines contain no '<'.
     */
    private static function stripMarkupTags(string $content): string
    {
        $stripped = preg_replace('/<\/?[A-Za-z][^>]*>/', '', $content);

        return $stripped ?? $content;
    }

    /**
     * @param array<int, mixed> $internal
     * @return list<array{start: float, end: float, lines: list<string>}>
     */
    private static function normalizeInternal(array $internal, bool $dropEmptyBlocks): array
    {
        $normalized = [];
        foreach ($internal as $block) {
            if (!is_array($block) || !isset($block['start'], $block['end'])) {
                continue;
            }

            $lines = [];
            foreach ((array) ($block['lines'] ?? []) as $line) {
                if (is_string($line) && trim($line) !== '') {
                    $lines[] = trim($line);
                }
            }

            if ($lines === [] && $dropEmptyBlocks) {
                continue;
            }

            $normalized[] = [
                'start' => (float) $block['start'],
                'end' => (float) $block['end'],
                'lines' => $lines,
            ];
        }

        return $normalized;
    }

    private static function assertAvailable(): void
    {
        if (!class_exists(self::SUBTITLES_CLASS)) {
            throw new SubtitleParseException('mantas-done/subtitles is not installed - run "composer install" first');
        }
    }
}
