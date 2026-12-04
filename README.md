# deepl-srt-translator

Translate subtitle files (SRT, VTT and friends) through DeepL's **text**
translation API — with strict **1:1 cue mapping**. Timings never leave your
machine, so the failure classes of DeepL's *document* translation are
structurally impossible.

PHP ≥ 8.1 · no runtime dependencies except `mantas-done/subtitles`
(`^0.3.10 || ^1.0`, both supported) · curl with a stream fallback.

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
  separator character into one text value, giving the engine full dialogue
  context (fragments that span cues), then split back apart on the same
  separator. The separator is chosen by a **live probe** (`probe` command)
  that verifies a candidate character survives translation unchanged for
  your target language(s), and is checked against the file's own text so it
  can't collide with real content. If a batch cannot be split back into the
  exact number of non-empty, letter-bearing segments — or comes back as an
  echo — that batch is automatically retried in `multi` mode. After **two
  consecutive joined failures** the remaining batches of the file go to
  `multi` directly (the engine has demonstrated it eats separators for this
  pair; no point paying for another doomed joined attempt per batch).
- **`multi`** — each caption is one entry of the `text[]` array (officially
  supported batching, max 50 entries/request). Each entry is translated
  independently, so the surrounding captions are supplied as `context`
  (unbilled) to compensate.

Caption texts that come back identical to the source are retried once
individually (the classic partial-passthrough symptom) and reported.

A **script-anomaly gate** additionally guards the output: captions whose
letters use a script that is neither legitimate for the target language nor
inherited from the source caption (e.g. Cyrillic surfacing in Dutch) are
retried once **context-free** — the verified fix for DeepL's cross-script
chimeras (live en→nl case: "tox screen" translated mid-batch as
"toxкологически"). Anomalies that survive the retry are reported as
warnings, never shipped silently. Disable with `--retry-script-anomaly=0`.

## Install

```bash
composer install
```

Create your key file (never commit it — `.env` is git-ignored):

```bash
cp .env.example .env
# edit .env: DEEPL_API_KEY=...
```

Keys ending in `:fx` are routed to `api-free.deepl.com` automatically; all
others to `api.deepl.com`. Real environment variables win over `.env`.

## Usage

```bash
bin/deepl-srt-translate translate input.srt output.srt --target-lang=de
bin/deepl-srt-translate probe            # find a separator that survives
bin/deepl-srt-translate usage            # billing-period consumption + journal
bin/deepl-srt-translate languages        # live language list
```

Recommended first step after setup: run `probe` once. It costs a few small
requests, verifies each separator candidate against your target languages
(English → `DE,FR,NL,SL` by default) and caches the result per API key in
`var/probe-cache.json`. Translations then probe lazily for their own target
language if no cached result matches. Cache entries expire after **30 days**
and are stamped with the acceptance-rule version — DeepL's separator
handling is known to change server-side over time (separators stable for
years have broken), so results are re-verified rather than trusted forever.

Common options (see `deepl-srt-translate help` for all):

| Option | Meaning |
|---|---|
| `--target-lang=de` | target language (ISO or DeepL codes; `en` → `EN-GB` default, `pt` → `PT-BR`) |
| `--source-lang=en\|auto` | source language, `auto` = DeepL detects (default). Languages DeepL cannot accept as `source_lang` (e.g. Serbian) **warn and degrade to auto-detection** instead of failing |
| `--mode=joined\|multi` | batching strategy (default `joined`) |
| `--separator="¶"` | force a separator (`\n`, `\u2417`, …) instead of probing |
| `--no-probe` / `--force-probe` | skip / redo the live separator probe |
| `--dry-run` | plan batches and count characters, no API calls, no output |
| `--json` / `--quiet` | machine-readable summary / no summary |
| `--env-file=path` | explicit `.env` location (default: `./.env`) |
| `--retry-identical=0` | disable the identical-caption retry round |
| `--retry-script-anomaly=0` | disable the script-anomaly retry gate |
| `--context-chars=1200` | caption context sent per request, unbilled |
| `--max-cues-per-chunk=30` | blast-radius bound for one joined batch; also the empirical sweet spot — the engine demonstrably starts merging adjacent cues into one caption above ~30–40 joined cues, which would force the whole batch to fall back |
| `--output-format=srt` | force the output format (default: output extension) |

Exit codes: `0` success · `1` translation/API failure · `2` usage/config
error. API errors carry DeepL's `X-Trace-ID` for support tickets; HTTP 456
(quota exhausted) aborts immediately and is never retried; 429/529/5xx and
transport errors are retried with exponential backoff + jitter, honoring
`Retry-After`.

## Usage accounting

Every billed request appends one JSON line to `var/usage-log.jsonl`
(git-ignored) — timestamp, billed characters, language pair, text count.
Failed and unbilled requests are never journaled. Check it any time:

```bash
bin/deepl-srt-translate usage            # account counter + last 7 days
bin/deepl-srt-translate usage --json     # machine-readable, full day list
```

Disable with `--no-usage-log`, relocate with `--usage-log=<path>` (or
`DEEPL_USAGE_LOG`). Library users opt in via the client:
`new DeeplClient($key, null, ['usage_log' => __DIR__ . '/var/usage-log.jsonl'])`.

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

## Library use

```php
use DeeplSrtTranslator\CaptionTranslator;
use DeeplSrtTranslator\DeeplClient;
use DeeplSrtTranslator\SeparatorProber;

$client = new DeeplClient(getenv('DEEPL_API_KEY')); // host auto-detected
$translator = new CaptionTranslator($client, new SeparatorProber($client, __DIR__ . '/var/probe-cache.json'));

$result = $translator->translateFile('in.srt', 'out.srt', 'DE', 'EN', [
    // 'separator' => '¶',      // force instead of probing
    // 'mode' => 'multi',
]);

$result->toArray(); // ['cues_translated' => ..., 'billed_characters' => ..., 'warnings' => [...]]
```

## Testing

```bash
composer test          # unit + http + integration (93 tests)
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
