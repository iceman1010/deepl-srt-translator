<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Append-only journal of billed DeepL requests (one JSON object per line),
 * so development and production runs can be accounted per day and in
 * total: {"ts":"...","billed_characters":123,"target":"ES","source":"UK","texts":30}.
 *
 * Writes are best-effort: a journal that cannot be written never fails a
 * translation.
 */
final class UsageJournal
{
    public function __construct(private readonly string $path)
    {
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Record one billed request. Never throws.
     */
    public function record(int $billedCharacters, string $targetLang, ?string $sourceLang, int $texts, ?\DateTimeImmutable $at = null): void
    {
        $entry = [
            'ts' => ($at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            'billed_characters' => $billedCharacters,
            'target' => $targetLang,
            'source' => $sourceLang,
            'texts' => $texts,
        ];
        try {
            $dir = dirname($this->path);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents(
                $this->path,
                json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n",
                FILE_APPEND | LOCK_EX,
            );
        } catch (\Throwable) {
            // accounting must never break a translation
        }
    }

    /**
     * Aggregate the journal: requests and billed characters, in total and
     * bucketed per UTC day. Malformed lines are skipped.
     *
     * @return array{total: array{requests: int, characters: int}, days: array<string, array{requests: int, characters: int}>}
     */
    public static function summarize(string $path, ?\DateTimeImmutable $since = null, ?\DateTimeImmutable $until = null): array
    {
        $total = ['requests' => 0, 'characters' => 0];
        $days = [];

        if (!is_file($path)) {
            return ['total' => $total, 'days' => $days];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return ['total' => $total, 'days' => $days];
        }

        foreach ($lines as $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || !isset($entry['ts'], $entry['billed_characters'])) {
                continue;
            }
            $ts = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, (string) $entry['ts']);
            if ($ts === false) {
                continue;
            }
            if ($since !== null && $ts < $since) {
                continue;
            }
            if ($until !== null && $ts > $until) {
                continue;
            }

            $chars = max(0, (int) $entry['billed_characters']);
            $day = $ts->format('Y-m-d');
            $days[$day] ??= ['requests' => 0, 'characters' => 0];
            $days[$day]['requests']++;
            $days[$day]['characters'] += $chars;
            $total['requests']++;
            $total['characters'] += $chars;
        }

        ksort($days);

        return ['total' => $total, 'days' => $days];
    }
}
