#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Orchestrator for the mantas-done/subtitles 0.3.10 compatibility suite.
 *
 *  1. ensures the legacy fixture (tests/compat/legacy) has its own vendor
 *     tree installed: 0.3.10 + phpunit, fully isolated from the root 1.x
 *     vendor so the two Done\Subtitles classmaps never collide
 *  2. runs phpunit with phpunit.legacy.xml in that isolated process
 *
 * Invoked as: composer test-legacy
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "this script is command-line only\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$legacy = __DIR__ . '/legacy';

function line(string $text): void
{
    echo $text, "\n";
}

if (!is_dir($legacy . '/vendor')) {
    line('legacy fixture vendor tree missing - installing mantas-done/subtitles 0.3.10 ...');
    $composer = trim((string) shell_exec('command -v composer 2>/dev/null'));
    if ($composer === '') {
        fwrite(STDERR, sprintf(
            "composer is not available. Install the fixture manually:\n  composer install --working-dir=%s\n",
            escapeshellarg($legacy),
        ));
        exit(1);
    }
    passthru(escapeshellarg($composer) . ' install --no-interaction --working-dir=' . escapeshellarg($legacy), $code);
    if ($code !== 0) {
        exit($code);
    }
}

line('running the legacy compatibility suite (mantas-done/subtitles 0.3.10) ...');
$phpunit = $legacy . '/vendor/bin/phpunit';
passthru(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phpunit)
    . ' -c ' . escapeshellarg($root . '/phpunit.legacy.xml')
    . ' --colors=always',
    $code,
);
exit($code);
