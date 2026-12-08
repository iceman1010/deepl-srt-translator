# deepl-srt-translator

Translate subtitle files (SRT, VTT and friends) through DeepL's **text**
translation API — with strict **1:1 cue mapping**. Timings never leave your
machine, so the failure classes of DeepL's *document* translation are
structurally impossible.

PHP ≥ 8.1 · no runtime dependencies except `mantas-done/subtitles`
(`^0.3.10 || ^1.0`, both supported) · curl with a stream fallback.

**Which one do you need?**

- You just want to translate subtitle files → [For CLI users](#for-cli-users-no-coding) — download one file, run one command.
- You want to integrate translation into your own PHP app → [For developers](#for-developers) — `composer require` and a handful of classes.

## Why not DeepL document translation?

Translating subtitle *documents* lets the engine re-segment the content: it
merges cues it thinks belong to one sentence, and the merged cue keeps the
**last** cue's timing. The result is reading-speed bursts (50–117 cps),
timing drift, dropped or echoed captions, and index corruption — exactly
the failure catalog that motivated this tool.

This tool never sends the document. It:

1. parses the subtitle file **locally** into cues (`start`, `end`, `lines`),
2. sends **only the caption text** to `POST /v2/translate`,
3. writes the translated text back onto the **original timings**, renumbered
   1..N and well-formed.

Cue count and timing fidelity are asserted by the test suite (mock API) on
both supported parser versions.

## How it translates

Two batching strategies, per request:

- **`joined` (default)** — the caption texts of a batch are fused with a
  separator into one text value, giving the engine full dialogue context
  (fragments that span cues), then split back apart on the same separator.
  The separator is chosen by a **live probe** (`probe` command) that runs
  two canaries per candidate and target language: a fragment canary (5
  mid-sentence pieces) and a **volume canary** (~60 varied dialogue lines,
  ~3300 chars — batch operating size; separators that pass fragments can
  still lose cues at volume). The evidence-based candidate order is
  `###`, `§`, `⁋`, `|`, `¶`, `\n`: the multi-char `###` token survived
  every live sweep (fragment canaries on 6 targets, hostile real content
  to 16 KB, fragile uk→es / en→nl pairs), while `¶` merges cues from
  ~900 chars on hostile content and is catastrophic for ja/ko. Candidates
  whose character appears anywhere in the source (hashtags, leaked
  markup) are excluded **before** any billing; if no candidate is left,
  the file runs in `multi` mode.

  A batch is rejected when it cannot be split back into the exact number
  of non-empty segments, when a segment lost its letters while its source
  caption had them (misplaced separator — letterless *source* captions
  like `♪ ♪` are fine), or when the translation echoes the input. A
  failed batch is then recovered through **half-sized joined batches**
  (recursing to quarters, bounded at 2 levels, `multi` below a 4-caption
  floor), which preserves in-batch context instead of dropping to
  `multi` immediately. Two defenses stop systematic failure loops:
  after a failed batch the character budget **halves** for the rest of
  the file (4000 → 2000 → 1000 → 500 floor), and after **two
  consecutive** or **three total** joined failures the remaining batches
  go to `multi` directly — the engine has demonstrated it eats or
  re-segments separators for this content; no point paying for more
  doomed joined attempts. (Live uk→es case: three scattered failures at
  descending budgets, then clean multi to the end.)
- **`multi`** — each caption is one entry of the `text[]` array (officially
  supported batching, max 50 entries/request). Each entry is translated
  independently, so the surrounding captions are supplied as `context`
  (unbilled) to compensate. ja/ko engines defeat every separator at
  volume (eaten or full-width-converted, newline counts inflated), so
  the probe returns nothing there and these targets run multi natively;
  when newline is the *only* survivor the file also goes multi — a
  newline join flattens cue-internal line structure and is the weakest
  possible batch.

Caption texts that come back identical to the source are retried once
individually (the classic partial-passthrough symptom) and reported.

A **script-anomaly gate** additionally guards the output: captions whose
letters use a script that is neither legitimate for the target language nor
inherited from the source caption (e.g. Cyrillic surfacing in Dutch) are
retried once **context-free** — the verified fix for DeepL's cross-script
chimeras (live en→nl case: "tox screen" translated mid-batch as
"toxкологически"). Anomalies that survive the retry are reported as
warnings, never shipped silently. Disable with `--retry-script-anomaly=0`.

## For CLI users (no coding)

You download one file, put your DeepL key in a text file, and run one
command per subtitle file. No PHP knowledge, no composer.

### Install the PHAR

A self-contained PHAR is attached to every [GitHub release](https://github.com/iceman1010/deepl-srt-translator/releases)
(scroll down on the release page to the collapsed **Assets** section — the
green *Code* button only offers source code). You need PHP ≥ 8.1 on your
machine (`php -v` to check) with the phar, mbstring and json extensions —
the extensions every normal PHP installation has:

```bash
curl -LO https://github.com/iceman1010/deepl-srt-translator/releases/latest/download/deepl-srt-translator.phar
chmod +x deepl-srt-translator.phar
mv deepl-srt-translator.phar ~/.local/bin/deepl-srt-translate   # or /usr/local/bin
deepl-srt-translate version
```

Make sure `~/.local/bin` is in your `$PATH` (add
`export PATH="$HOME/.local/bin:$PATH"` to your `~/.bashrc` if needed).

### Get a DeepL API key

1. Create a key at [deepl.com/pro-api](https://www.deepl.com/pro-api) — the
   **free plan** gives you 500,000 characters per month, which is a lot of
   subtitles.
2. Put the key in a file named `.env` in the directory you run the tool
   from (or in your home directory):

   ```bash
   echo 'DEEPL_API_KEY=your-key-here' > .env
   ```

Keys ending in `:fx` are free-plan keys and are routed to the free API host
automatically. Keep the `.env` file private — it is your billing identity.

### Translate your first file

```bash
deepl-srt-translate translate movie.srt movie.de.srt --target-lang=de
```

That's it. `movie.de.srt` is written next to the input with the **exact
same cue timings** — only the text is translated. A successful run prints:

```
Translated 8/8 captions -> out.srt
  mode: joined (separator "###")
  requests: 2 in 1 batch(es), fallbacks: 0
  billed characters: 449 (source characters: 233)
  identical after retry: 0, empty cues dropped: 0, elapsed: 0.0s
  detected source language(s): EN
```

Real-file scale for orientation: a typical 800-caption movie file bills
30–60 K characters.

What the lines mean:

- `mode` — `joined` batches many captions per request (cheapest); `multi`
  sends them individually (fallback for hostile content). Both preserve 1:1
  cue mapping.
- `billed characters` — what DeepL charges you for this file (source-side
  count, Unicode code points). For a rough budget: an 800-caption movie
  file typically bills 40–60 K characters.
- `fallbacks` — how many batches had to be re-translated in smaller pieces.
  `0` is the normal case; a handful is fine and already priced into the
  billed count.
- `detected source language(s)` — DeepL auto-detected the input language.
  Pass `--source-lang=en` to skip detection if you know it.

Useful variations:

```bash
deepl-srt-translate translate in.vtt out.srt --target-lang=en-US   # VTT in, SRT out
deepl-srt-translate translate in.srt out.srt --target-lang=de --source-lang=en
deepl-srt-translate translate in.srt out.srt --target-lang=pt-BR --formality=less
deepl-srt-translate translate in.srt out.de.srt --target-lang=de --dry-run   # cost estimate only: no API calls, no output file
deepl-srt-translate translate in.srt out.srt --target-lang=de --json        # machine-readable summary
```

On Windows, run it as `php deepl-srt-translate.phar translate ...` instead
of the bare name.

### Commands

```bash
deepl-srt-translate translate input.srt output.de.srt --target-lang=de   # the main thing
deepl-srt-translate usage          # your spend: DeepL account counter (+ journal summary if enabled)
deepl-srt-translate usage --account  # only the raw DeepL account usage (JSON)
deepl-srt-translate languages      # languages DeepL currently supports
deepl-srt-translate probe          # optional: verify separators ahead of a big job
deepl-srt-translate version        # print the version (same as --version)
deepl-srt-translate help           # full reference
```

`--version` (`-v`) and `--update` (`-u`) also work without a command:
`deepl-srt-translate --version`, `deepl-srt-translate --update=1.2.3`.

### Short flags

The everyday options have one-letter aliases — exactly equivalent to their
long forms, in both `=` and space form:

| Alias | Long form | | Alias | Long form |
|---|---|---|---|---|
| `-t de` / `-t=de` | `--target-lang` | | `-d` | `--dry-run` |
| `-s en` | `--source-lang` | | `-j` | `--json` |
| `-f less` | `--formality` | | `-q` | `--quiet` |
| `-o srt` | `--output-format` | | `-v` | `--version` |
| `-g <id>` | `--glossary-id` | | `-u` / `-u=1.2.3` | `--update` |
| `-e path/.env` | `--env-file` | | `-h` | `--help` |

Example: `deepl-srt-translate translate in.srt out.de.srt -t de -f less`
is the same as `... --target-lang=de --formality=less`. The advanced
batching/probe flags below are long-only.

### Parameter overview

Everyday flags — the ones worth knowing:

| Flag | Default | Meaning |
|---|---|---|
| `--target-lang=<lang>` | *(required)* | target language: `de`, `en-US`, `pt-BR`, … (`en` → `EN-GB`, `pt` → `PT-BR` by default) |
| `--source-lang=<lang>\|auto` | `auto` | input language; `auto` lets DeepL detect. Languages DeepL cannot accept as source (e.g. Serbian) warn and fall back to auto |
| `--formality=more\|less` | DeepL default | tone, where the target language supports it |
| `--output-format=srt\|vtt` | output file's extension | force the container format |
| `--dry-run` | off | plan the file and print the character cost — no API call, no output written |
| `--json` / `--quiet` | off | machine-readable summary / no summary |
| `--env-file=<path>` | `./.env` | where your key file lives |

Quality & content flags — the defaults are right for almost everything:

| Flag | Default | Meaning |
|---|---|---|
| `--retry-identical=0\|1` | `1` | retry captions DeepL returned unchanged (the passthrough symptom) |
| `--retry-script-anomaly=0\|1` | `1` | retry captions with wrong-alphabet contamination (e.g. Cyrillic surfacing in Dutch) |
| `--glossary-id=<id>` | none | apply a DeepL glossary |
| `--tag-handling=html\|xml` | off | DeepL tag protection (rarely useful — markup is already stripped on load) |

Batching & cost flags — tuned from live measurements; leave the defaults
unless you have a specific reason:

| Flag | Default | Meaning |
|---|---|---|
| `--mode=joined\|multi` | `joined` | `joined` = cheapest (many captions per request); `multi` = per-caption fallback |
| `--separator="<char>"` | probed | force a caption-boundary separator instead of probing |
| `--no-probe` / `--force-probe` | — | skip / redo the separator verification |
| `--probe-targets=DE,FR,NL,SL` | `DE,FR,NL,SL` | languages the separator is verified against |
| `--context-chars=1200` | `1200` | neighboring captions sent along as context (not billed) |
| `--max-chars-per-chunk=4000` | `4000` | characters per joined batch (halves automatically on failures) |
| `--max-cues-per-chunk=80` | `80` | captions per joined batch |
| `--max-texts-per-request=50` | `50` | DeepL's hard limit per `text[]` request |
| `--max-payload-bytes=98304` | 96 KiB | request size budget (DeepL allows 128 KiB) |

Network & accounting:

| Flag | Default | Meaning |
|---|---|---|
| `--timeout=30` / `--max-retries=5` | 30 / 5 | per-request timeout and retry budget (429/5xx retried automatically with backoff) |
| `--host=<url>` | DeepL hosts | API host override (proxy or testing) |
| `--api-key=<key>` | `.env` / environment | key on the command line instead of a file |
| `--usage-log=<path>` / `--no-usage-log` | off | enable/relocate the per-request spend journal (flag wins over the `DEEPL_USAGE_LOG` env var) |
| `--account` | - | with `usage`: print only the raw DeepL account-usage response (`/v2/usage`) |

All of these have `DEEPL_*` environment-variable equivalents
(`DEEPL_API_KEY`, `DEEPL_HOST`, `DEEPL_USAGE_LOG`, `DEEPL_PROBE_CACHE`,
`DEEPL_TIMEOUT`, `DEEPL_MAX_RETRIES`, `DEEPL_TARGET_VARIANT_EN`,
`DEEPL_TARGET_VARIANT_PT`) — see `deepl-srt-translate help`.

### Reading warnings

Lines starting with `warning:` are informational — the tool already
compensated or wants you to check something. Typical examples:

```
  warning: separator probe selected ### (verified against DE,FR,NL,SL)
  warning: batch #3: separator split mismatch - reducing joined batches to 2000 chars/40 cues for the rest of the file
  warning: 705 caption(s) contain scripts unexpected for JA - retrying them context-free
```

- The `probe` line tells you which separator DeepL verified for your
  target language (runs automatically on first use per language, then is
  cached for 30 days — costs a few cents' worth of small requests once).
- `reducing joined batches ...` / `... in multi mode` — the engine ate a
  separator on this content; the tool shrank the batches and continued.
  The output stays complete; only the cost ticks up slightly.
- `came back identical to the source` / `contain scripts unexpected for`
  — the tool detected DeepL passthrough or language contamination and
  re-tried those captions automatically. A follow-up warning like
  `still identical after retry (possible passthrough - inspect the
  output)` is the one worth checking in the output file; problems are
  never silent.

After translating, spot-check the output file — or run it through your
usual subtitle QA. Timing fidelity is structural (the tool never touches
timings), so anything to check is text, not sync.

### JSON output (`--json`)

For scripts, pipelines and service integrations: `--json` replaces the
human summary with a machine-readable envelope on stdout. Everything the
text summary says is in there, plus the full warning list:

```json
{
    "ok": true,
    "result": {
        "mode": "joined",
        "separator": "\"###\"",
        "input_file": "movie.srt",
        "output_file": "movie.de.srt",
        "format": "srt",
        "target_language": "DE",
        "source_language": null,
        "detected_source_languages": ["EN"],
        "cues_total": 8,
        "cues_translated": 8,
        "cues_dropped_empty": 0,
        "cues_identical": 0,
        "requests": 2,
        "requests_fallback": 0,
        "batches": 1,
        "source_characters": 233,
        "billed_characters": 449,
        "elapsed_seconds": 0.015,
        "warnings": [
            "separator probe selected \"###\" (verified against DE)",
            "6 caption(s) came back identical to the source - retrying them once"
        ],
        "dry_run": false
    }
}
```

How to consume it:

- `ok` — success flag; exit code is `0` exactly when `ok` is `true`. On
  failure the CLI exits non-zero and prints a plain-text error instead.
- `result.billed_characters` — the number to bill or budget against.
- `result.warnings` — the same lines the text summary shows; empty array
  on a clean run.
- `result` has the same fields as the library's result object
  (see [The result object](#the-result-object)) — the CLI is a thin
  wrapper around the library, so both integration styles give identical
  data.
- Works with `--dry-run` (cost estimate without side effects) — handy for
  pre-flight checks in automation.

### Keeping an eye on cost

```bash
deepl-srt-translate usage            # DeepL account counter + journal summary if enabled
deepl-srt-translate usage --account  # only the raw DeepL account-usage response
deepl-srt-translate usage --json     # machine-readable envelope (account counter + journal)
```

`--account` prints exactly the response of DeepL's account-usage
endpoint (`GET /v2/usage`) — pretty-printed JSON, nothing else:

```json
{
    "character_count": 1234,
    "character_limit": 500000
}
```

By default the CLI writes nothing to disk. If you want per-request
accounting — so a surprising bill can be traced back to individual
requests — point it at a journal file (one JSON line per billed request:
timestamp, characters, language pair):

```bash
deepl-srt-translate translate in.srt out.de.srt -t de --usage-log=var/usage-log.jsonl
deepl-srt-translate usage            # now also summarizes the journal
```

`--usage-log=<path>` enables the journal (or set `DEEPL_USAGE_LOG` in the
environment); `--no-usage-log` turns it off again. `--dry-run` plans a
file and prints the character count without calling the API at all —
use it before big jobs.

### Updating

```bash
deepl-srt-translate --update          # to the latest release
deepl-srt-translate --update=1.2.3    # to a specific version
```

## For developers

### Install

The package is on [Packagist](https://packagist.org/packages/ai-opensubtitles/deepl-srt-translator)
as `ai-opensubtitles/deepl-srt-translator`:

```bash
composer require ai-opensubtitles/deepl-srt-translator
```

Or work from a checkout:

```bash
git clone https://github.com/iceman1010/deepl-srt-translator.git
cd deepl-srt-translator && composer install
cp .env.example .env   # DEEPL_API_KEY=...
```

Real environment variables win over `.env`. The PHAR release is this exact
library with the CLI wrapped around it — nothing in the PHAR is not in the
library.

### Quickstart

```php
use DeeplSrtTranslator\CaptionTranslator;
use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\SeparatorProber;

// The HTTP client for DeepL's REST API. With a free-plan key (ending in ":fx")
// the free-API host is picked automatically.
$client = new DeeplClient(getenv('DEEPL_API_KEY'));

// What the separator prober is for:
// The cheapest way to translate subtitles is to glue MANY captions into ONE
// request, joined by a separator token (like "###"), and split them apart
// afterwards - this preserves the 1:1 cue mapping and costs far fewer
// requests. The catch: DeepL's engine sometimes eats or mangles such
// tokens, which would silently merge or lose captions.
// The prober runs a handful of small test translations ("canaries") to find
// a separator the engine provably keeps intact for your target language -
// before your real file is trusted to it.
//
// Is it necessary? No - translation works without it. If the probe is
// skipped or fails, the translator picks a best-effort separator and its
// per-batch recovery absorbs any losses automatically; when no separator
// survives at all it sends captions individually (slightly more requests).
// The probe is a cost optimizer, not a prerequisite. It runs once per
// language, its result is cached in the file below for 30 days, and it
// can be skipped entirely with the 'no_probe' option (or a fixed
// separator via 'separator').
$translator = new CaptionTranslator(
    $client,
    new SeparatorProber($client, __DIR__ . '/var/probe-cache.json'),
);

try {
    $result = $translator->translateFile('in.srt', 'out.srt', 'DE', 'EN', [
        'formality' => 'less',
    ]);
} catch (\DeeplSrtTranslator\SubtitleParseException $e) {
    // malformed input file - $e->getMessage() says where
} catch (\DeeplSrtTranslator\DeeplQuotaExceededException $e) {
    // DeepL account exhausted (HTTP 456) - never retried, surfaces immediately
} catch (\DeeplSrtTranslator\DeeplException $e) {
    // API failure after internal retries - $e->getMessage() carries DeepL's X-Trace-ID
}

// Summary of the run. "mode" tells which strategy was used:
// "joined" = batches with a verified separator (cheapest),
// "multi"  = captions sent individually (fallback).
printf(
    "%d/%d cues, %d billed chars, mode %s%s\n",
    $result->cues_translated,
    $result->cues_total,
    $result->billed_characters,
    $result->mode,
    $result->separator !== null ? " ({$result->separator})" : '',
);

// Text-quality issues DeepL caused (and the tool retried) are listed here,
// never silent. Empty on a clean run.
foreach ($result->warnings as $warning) {
    error_log("subtitle warning: {$warning}");
}

// Don't want an output file on disk? translateToString() takes everything
// except the output path and returns the complete translated subtitle
// content as a string (same options, same $result stats via the last
// argument - see the section below):
$content = $translator->translateToString('in.srt', 'DE', 'EN', [], $result);
```

That's the whole integration. Batching, separator probing, recovery and
quality gates are all inside `translateFile` — you get one call, one
result object, and an output file whose timings are the input's timings.

### Translate to a string (no output file)

If you don't want a second file on disk — the result goes into an HTTP
response, a database, or further in-memory processing — use
`translateToString()`. It takes everything except the output path and
returns the complete translated subtitle content as a string:

```php
use DeeplSrtTranslator\CaptionTranslator;
use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\SeparatorProber;

$client = new DeeplClient(getenv('DEEPL_API_KEY'));   // host auto-detected (":fx" -> free API)
$translator = new CaptionTranslator(
    $client,
    new SeparatorProber($client, __DIR__ . '/var/probe-cache.json'),
);

// no output path - the translated subtitle file comes back as a string
// (same format as the input, timings untouched). The optional $result
// reference collects the same stats and warnings translateFile() returns:
$content = $translator->translateToString('in.srt', 'DE', 'EN', [], $result);

// serve it, store it, transform it - it is just subtitle text:
header('Content-Type: application/x-subrip; charset=utf-8');
echo $content;

printf("%d cues, %d billed chars\n", $result->cues_translated, $result->billed_characters);
foreach ($result->warnings as $warning) {
    error_log("subtitle warning: {$warning}");
}
```

Everything else works exactly as with `translateFile()` — same options
(the output format follows the input extension unless you pass
`output_format`), same errors, same quality gates.

### The result object

`$result` is a `TranslationResult`. Read properties directly
(`$result->billed_characters`) or everything at once (`$result->toArray()`):

| Property | Meaning |
|---|---|
| `mode`, `separator` | effective strategy (`joined`/`multi`; separator label or `null` in multi) |
| `input_file`, `output_file`, `format` | what was translated where (format follows the output extension) |
| `target_language`, `source_language` | as you declared them |
| `detected_source_languages` | what DeepL observed (when auto-detecting) |
| `cues_total`, `cues_translated`, `cues_dropped_empty`, `cues_identical` | cue accounting — 1:1 mapping guaranteed, empty-text cues dropped by design |
| `requests`, `requests_fallback`, `batches` | request count, how many needed smaller-piece recovery, batch count |
| `source_characters`, `billed_characters` | your count vs. DeepL's billed count |
| `elapsed_seconds`, `warnings` | wall time and the full warning list (same lines the CLI prints) |

### Error handling

- `SubtitleParseException` — input file unreadable/malformed.
- `DeeplQuotaExceededException` — HTTP 456, account exhausted. Aborts
  immediately, never retried.
- `DeeplException` (base) — everything else after the client's internal
  retries: 429/529/5xx and transport errors are retried with exponential
  backoff + jitter honoring `Retry-After` (`timeout`/`max_retries`
  client options tune this). Messages carry DeepL's `X-Trace-ID` for
  support tickets.
- Per-file quality issues (passthrough, script anomalies, separator
  losses) are **not** exceptions — they are compensated automatically and
  reported in `warnings`.

### Options

`translateFile($in, $out, $target, $source, $options)` — all keys optional:

| Library key | CLI flag | Meaning |
|---|---|---|
| `mode` | `--mode` | `joined` (default) or `multi` |
| `separator` | `--separator` | force a separator, skip probing |
| `no_probe` / `force_probe` | `--no-probe` / `--force-probe` | skip / redo the live separator probe |
| `probe_targets` | `--probe-targets` | probe canary targets (default `DE,FR,NL,SL`) |
| `context_chars` | `--context-chars` | surrounding captions sent as unbilled context (default 1200) |
| `retry_identical` | `--retry-identical` | retry passthrough captions (default on) |
| `retry_script_anomaly` | `--retry-script-anomaly` | retry cross-script contamination (default on) |
| `max_chars_per_joined_chunk` | `--max-chars-per-chunk` | joined batch char budget (default 4000; halves adaptively on failure) |
| `max_cues_per_joined_chunk` | `--max-cues-per-chunk` | joined batch cue cap (default 80) |
| `formality` | `--formality` | `more` / `less` (where DeepL supports it) |
| `glossary_id` | `--glossary-id` | DeepL glossary id |
| `tag_handling` | `--tag-handling` | `html` / `xml` (rarely useful — markup is stripped on load) |
| `output_format` | `--output-format` | force output format (default: output extension) |
| `dry_run` | `--dry-run` | plan + count only, no API calls |

### Account usage

`DeeplClient::usage()` calls DeepL's `GET /v2/usage` endpoint and returns
the response as a plain array — exactly the fields the endpoint sent:

```php
$usage = $client->usage();
$usage['character_count'];   // characters used this billing period
$usage['character_limit'];   // your plan's character limit
```

The CLI exposes the same data: `deepl-srt-translate usage --account`
prints the raw response (pretty-printed JSON) and nothing else.

### Usage journal (for your own billing)

Every billed request appends one JSON line
(`{ts, billed_characters, target, source, texts}`) when the client has a
journal configured — opt-in on both sides: pass `--usage-log=<path>` on
the CLI, or the `usage_log` client option in the library:

```php
$client = new DeeplClient($key, null, ['usage_log' => __DIR__ . '/var/usage-log.jsonl']);
```

Failed and unbilled requests are never journaled. Summarize it for
reporting or billing your users:

```php
use DeeplSrtTranslator\UsageJournal;

$summary = UsageJournal::summarize(__DIR__ . '/var/usage-log.jsonl', since: new \DateTimeImmutable('monday this week'));
$summary['total'];    // ['requests' => int, 'characters' => int]
$summary['days'];     // ['2026-12-05' => ['requests' => int, 'characters' => int], ...]
```

## Limits and batching (researched, not assumed)

- `text[]`: at most **50 entries per request** → `multi` batches are capped.
- request body: at most **128 KiB** → this tool budgets 96 KiB of text per
  batch for the JSON envelope.
- joined batches are additionally capped at 30 cues — live-measured against
  the engine, which merges adjacent short captions (swallowing separators)
  once a joined batch grows beyond ~30–40 cues.
- billing counts **source** characters (Unicode code points) — the summary
  shows DeepL's billed count via `show_billed_characters` alongside its own.
- `context` is not billed.

## Compatibility: `^0.3.10 || ^1.0`

### Known limitations (upstream library behavior, verified by tests)

- **Overlapping cue timestamps**: the `mantas-done/subtitles` loader clamps
  an overlapping cue's end time to the next cue's start on load (cue
  `9.0→10.0` followed by `9.5→…` comes out as `9.0→9.5`). Start times, cue
  order and count are exact; output is round-trip stable. Overlapping SRT
  is malformed input; DeepL never sees timings anyway.
- **HTML-ish markup**: stripped on load, before the reader library parses
  the content — tags *with* attributes too (`<font color=#00FF00>`). The
  library alone only partially strips those (it consumed `<font ` but
  leaked `color=#00FF00>` into payloads, where the engine copied the
  garbage into translated captions and the `#` remnants corrupted `###`
  separator joins at every batch size — live uk→es case, 2026-12-04).
  The tagged *text* survives translation, the markup does not.
  Positioning tags (`{\an8}`), SDH conventions (`[MUSIC]`,
  `[DOOR CREAKS]`) and ♪ markers survive as plain text (live-verified).
  Bare `<` not followed by a letter (`<3`, `a < b`) is untouched.
- **Same-language jobs** (en→en) echo by design; a warning is recorded.


The parser bridge detects the installed `mantas-done/subtitles` line at
runtime and normalizes both to the same internal format:

| | 0.3.x (legacy) | 1.x |
|---|---|---|
| API | static `Subtitles::loadString()` | `loadFromString()` with content sniffing |
| empty cues at load | kept | dropped |
| strict validation | none | opt-in (not used here) |
| output | CRLF, renumbered 1..N | same |

Empty-text cues are always dropped from the *output* on both lines, and the
legacy parser's quirks (whitespace cues) are counted in
`cues_dropped_empty`. The test suite runs twice: against the root 1.x tree
and against a pinned 0.3.10 fixture (see below).

## Testing

```bash
composer test          # unit + http + integration
composer test-legacy   # same pipeline against mantas-done/subtitles 0.3.10
```

All API tests run against a local mock DeepL server
(`tests/mock-server/`) — **no API key or network needed**. Fixtures are
synthetic (self-authored); real subtitle files are copyrighted and never
belong in this repository (see `.gitignore`).

## Repository layout

```
bin/deepl-srt-translate    CLI entry point
src/                       library (DeeplClient, CaptionTranslator, SeparatorProber, …)
tests/                     phpunit suites + mock server + fixtures
tests/compat/legacy/       isolated 0.3.10 fixture (own vendor tree)
.env.example               configuration template
```

`deepl-problems.md` documents the original DeepL failure catalog this tool
was designed to eliminate.
