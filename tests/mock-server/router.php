<?php

declare(strict_types=1);

/**
 * Mock of the DeepL REST API for the offline test-suite.
 *
 * Behavior is driven by a state JSON file (tests/.mock-state.json), which
 * the tests control through DeeplSrtTranslator\Tests\MockServer::setState().
 * The state file also records the last request body, so tests can assert
 * what was actually sent.
 *
 * Behaviors ("behavior" key):
 *   ok                translate every text: "»<text>«" (preserves everything inside)
 *   echo              return texts unchanged (passthrough simulation)
 *   drop_separator    like "ok", but removes the first occurrence of state.separator
 *   shift_separator   like "ok", but moves the first occurrence of state.separator
 *                     to directly after the first output character (misplaced
 *                     boundary: count stays correct, first segment letterless)
 *   collapse_newlines like "ok", but replaces \n with spaces
 *   wrong_count       like "ok", but returns one translation fewer than requested
 *   script_anomaly    like "ok", but contaminates texts containing
 *                     state.anomaly_marker with Cyrillic ("toxкологически"
 *                     chimera simulation) - ONLY when the text arrived with
 *                     neighbors (joined batch or context param set), which
 *                     mirrors the live en->nl #27 trigger; the isolated
 *                     caption translates cleanly. state.anomaly_always=1
 *                     contaminates regardless (for testing the surviving-
 *                     anomaly path).
 *   status_once       respond with state.status (+ Retry-After) for state.times
 *                     requests, then behave like "ok"
 *   status_always     always respond with state.status
 *   corrupt_json      respond 200 with a non-JSON body
 *
 * Every /v2/translate response carries "X-Trace-Id: mock-trace-<n>".
 */

$stateFile = getenv('MOCK_STATE_FILE') ?: __DIR__ . '/../.mock-state.json';
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

header('Content-Type: application/json');

/**
 * @param array<string, string> $extraHeaders
 */
function respond(int $status, array|string $body, array $extraHeaders = []): never
{
    http_response_code($status);
    foreach ($extraHeaders as $name => $value) {
        header($name . ': ' . $value);
    }
    if (is_string($body)) {
        echo $body;
    } else {
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    exit;
}

function persist_state(string $stateFile, array $state): void
{
    @file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE));
}

if ($path === '/health') {
    respond(200, ['ok' => true]);
}

// ---- authentication ---------------------------------------------------------
$expectedKey = $state['key'] ?? 'mock-key';
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($auth !== 'DeepL-Auth-Key ' . $expectedKey) {
    respond(403, ['message' => 'Invalid DeepL-Auth-Key header.']);
}

// ---- GET endpoints -----------------------------------------------------------
if ($method === 'GET' && $path === '/v2/usage') {
    respond(200, $state['usage'] ?? ['character_count' => 1234, 'character_limit' => 500000]);
}

if ($method === 'GET' && $path === '/v3/languages') {
    // shape mirrors the real /v3/languages response (key is 'lang')
    respond(200, [
        ['lang' => 'DE', 'name' => 'German', 'status' => 'stable', 'usable_as_source' => 1, 'usable_as_target' => 1, 'features' => []],
        ['lang' => 'EN-GB', 'name' => 'English (British)', 'status' => 'stable', 'usable_as_source' => 1, 'usable_as_target' => 1, 'features' => []],
        ['lang' => 'EN-US', 'name' => 'English (American)', 'status' => 'stable', 'usable_as_source' => 1, 'usable_as_target' => 1, 'features' => []],
        ['lang' => 'SL', 'name' => 'Slovenian', 'status' => 'stable', 'usable_as_source' => 1, 'usable_as_target' => 1, 'features' => []],
        ['lang' => 'FR', 'name' => 'French', 'status' => 'stable', 'usable_as_source' => 1, 'usable_as_target' => 1, 'features' => []],
    ]);
}

