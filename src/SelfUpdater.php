<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Self-update for the PHAR build: fetches the latest (or a specific)
 * release from GitHub and replaces the running archive with it.
 *
 * The release repository is injected into the PHAR stub at build time
 * (DST_RELEASE_REPO, see build/build-phar.php); manually built archives
 * fall back to the canonical repo. In a development checkout --update is
 * refused - there is no archive to replace.
 */
final class SelfUpdater
{
    private const FALLBACK_REPO = 'iceman1010/deepl-srt-translator';
    private const ASSET_NAME = 'deepl-srt-translator.phar';

    public static function version(): string
    {
        $version = defined('DST_TRANSLATOR_VERSION') ? (string) constant('DST_TRANSLATOR_VERSION') : null;
        if ($version !== null && $version !== '') {
            return $version;
        }

        $versionFile = __DIR__ . '/../VERSION';
        if (is_file($versionFile)) {
            $content = file_get_contents($versionFile);
            if (is_string($content) && trim($content) !== '') {
                return trim($content);
            }
        }

        return 'dev';
    }

    /**
     * Replaces the running PHAR with the latest (or a specific) release.
     * Returns a process exit code; the caller exits with it.
     */
    public static function update(?string $targetVersion): int
    {
        $pharPath = \Phar::running(false);
        if ($pharPath === '') {
            fwrite(STDERR, "Error: --update can only be used with the PHAR build.\n");
            return \EXIT_FAILURE;
        }

        echo 'Current version: ' . self::version() . "\n";

        $targetVersion = $targetVersion !== null ? ltrim($targetVersion, 'v') : null;
        $repo = defined('DST_RELEASE_REPO') && constant('DST_RELEASE_REPO') !== ''
            ? (string) constant('DST_RELEASE_REPO')
            : self::FALLBACK_REPO;
        $apiUrl = $targetVersion !== null
            ? "https://api.github.com/repos/{$repo}/releases/tags/v{$targetVersion}"
            : "https://api.github.com/repos/{$repo}/releases/latest";
        $context = stream_context_create(['http' => [
            'header' => 'User-Agent: deepl-srt-translator',
            'timeout' => 30,
        ]]);

        $json = @file_get_contents($apiUrl, false, $context);
        if ($json === false) {
            fwrite(STDERR, $targetVersion !== null
                ? "Error: Version v{$targetVersion} not found.\n"
                : "Error: Failed to fetch release info from GitHub.\n");
            return \EXIT_FAILURE;
        }

        $release = json_decode($json, true);
        if (!is_array($release)) {
            fwrite(STDERR, "Error: Failed to fetch release info from GitHub.\n");
            return \EXIT_FAILURE;
        }
        if (($release['message'] ?? '') === 'Not Found') {
            fwrite(STDERR, "Error: Version v{$targetVersion} not found.\n");
            return \EXIT_FAILURE;
        }

        $latestTag = (string) ($release['tag_name'] ?? '');
        if ($latestTag === '') {
            fwrite(STDERR, "Error: Could not determine version.\n");
            return \EXIT_FAILURE;
        }

        echo "Target version: {$latestTag}\n";

        if ($targetVersion === null && 'v' . self::version() === $latestTag) {
            echo "Already up to date.\n";
            return \EXIT_OK;
        }

        $downloadUrl = null;
        foreach ((array) ($release['assets'] ?? []) as $asset) {
            if (($asset['name'] ?? '') === self::ASSET_NAME) {
                $downloadUrl = $asset['browser_download_url'] ?? null;
                break;
            }
        }
        if ($downloadUrl === null) {
            fwrite(STDERR, "Error: PHAR asset not found in release {$latestTag}.\n");
            return \EXIT_FAILURE;
        }

        echo "Downloading {$latestTag}...\n";
        $tmpFile = tempnam(sys_get_temp_dir(), 'dst-update-');
        if ($tmpFile === false || !@file_put_contents($tmpFile, @file_get_contents($downloadUrl))) {
            fwrite(STDERR, "Error: Download failed.\n");
            @unlink((string) $tmpFile);
            return \EXIT_FAILURE;
        }

        $header = (string) file_get_contents($tmpFile, false, null, 0, 64);
        if (!str_contains($header, 'php')) {
            fwrite(STDERR, "Error: Downloaded file does not appear to be a valid PHAR.\n");
            @unlink($tmpFile);
            return \EXIT_FAILURE;
        }

        if (!is_writable($pharPath)) {
            fwrite(STDERR, "Error: Cannot write to {$pharPath}\n");
            fwrite(STDERR, 'Run with sudo: sudo php ' . basename($pharPath) . " --update\n");
            @unlink($tmpFile);
            return \EXIT_FAILURE;
        }

        if (!@rename($tmpFile, $pharPath)) {
            fwrite(STDERR, "Error: Failed to replace PHAR.\n");
            @unlink($tmpFile);
            return \EXIT_FAILURE;
        }

        chmod($pharPath, 0755);

        echo "Updated to {$latestTag}.\n";
        return EXIT_OK;
    }
}
