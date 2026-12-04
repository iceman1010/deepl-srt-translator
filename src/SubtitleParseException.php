<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Raised when a subtitle file cannot be parsed, normalized or written
 * through the mantas-done/subtitles bridge.
 */
final class SubtitleParseException extends \RuntimeException
{
}