// ---- POST /v2/translate --------------------------------------------------------
if ($method === 'POST' && $path === '/v2/translate') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) {
        respond(400, ['message' => 'request body is not valid JSON']);
    }
    $texts = $body['text'] ?? null;
    if (!is_array($texts) || $texts === []) {
        respond(400, ['message' => "Value for 'text' not supported."]);
    }
    if (!isset($body['target_lang']) || !is_string($body['target_lang']) || $body['target_lang'] === '') {
        respond(400, ['message' => "Value for 'target_lang' not supported."]);
    }

    // count this translate request in the state file
    $counters = $state['counters'] ?? [];
    $counters['translate_hits'] = ($counters['translate_hits'] ?? 0) + 1;
    $state['counters'] = $counters;
    $state['last_request'] = ['body' => $body, 'path' => '/v2/translate'];
    persist_state($stateFile, $state);

    $behavior = $state['behavior'] ?? 'ok';

    if ($behavior === 'status_once' || $behavior === 'status_always') {
        $times = (int) ($state['times'] ?? 1);
        $failuresSoFar = $counters['translate_hits'] - 1;
        $shouldFail = $behavior === 'status_always' || $failuresSoFar < $times;
        if ($shouldFail) {
            $status = (int) ($state['status'] ?? 429);
            $headers = [];
            if (isset($state['retry_after'])) {
                $headers['Retry-After'] = (string) $state['retry_after'];
            }
            respond($status, ['message' => "mock failure status {$status}"], $headers);
        }
        // falling through to "ok"
    }

    if ($behavior === 'corrupt_json') {
        respond(200, '{"translations": [{"text": "broken', ['X-Trace-Id' => 'mock-trace-corrupt']);
    }

    $sourceLang = is_string($body['source_lang'] ?? null) ? strtoupper($body['source_lang']) : null;
    $detected = $sourceLang ?? 'EN';

    $translations = [];
    $mockTexts = $texts;
    if ($behavior === 'wrong_count') {
        array_pop($mockTexts);
    }
    foreach ($mockTexts as $text) {
        $translated = match ($behavior) {
            'echo' => (string) $text,
            default => '»' . $text . '«',
        };
        $dropAny = !empty($state['drop_any']);
        if (($behavior === 'drop_separator' || $dropAny) && ($dropAny || isset($state['separator']))) {
            // min_chars: only damage texts at or above this size - simulates
            // the real engine, whose separator merging is volume-dependent
            // (large joined batches fail, small ones and halves survive)
            $bigEnough = !isset($state['min_chars']) || mb_strlen($text) >= (int) $state['min_chars'];
            // pattern: only damage texts matching this PCRE - simulates
            // content-deterministic corruption (a marker in the source
            // mangles the separator wherever that cue is part of the join)
            if ($bigEnough && isset($state['pattern']) && is_string($state['pattern'])) {
                $bigEnough = preg_match($state['pattern'], $text) === 1;
            }
            // skip_multiline: leaves texts containing newlines undamaged -
            // forces the probe to fail every non-newline candidate while
            // "\n" (the only candidate whose join carries newlines) survives
            if ($bigEnough && !empty($state['skip_multiline']) && str_contains($text, "\n")) {
                $bigEnough = false;
            }
            if ($bigEnough) {
                // drop_any: damage whichever candidate separator the text
                // carries - the probe sends one candidate per request, so
                // this fails them all except texts without any (newline
                // joins whose newlines are protected by skip_multiline)
                $needles = !empty($state['drop_any'])
                    ? ['###', '§', '⁋', '|', '¶']
                    : [$state['separator']];
                foreach ($needles as $needle) {
                    $pos = strpos($translated, $needle);
                    if ($pos !== false) {
                        $translated = substr($translated, 0, $pos) . substr($translated, $pos + strlen($needle));
                        break;
                    }
                }
            }
        }
        if ($behavior === 'shift_separator' && isset($state['separator']) && is_string($state['separator'])) {
            $pos = strpos($translated, $state['separator']);
            if ($pos !== false) {
                $without = substr($translated, 0, $pos) . substr($translated, $pos + strlen($state['separator']));
                // re-insert directly after the first character (mb-safe)
                $translated = mb_substr($without, 0, 1) . $state['separator'] . mb_substr($without, 1);
            }
        }
        if ($behavior === 'collapse_newlines') {
            $translated = str_replace("\n", ' ', $translated);
        }
        if ($behavior === 'script_anomaly' && is_string($state['anomaly_marker'] ?? null)) {
            $marker = (string) $state['anomaly_marker'];
            $hasNeighbors = isset($body['context'])
                || (isset($state['separator']) && is_string($state['separator']) && str_contains($text, $state['separator']));
            if ($marker !== '' && str_contains($text, $marker) && ($hasNeighbors || !empty($state['anomaly_always']))) {
                // Cyrillic contamination inside the wrapped translation
                $translated = str_replace($marker, $marker . '-конт', $translated);
            }
        }
        $translations[] = [
            'detected_source_language' => $detected,
            'text' => $translated,
            'billed_characters' => mb_strlen((string) $text),
        ];
    }

    respond(200, ['translations' => $translations], ['X-Trace-Id' => 'mock-trace-' . $counters['translate_hits']]);
}

respond(404, ['message' => 'not found']);
