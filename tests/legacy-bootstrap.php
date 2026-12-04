<?php

declare(strict_types=1);

/**
 * Bootstrap for the mantas-done/subtitles 0.3.10 compatibility suite.
 *
 * This process deliberately does NOT load the root vendor/autoload.php:
 * the root tree contains mantas-done/subtitles 1.x, whose classmap for
 * Done\Subtitles\* would collide with the 0.3.10 classmap loaded here
 * (the first registered autoloader would win, silently testing the wrong
 * version). Instead the legacy fixture vendor tree (0.3.10 + phpunit) is
 * the only autoloader, and this project's src classes are required
 * manually - which also proves they have no hidden composer dependencies.
 */

require __DIR__ . '/compat/legacy/vendor/autoload.php';

// parent exception before its subclass (glob order is alphabetical, but
// make the dependency explicit)
require_once __DIR__ . '/../src/DeeplException.php';

foreach (glob(__DIR__ . '/../src/*.php') ?: [] as $file) {
    require_once $file;
}

require_once __DIR__ . '/MockServer.php';
