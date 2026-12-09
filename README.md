# deepl-srt-translator

Translate subtitle files (SRT, VTT) through DeepL's text-translation API —
with strict **1:1 cue mapping**. Only caption **text** is sent to DeepL;
start and end times never leave your machine. The output has exactly the
cues and timings of the input, with translated text — nothing gets merged,
shifted or dropped.

Requires **PHP ≥ 8.1**. The free DeepL API plan works fine.

| You want to… | Go to |
| --- | --- |
| translate subtitle files from the command line | [Quick start](#quick-start) |
| use translation inside your PHP app | [Use in your PHP app](#use-in-your-php-app) |

## Quick start

You need PHP 8.1 or newer (`php -v` to check) with the `phar`, `mbstring`
and `json` extensions — the ones every normal PHP installation has.

### 1. Install

One self-contained file. Download it from the
[latest release](https://github.com/iceman1010/deepl-srt-translator/releases/latest):

```bash
curl -LO https://github.com/iceman1010/deepl-srt-translator/releases/latest/download/deepl-srt-translator.phar
chmod +x deepl-srt-translator.phar
mv deepl-srt-translator.phar ~/.local/bin/deepl-srt-translate
```

Make sure `~/.local/bin` is in your `$PATH` (add
`export PATH="$HOME/.local/bin:$PATH"` to your `~/.bashrc` if needed), then check:

```bash
deepl-srt-translate version    # prints e.g. 0.1.3
```

On Windows, run `php deepl-srt-translate.phar <command>` instead of the bare name.

### 2. Add your DeepL API key

Create a key at [deepl.com/pro-api](https://www.deepl.com/pro-api) — the free
plan gives you 500,000 characters per month, which is a lot of subtitles.

Put the key in a file named `.env` in the directory you run the tool from
(or in your home directory):

```bash
echo 'DEEPL_API_KEY=your-key-here' > .env
```

Keys ending in `:fx` are free-plan keys and are routed to DeepL's free API
automatically. Keep the `.env` file private — it is your billing identity.

### 3. Translate a file

Any SRT or VTT file works. If you don't have one handy, create a tiny
test file:

```bash
printf '1\n00:00:01,000 --> 00:00:03,500\nWhere are the keys?\n\n2\n00:00:03,600 --> 00:00:05,000\nSee you tomorrow.\n' > test.srt
deepl-srt-translate translate test.srt test.de.srt --target-lang=de
```

That's it — `test.de.srt` has the same cues and timings as `test.srt`,
only the text is German. A successful run prints (real run):

```
Translated 2/2 captions -> test.de.srt
  mode: joined (separator "###")
  requests: 1 in 1 batch(es), fallbacks: 0
  billed characters: 39 (source characters: 36)
  identical after retry: 0, empty cues dropped: 0, elapsed: 0.4s
  detected source language(s): EN
  warning: separator probe selected "###" (verified against DE)
```

What the lines mean:

- `mode` — `joined` batches many captions into one request (cheapest);
  `multi` sends them individually (automatic fallback for difficult content).
  Both preserve 1:1 cue mapping.
- `billed characters` — what DeepL charges for this file. A typical
  800-caption movie file bills 30–60 K characters.
- `fallbacks` — batches that had to be re-translated in smaller pieces.
  `0` is normal; a handful is fine and already included in the billed count.
- `detected source language(s)` — DeepL detected the input language.
  Pass `--source-lang=en` if you know it.
- Lines starting with `warning:` are informational — the tool compensated
  automatically (see [Warnings](#warnings)).

Handy variations:

```bash
deepl-srt-translate translate in.vtt out.srt -t en-US        # VTT in, SRT out
deepl-srt-translate translate in.srt out.srt -t de -f less   # short flags work too
deepl-srt-translate translate in.srt out.srt -t de --dry-run # cost estimate only, no API call
```

## Commands

```bash
deepl-srt-translate translate input.srt output.de.srt -t de   # the main thing
deepl-srt-translate usage            # your DeepL account counter (+ journal if enabled)
deepl-srt-translate usage --account  # raw account-usage JSON from DeepL
deepl-srt-translate languages        # languages DeepL currently supports (live from DeepL)
deepl-srt-translate languages --codes   # just the codes, one per line
deepl-srt-translate probe            # verify separators ahead of a big job (optional)
deepl-srt-translate version          # print the version
deepl-srt-translate help             # full reference of every option
```

`--version` (`-v`) and `--update` (`-u`) also work without a command.

## Options

The everyday flags:

| Flag | Default | Meaning |
| --- | --- | --- |
| `--target-lang=<lang>` (`-t`) | *(required)* | target language: `de`, `en-US`, `pt-BR`, … — names also work (`German`, `Deutsch`, `japanese`); `en` → `EN-US`, `pt` → `PT-BR` by default; `--target-variant-en=EN-GB` switches English to British |
| `--source-lang=<lang>` (`-s`) | auto-detect | input language |
| `--formality=more\|less` (`-f`) | DeepL default | tone, where the target language supports it |
| `--model-type=latency_optimized\|quality_optimized` | `latency_optimized` | `quality_optimized` = DeepL's best model, slower |
| `--output-format=srt\|vtt` (`-o`) | output file's extension | force the container format |
| `--dry-run` (`-d`) | off | cost estimate only — no API call, no output file |
| `--json` (`-j`) | off | machine-readable summary instead of text |
| `--quiet` (`-q`) | off | print no summary |
| `--env-file=<path>` (`-e`) | `./.env` | where the key file lives |
| `--api-key=<key>` | `.env` / environment | key on the command line instead of a file |
| `--glossary-id=<id>` (`-g`) | none | apply a DeepL glossary |
| `--usage-log=<path>` / `--no-usage-log` | off | per-request spend journal (see [What it costs](#what-it-costs)) |

`deepl-srt-translate help` lists every option — including batching and
network tuning (`--mode`, `--context-chars`, `--timeout`, `--max-retries`, …),
each with a `DEEPL_*` environment-variable equivalent.

### JSON output

`--json` replaces the human summary with a machine-readable envelope:

```json
{
    "ok": true,
    "result": {
        "mode": "joined",
        "separator": "\"###\"",
        "input_file": "test.srt",
        "output_file": "test.de.srt",
        "format": "srt",
        "target_language": "DE",
        "source_language": null,
        "detected_source_languages": [
            "EN"
        ],
        "cues_total": 2,
        "cues_translated": 2,
        "cues_dropped_empty": 0,
        "cues_identical": 0,
        "requests": 1,
        "requests_fallback": 0,
        "batches": 1,
        "source_characters": 36,
        "billed_characters": 39,
        "elapsed_seconds": 0.287,
        "warnings": [
            "separator probe selected \"###\" (verified against DE)"
        ],
        "dry_run": false
    }
}
```

Exit code is `0` exactly when `ok` is `true`. `warnings` lists what the
tool compensated automatically (here: the separator was verified before
translating) — empty on a fully clean run. Works with `--dry-run` too —
handy for pre-flight checks in automation.

### Warnings

Lines starting with `warning:` are informational — the tool already
compensated or wants you to check something. The common ones:

- `separator probe selected …` — a separator was verified for your target
  language (see [Separator probing](#separator-probing-optional)). No action needed.
- `reducing joined batches …` — DeepL's engine mishandled a batch on this
  content; the tool shrank the batches and continued. The output stays
  complete; the cost ticks up slightly.
- `still identical after retry` / `scripts unexpected for …` — individual
  captions that survived the automatic quality retries. Worth a look in the
  output file; problems are never silent.

## What it costs

- DeepL bills **source characters** (Unicode code points); `context` sent
  alongside is not billed. A typical 800-caption movie file bills 30–60 K
  characters.
- `deepl-srt-translate usage` shows your DeepL account counter:

  ```
  characters this billing period: 1,234 / 500,000 (0.2% used)
  ```

- `deepl-srt-translate usage --account` prints the raw `/v2/usage` endpoint
  response as pretty JSON, nothing else.
- `--dry-run` plans a file and prints the character cost without calling the
  API at all — use it before big jobs.
- Optional per-request journal: `--usage-log=<path>` records one JSON line
  per billed request (timestamp, characters, language pair); `usage` then
  also summarizes it. Off by default.

## Updating

```bash
deepl-srt-translate --update        # to the latest release
deepl-srt-translate --update=1.2.3  # to a specific version
```

## Use in your PHP app

### Install

```bash
composer require ai-opensubtitles/deepl-srt-translator
```

Published on [Packagist](https://packagist.org/packages/ai-opensubtitles/deepl-srt-translator)
as `ai-opensubtitles/deepl-srt-translator`.

### Translate a file

A complete, runnable script. The only thing you need besides it is your API
key in the `DEEPL_API_KEY` environment variable:

```php
<?php
require 'vendor/autoload.php';

use DeeplSrtTranslator\CaptionTranslator;
use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\DeeplException;
use DeeplSrtTranslator\SubtitleParseException;

// Step 0: create a demo subtitle file - in your own code, point $inputFile
// at any .srt or .vtt file and skip this.
$inputFile = 'demo.srt';
file_put_contents($inputFile,
    "1\n00:00:01,000 --> 00:00:03,500\nWhere are the keys?\n\n" .
    "2\n00:00:03,600 --> 00:00:05,000\nSee you tomorrow.\n");

// Step 1: what should be translated where?
$outputFile     = 'demo.german.srt';
$targetLanguage = 'DE';   // German - codes ("EN", "EN-US", "pt-BR") or names ("German", "japanese")
$sourceLanguage = 'auto'; // 'auto' or null = DeepL detects the input language itself

// Step 2: set up the translator.
// The API key is read from the environment; a free-plan key (ending in ":fx")
// automatically uses DeepL's free API.
$translator = new CaptionTranslator(new DeeplClient(getenv('DEEPL_API_KEY')));

// Step 3: translate. The output file keeps every cue timing of the input,
// only the text changes.
try {
    $result = $translator->translateFile($inputFile, $outputFile, $targetLanguage, $sourceLanguage);
} catch (SubtitleParseException $e) {
    exit("invalid subtitle file: {$e->getMessage()}\n");
} catch (DeeplException $e) {
    exit("translation failed: {$e->getMessage()}\n");
}

// Step 4: done. Check the summary.
echo "Translated {$result->cues_translated}/{$result->cues_total} cues into {$outputFile}\n";
echo "Billed characters: {$result->billed_characters}\n";

// anything DeepL got wrong was retried automatically; leftovers show up here:
foreach ($result->warnings as $warning) {
    echo "warning: {$warning}\n";
}

// Step 5 (optional): need the content as a string instead of a file? The last
// argument receives the same result object as translateFile():
$content = $translator->translateToString($inputFile, $targetLanguage, $sourceLanguage, [], $result);
```

That's the whole integration — batching, recovery and quality gates all
happen inside `translateFile()`.

### Get the result as a string (no output file)

Step 5 above already shows `translateToString()`: it takes everything except
the output path and returns the complete translated subtitle content —
timings untouched, same format as the input. On a website the string can go
straight to the browser as a download:

```php
header('Content-Type: application/x-subrip; charset=utf-8');
header('Content-Disposition: attachment; filename="movie.german.srt"');
echo $content;
```

### The result object

| Property | Meaning |
| --- | --- |
| `cues_total`, `cues_translated`, `cues_dropped_empty`, `cues_identical` | cue accounting — 1:1 mapping guaranteed, empty-text cues dropped by design |
| `mode`, `separator` | strategy used: `joined` (batched) or `multi` (individual) |
| `source_characters`, `billed_characters` | your count vs. DeepL's billed count |
| `requests`, `requests_fallback`, `batches` | request accounting |
| `detected_source_languages` | what DeepL observed (when auto-detecting) |
| `warnings` | text-quality issues DeepL caused, retried automatically — never silent |
| `input_file`, `output_file`, `format` | what was translated where |
| `target_language`, `source_language` | as you declared them (`source_language` is `null` when auto-detecting) |
| `elapsed_seconds` | wall time |

Everything is also available as an array via `$result->toArray()`.

### Options

Same options as the CLI, as array keys in `translateFile()`/`translateToString()`:

| Library key | CLI flag | Library key | CLI flag |
| --- | --- | --- | --- |
| `mode` | `--mode` | `retry_identical` | `--retry-identical` |
| `separator` | `--separator` | `retry_script_anomaly` | `--retry-script-anomaly` |
| `no_probe` / `force_probe` | `--no-probe` / `--force-probe` | `max_chars_per_joined_chunk` | `--max-chars-per-chunk` |
| `probe_targets` | `--probe-targets` | `max_cues_per_joined_chunk` | `--max-cues-per-chunk` |
| `context_chars` | `--context-chars` | `formality` | `--formality` |
| `output_format` | `--output-format` | `glossary_id` | `--glossary-id` |
| `dry_run` | `--dry-run` | `tag_handling` | `--tag-handling` |
| `model_type` | `--model-type` | | |

### Translation model: quality vs speed (optional)

DeepL runs two translation engines behind the same API. The default is the
fast one; `model_type => 'quality_optimized'` asks for DeepL's best model.
It changes quality and speed only — the same languages are supported, and
billing is identical (per character, both models, verified on a live run:
this demo file billed 39 characters either way).

```php
// any translateFile()/translateToString() call takes the option:
$result = $translator->translateFile($inputFile, $outputFile, $targetLanguage, $sourceLanguage, [
    'model_type' => 'quality_optimized',   // best quality, slower responses
]);
```

CLI equivalent: `--model-type=quality_optimized` (invalid values are
rejected before any API call).

When it's worth it: the harder language pairs gain the most — DeepL's own
measurements show up to 1.7× better translations for EN↔Japanese/Chinese
with the quality model, vs 1.4× for EN↔German. For English→Western
European targets the default is already excellent; you pay for
`quality_optimized` with time, not money.

### Account usage from PHP

```php
$usage = $client->usage();   // raw GET /v2/usage response as a plain array
$usage['character_count'];   // characters used this billing period
$usage['character_limit'];   // your plan's character limit
```

### Usage journal (optional)

```php
// The journal file does not exist yet - it is created (with its directory)
// on the first billed request. The path is arbitrary:
$client = new DeeplClient($key, null, ['usage_log' => sys_get_temp_dir() . '/usage-log.jsonl']);
// one JSON line per billed request; failed and unbilled requests are never journaled
```

## Separator probing (optional)

The cheapest batching mode ("joined") glues MANY captions into ONE
request, joined by a separator token (like `###`), and splits them
apart afterwards — that preserves the 1:1 cue mapping and costs far
fewer requests. The catch: DeepL's engine sometimes eats or mangles
such tokens, which would silently merge or lose captions.

The separator prober rules that out in advance. It runs a handful of
small test translations ("canaries") — short mid-sentence fragments
plus a ~60-line dialogue block, the size a real batch operates at —
and selects a separator the engine provably keeps intact for your
target language, before your real file is trusted to it.

It is **optional**. Without a prober the translator picks a
best-effort separator and its per-batch recovery absorbs any losses
automatically (captions go out individually when nothing survives) —
translation is complete either way. The probe is a cost optimizer,
not a prerequisite.

To enable it, pass it as the second constructor argument:

```php
use DeeplSrtTranslator\SeparatorProber;

// The cache file does NOT exist yet - the prober creates it (and any
// missing directories) on the first probe. This just says where you
// want it to live; any writable path works:
$translator = new CaptionTranslator(
    $client,
    new SeparatorProber($client, sys_get_temp_dir() . '/deepl-probe-cache.json'),
);
```

- The cache path is arbitrary — any writable location your app chooses (a
  temp dir, your app's var/cache directory). Missing directories are
  created automatically; if the file cannot be written, nothing breaks —
  the probe just runs again next time.
- It runs once per language; the result is cached in the given file for
  30 days — the few small probe requests are paid once, not per file.
  Omitting the path entirely turns caching off: the probe then re-runs on
  every translation (extra billed requests each time).
- Skip it with the `no_probe` option, force a fixed separator with
  `separator`, re-run it with `force_probe`. On the CLI the equivalents
  are `--no-probe`, `--separator=...` and `--force-probe`, and the
  `probe` command verifies separators ahead of a big job. The CLI's own
  cache lives at `<working directory>/var/probe-cache.json` (override:
  `DEEPL_PROBE_CACHE`) and needs no setup.

## How it works

1. The file is parsed **locally** into cues (`start`, `end`, `lines`).
2. Only the caption text is sent to DeepL's `POST /v2/translate` endpoint,
   in batches:
   - **joined** (default) — many captions travel in one request, glued by a
     separator token (see [Separator probing](#separator-probing-optional)):
     full dialogue context, fewest requests.
   - **multi** — each caption is one array entry (max 50 per request), with
     neighboring captions sent along as unbilled `context`.
3. A batch whose translation cannot be split back into the exact number of
   captions is recovered automatically: re-translated in smaller pieces,
   falling back to multi mode. Identical-looking passthrough captions are
   retried once; captions with a suddenly wrong alphabet (e.g. Cyrillic
   surfacing in Dutch output) are retried context-free. Anything that
   survives is reported in `warnings` — never shipped silently.
4. The translated text is written back onto the **original timings**,
   renumbered 1..N.

Because DeepL never sees timings, the failure modes of DeepL's *document*
translation (re-segmentation, timing drift, merged or dropped cues) are
structurally impossible here.

## Formats and parser notes

- Input and output: **SRT and VTT**.
- Empty-text cues (e.g. whitespace-only) are dropped from the output and
  counted in `cues_dropped_empty`.
- Overlapping cue timestamps are clamped on load by the parser library
  (a cue's end is pulled to the next cue's start) — that is malformed SRT;
  start times, order and count stay exact.
- HTML-ish markup (`<b>`, `<font color=#…>`) is stripped on load, before
  translation; the tagged *text* survives. Positioning tags (`{\an8}`) and
  SDH conventions (`[MUSIC]`, `♪`) pass through as plain text.
- Same-language jobs (en→en) echo by design; a warning is recorded.
- Works with both supported versions of the parser library
  (`mantas-done/subtitles` `^0.3.10 || ^1.0`); both are covered by tests.

## Testing

```bash
composer test          # unit + http + integration
composer test-legacy   # same pipeline against mantas-done/subtitles 0.3.10
```

All API tests run against a local mock DeepL server (`tests/mock-server/`) —
no API key or network needed.

## Repository layout

```
bin/deepl-srt-translate    CLI entry point
src/                       library (DeeplClient, CaptionTranslator, SeparatorProber, …)
tests/                     phpunit suites + mock DeepL server + fixtures
.env.example               configuration template
```

## License

See [LICENSE](LICENSE).
