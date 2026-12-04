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

## Install

### PHAR (end users)

A self-contained PHAR is attached to every [GitHub release](https://github.com/iceman1010/deepl-srt-translator/releases)
(built automatically when `VERSION` changes and tests pass). No composer,
no checkout — just PHP >= 8.1 with the phar, mbstring and json extensions:

```bash
curl -LO https://github.com/iceman1010/deepl-srt-translator/releases/latest/download/deepl-srt-translator.phar
chmod +x deepl-srt-translator.phar
mv deepl-srt-translator.phar ~/.local/bin/deepl-srt-translate   # or /usr/local/bin
deepl-srt-translate version

# later, self-update to the latest release (or a specific one):
deepl-srt-translate --update
deepl-srt-translate --update=1.2.3
```

The PHAR keeps its state in the working directory: `.env` is picked up from
the CWD first, and the probe cache / usage journal are written to
`$PWD/var/` (override with `--probe-targets`/`--usage-log` or the
`DEEPL_PROBE_CACHE`/`DEEPL_USAGE_LOG` env vars as usual).

### Development checkout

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
| `--max-cues-per-chunk=80` | secondary guard for one joined batch (short-cue files stay bounded even when the char budget would allow more) |
| `--max-chars-per-chunk=4000` | character budget per joined batch — the binding limit on normal dialogue. Live-measured with the certified `###`: clean to 16 KB on the most hostile content found; 4000 keeps a 4× margin. On a failed batch the budget halves for the rest of the file (floor 500) |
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
