<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Orchestrates a whole subtitle-file translation with strict 1:1 cue
 * mapping: the file is parsed locally, only caption TEXT is sent to
 * DeepL's text endpoint, and the translated text is written back onto the
 * original timings. DeepL never sees the timings, so the re-segmentation
 * / backward-merge / drift failure classes of the document endpoint are
 * structurally impossible.
 *
 * Two batching strategies:
 *
 *  - "joined" (default): caption texts are fused with a separator into a
 *    single text value per batch. The engine sees real dialogue context
 *    (sentence fragments that span cues), and the separator marks the cue
 *    boundaries. The separator is probed live (SeparatorProber) or can be
 *    forced via options. If a batch's translation cannot be split back
 *    into the exact number of segments - or came back as an echo - the
 *    batch is recovered by half-splitting (keeping in-batch context),
 *    falling back to "multi" mode below the split floor; two consecutive
 *    full-batch failures switch the remaining batches to multi.
 *
 *  - "multi": each caption is one entry of the text[] array (max 50 per
 *    request, per the API). Officially supported batching; each entry is
 *    translated independently, so the surrounding captions are supplied
 *    via the (unbilled) `context` parameter.
 */
final class CaptionTranslator
{
    /**
     * Recursion bound for half-split recovery of failed joined batches:
     * depth 0 splits into halves, depth 1 into quarters, then multi mode
     * takes over. Live data shows halves almost always succeed (the merge
     * trigger is content-specific, not size-monotonic), so deeper recovery
     * would only burn requests in pathological conditions.
     */
    private const MAX_RECOVERY_DEPTH = 2;

    /**
     * @param array{
     *     mode?: string,
     *     separator?: ?string,
     *     no_probe?: bool,
     *     force_probe?: bool,
     *     probe_targets?: list<string>,
     *     max_texts_per_request?: int,
     *     max_payload_bytes?: int,
     *     max_cues_per_joined_chunk?: int,
     *     max_chars_per_joined_chunk?: int,
     *     context_chars?: int,
     *     retry_identical?: bool,
     *     retry_script_anomaly?: bool,
     *     formality?: string,
     *     glossary_id?: string,
     *     tag_handling?: string,
     *     model_type?: string,  // 'latency_optimized' (default) or 'quality_optimized'
     *     output_format?: ?string,
     *     dry_run?: bool,
     * } $options
     */
    public function __construct(
        private readonly DeeplClient $client,
        private readonly ?SeparatorProber $prober = null,
    ) {
    }

    /**
     * Translate a subtitle file; the output keeps the input's cue timings
     * 1:1 (empty-text cues are dropped - see README) and format.
     *
     * $sourceLang: null or 'auto' = DeepL detects the input language.
     *
     * @throws SubtitleParseException
     * @throws DeeplException
     */
    public function translateFile(
        string $inputPath,
        string $outputPath,
        string $targetLang,
        ?string $sourceLang = null,
        array $options = [],
    ): TranslationResult {
        [$result] = $this->translateInternal($inputPath, $outputPath, $targetLang, $sourceLang, $options);

        return $result;
    }

    /**
     * Translate a subtitle file and return the translated subtitle content
     * as a string instead of writing an output file - same translation,
     * same 1:1 cue mapping, just no second file on disk. The container
     * format follows the input extension (or the 'output_format' option).
     *
     * $sourceLang: null or 'auto' = DeepL detects the input language.
     *
     * The optional $result parameter receives the same TranslationResult
     * translateFile() returns - pass a variable to get the warning list
     * and the billed-character count:
     *
     *   $content = $translator->translateToString('in.srt', 'DE', 'EN', [], $result);
     *
     * @throws SubtitleParseException
     * @throws DeeplException
     */
    public function translateToString(
        string $inputPath,
        string $targetLang,
        ?string $sourceLang = null,
        array $options = [],
        ?TranslationResult &$result = null,
    ): string {
        [$result, $content] = $this->translateInternal($inputPath, null, $targetLang, $sourceLang, $options);

        return $content;
    }

    /**
     * Shared core of translateFile()/translateToString(): parse the input,
     * translate, rebuild the cues, render the subtitle content; write it
     * to $outputPath only when an output path is given.
     *
     * @param array<string, mixed> $options
     * @return array{0: TranslationResult, 1: string} result object and rendered subtitle content
     * @throws SubtitleParseException
     * @throws DeeplException
     */
    private function translateInternal(
        string $inputPath,
        ?string $outputPath,
        string $targetLang,
        ?string $sourceLang,
        array $options,
    ): array {
        // 'auto' (any case) is accepted as an explicit spelling of
        // auto-detection - identical to null, mirroring the CLI's
        // --source-lang=auto handling (LangCodes::source()).
        if (is_string($sourceLang) && strcasecmp(trim($sourceLang), 'auto') === 0) {
            $sourceLang = null;
        }

        // Normalize known target spellings to DeepL-style codes: 'en' becomes
        // 'EN-US' (the default English variant), 'en_gb' becomes 'EN-GB', etc.
        // Codes outside the static snapshot (DeepL's newer languages) pass
        // through unchanged - the API is the authority for the live list.
        if (is_string($targetLang) && $targetLang !== '') {
            try {
                $targetLang = LangCodes::target($targetLang);
            } catch (\InvalidArgumentException) {
                // unknown to the snapshot: send as-is, DeepL validates
            }
        }

        $bridge = new SubtitlesBridge();
        $cues = $bridge->load($inputPath);
        $inputFormat = strtolower(pathinfo($inputPath, PATHINFO_EXTENSION));
        $outputFormat = $options['output_format']
            ?? ($outputPath !== null
                ? (strtolower(pathinfo($outputPath, PATHINFO_EXTENSION)) ?: ($inputFormat !== '' ? $inputFormat : 'srt'))
                : ($inputFormat !== '' ? $inputFormat : 'srt'));

        $started = hrtime(true);

        $data = [
            'mode' => $options['mode'] ?? 'joined',
            'separator' => null,
            'input_file' => $inputPath,
            'output_file' => $outputPath,
            'format' => $outputFormat,
            'target_language' => $targetLang,
            'source_language' => $sourceLang,
            'detected_source_languages' => [],
            'cues_total' => count($cues),
            'cues_translated' => 0,
            'cues_dropped_empty' => 0,
            'cues_identical' => 0,
            'requests' => 0,
            'requests_fallback' => 0,
            'batches' => 0,
            'source_characters' => 0,
            'billed_characters' => 0,
            'elapsed_seconds' => 0.0,
            'warnings' => [],
            'dry_run' => (bool) ($options['dry_run'] ?? false),
        ];

        // ---- collect translatable caption texts ------------------------------
        $work = [];
        foreach ($cues as $index => $cue) {
            $text = implode("\n", $cue['lines']);
            if (trim($text) === '') {
                $data['cues_dropped_empty']++;
                continue;
            }
            $work[$index] = $text;
        }

        if ($work === []) {
            $data['warnings'][] = 'nothing to translate: the file contains no caption text';
        }

        // DeepL cannot accept every language as source_lang (e.g. Serbian);
        // refusing would block deliverables that auto-detection handles -
        // degrade loudly instead of failing (mirrors production behavior)
        if ($sourceLang !== null && !LangCodes::isSupportedSource($sourceLang)) {
            $data['warnings'][] = sprintf('source language %s is not supported by DeepL - using auto-detection', $sourceLang);
            $sourceLang = null;
            $data['source_language'] = null;
        }

        $sameLanguage = $sourceLang !== null && LangCodes::baseCode($sourceLang) === LangCodes::baseCode($targetLang);
        if ($sameLanguage) {
            $data['warnings'][] = sprintf('source language (%s) and target language (%s) are the same - captions will be echoed', $sourceLang, $targetLang);
        }

        // ---- choose strategy ---------------------------------------------------
        $mode = strtolower((string) ($options['mode'] ?? 'joined'));
        $separator = null;

        if ($work !== [] && $mode === 'joined' && !$data['dry_run']) {
            $separator = $this->resolveSeparator($work, $targetLang, $options, $data);
            if ($separator === null) {
                $mode = 'multi';
                $data['warnings'][] = 'no usable separator found - using per-caption batching (multi mode)';
            }
        } elseif ($work !== [] && $mode === 'joined' && $data['dry_run']) {
            $separator = $this->dryRunSeparator($work, $options);
        }
        $data['mode'] = $mode;
        $data['separator'] = $separator === null ? null : self::separatorLabel($separator);

        // ---- translate ----------------------------------------------------------
        $translations = $work !== [] && !$data['dry_run']
            ? $this->translateAll($work, $mode, $separator, $targetLang, $sourceLang, $sameLanguage, $options, $data)
            : $work; // dry run: plan only, keep the source texts as placeholders

        // ---- optional retry round for identical (possibly echoed) captions ------
        $retryIdentical = array_key_exists('retry_identical', $options)
            ? filter_var($options['retry_identical'], FILTER_VALIDATE_BOOLEAN)
            : true;
        if ($translations !== [] && $retryIdentical && !$sameLanguage && !$data['dry_run']) {
            $this->retryIdentical($work, $translations, $targetLang, $sourceLang, $options, $data);
        }

        // ---- script-anomaly gate: context-free retry of contaminated captions --
        $retryAnomaly = array_key_exists('retry_script_anomaly', $options)
            ? filter_var($options['retry_script_anomaly'], FILTER_VALIDATE_BOOLEAN)
            : true;
        if ($translations !== [] && $retryAnomaly && !$sameLanguage && !$data['dry_run']) {
            $this->retryScriptAnomalies($work, $translations, $targetLang, $sourceLang, $options, $data);
        }

        // ---- rebuild output file ------------------------------------------------
        $outCues = [];
        $n = 0;
        foreach ($cues as $index => $cue) {
            if (!isset($translations[$index])) {
                continue; // dropped empty cue
            }
            $lines = self::textToLines((string) $translations[$index]);
            if ($lines === []) {
                $data['warnings'][] = sprintf('cue #%d: empty translation - keeping the source text', $index + 1);
                $lines = $cue['lines'];
            }
            $outCues[] = ['start' => $cue['start'], 'end' => $cue['end'], 'lines' => $lines];
            $n++;
        }
        $data['cues_translated'] = $n;

        $content = $bridge->content($outCues, is_string($outputFormat) && $outputFormat !== '' ? $outputFormat : 'srt');

        if ($outputPath !== null && !$data['dry_run']) {
            if (file_put_contents($outputPath, $content) === false) {
                throw new SubtitleParseException("cannot write subtitle file: {$outputPath}");
            }
        }

        $data['elapsed_seconds'] = round((hrtime(true) - $started) / 1e9, 3);

        return [new TranslationResult($data), $content];
    }

    /**
     * Translate all collected caption texts with the chosen strategy.
     *
     * @param array<int, string> $work index => text
     * @return array<int, string> index => translated text
     * @throws DeeplException
     */
    private function translateAll(
        array $work,
        string $mode,
        ?string $separator,
        string $targetLang,
        ?string $sourceLang,
        bool $sameLanguage,
        array $options,
        array &$data,
    ): array {
        $planner = new BatchPlanner($options);
        $indices = array_keys($work);
        $texts = array_values($work);
        $flatten = $separator === "\n";
        $prepared = $flatten ? array_map(static fn (string $t): string => self::flattenText($t), $texts) : $texts;

        $translations = [];

        if ($mode === 'joined' && $separator !== null) {
            // Adaptive batch budget: on a failed joined batch the character
            // budget halves for the rest of the file (4000 -> 2000 -> 1000
            // -> 500 floor). The engine's separator-merging threshold is
            // content- and pair-specific (#127 en->es is clean at 4000,
            // uk->es needs ~1000), so the file teaches us its own limit;
            // clean files keep the large in-batch context.
            $defaultBudget = (int) ($options['max_chars_per_joined_chunk'] ?? BatchPlanner::MAX_CHARS_PER_JOINED_CHUNK);
            $defaultCueCap = (int) ($options['max_cues_per_joined_chunk'] ?? 80);
            $charBudget = $defaultBudget;
            $cueCap = $defaultCueCap;
            $cursor = 0;
            $batchNumber = 0;
            $consecutiveJoinedFailures = 0;
            $totalJoinedFailures = 0;
            $stickyMulti = false;
            while ($cursor < count($prepared)) {
                $activePlanner = $charBudget === $defaultBudget && $cueCap === $defaultCueCap
                    ? $planner
                    : new BatchPlanner(['max_chars_per_joined_chunk' => $charBudget, 'max_cues_per_joined_chunk' => $cueCap]);
                $chunks = $activePlanner->planJoined(array_slice($prepared, $cursor), $separator);
                $chunk = $chunks[0];
                $batchNumber++;
                $chunkIndices = array_slice($indices, $cursor, count($chunk));
                $chunkTexts = array_slice($prepared, $cursor, count($chunk));
                $data['source_characters'] += array_sum(array_map('mb_strlen', $chunkTexts));

                if ($stickyMulti) {
                    // two consecutive joined batches already failed for this
                    // pair - the engine demonstrably eats separators here, so
                    // stop paying for a doomed joined attempt per batch.
                    // Re-plan through multi's 50-text cap: joined chunks can
                    // be larger than one multi request may carry.
                    $subOffset = 0;
                    foreach ($planner->planMulti($chunkTexts) as $subChunk) {
                        $subIndices = array_slice($chunkIndices, $subOffset, count($subChunk));
                        $this->translateMulti($subIndices, $subChunk, $targetLang, $sourceLang, $options, $data, $translations, $prepared, $cursor + $subOffset, $cursor + $subOffset + count($subChunk));
                        $subOffset += count($subChunk);
                    }
                    $cursor += count($chunk);
                    continue;
                }

                $joined = implode($separator, $chunkTexts);
                $context = $this->buildContext($prepared, $cursor, $cursor + count($chunk), (int) ($options['context_chars'] ?? 1200));

                $response = $this->callClient([$joined], $targetLang, $sourceLang, $context, $options, $data);
                $output = $response->firstText();
                $parts = self::splitOnSeparator($output, $separator, $chunk);

                $echoed = trim($output) === trim($joined);
                if ($parts === null || ($echoed && !$sameLanguage)) {
                    $data['requests_fallback']++;
                    $consecutiveJoinedFailures++;
                    $totalJoinedFailures++;
                    $reason = $parts === null ? 'separator split mismatch' : 'translation echoed the input';
                    if ($consecutiveJoinedFailures >= 2 && $cursor + count($chunk) < count($prepared)) {
                        $stickyMulti = true;
                        $data['warnings'][] = sprintf('batch #%d: %s - joined mode failed twice in a row, remaining batches in multi mode', $batchNumber, $reason);
                    } elseif ($totalJoinedFailures >= 3 && $cursor + count($chunk) < count($prepared)) {
                        // scattered failures: the budget ladder found no size
                        // the engine respects for this content (e.g. source
                        // carries markup the engine mangles into separator
                        // characters). Stop paying for doomed joined
                        // attempts; multi with context is the same cost.
                        $stickyMulti = true;
                        $data['warnings'][] = sprintf('batch #%d: %s - %d joined batches failed in this file, remaining batches in multi mode', $batchNumber, $reason, $totalJoinedFailures);
                    } elseif ($charBudget > BatchPlanner::MIN_ADAPTIVE_BUDGET) {
                        $charBudget = max(BatchPlanner::MIN_ADAPTIVE_BUDGET, intdiv($charBudget, 2));
                        $cueCap = max(10, intdiv($cueCap, 2));
                        $data['warnings'][] = sprintf('batch #%d: %s - reducing joined batches to %d chars/%d cues for the rest of the file', $batchNumber, $reason, $charBudget, $cueCap);
                    } else {
                        $data['warnings'][] = sprintf('batch #%d: %s - recovering via half-sized joined batches', $batchNumber, $reason);
                    }
                    $this->translateChunkRecovery($chunkIndices, $chunkTexts, $separator, $targetLang, $sourceLang, $sameLanguage, $options, $data, $translations, $prepared);
                    $cursor += count($chunk);
                    continue;
                }

                $consecutiveJoinedFailures = 0;
                foreach ($chunkIndices as $k => $index) {
                    $translations[$index] = $parts[$k];
                }
                $cursor += count($chunk);
            }

            $data['batches'] = $batchNumber;
            return $translations;
        }

        // multi mode
        $chunks = $planner->planMulti($texts);
        $data['batches'] = count($chunks);
        $offset = 0;
        foreach ($chunks as $chunk) {
            $chunkIndices = array_slice($indices, $offset, count($chunk));
            $offset += count($chunk);
            $data['source_characters'] += array_sum(array_map('mb_strlen', $chunk));
            $this->translateMulti($chunkIndices, $chunk, $targetLang, $sourceLang, $options, $data, $translations, $texts, $offset - count($chunk), $offset);
        }

        return $translations;
    }

    /**
     * Translate a set of captions through the text[] array mode (also used
     * as the automatic fallback for failed joined batches).
     *
     * @param list<int> $chunkIndices
     * @param list<string> $chunkTexts
     * @param array<int, string> $translations filled by reference
     * @param list<string>|null $allTexts context source (optional)
     */
    private function translateMulti(
        array $chunkIndices,
        array $chunkTexts,
        string $targetLang,
        ?string $sourceLang,
        array $options,
        array &$data,
        array &$translations,
        ?array $allTexts = null,
        int $from = 0,
        int $to = 0,
    ): void {
        $context = $allTexts !== null
            ? $this->buildContext($allTexts, $from, $to, (int) ($options['context_chars'] ?? 1200))
            : '';

        $response = $this->callClient($chunkTexts, $targetLang, $sourceLang, $context, $options, $data);
        foreach ($chunkIndices as $k => $index) {
            $translations[$index] = $response->translations[$k]['text'];
        }
    }

    /**
     * Recover a failed joined batch without throwing away all in-batch
     * context: split the batch into halves and translate each half as its
     * own joined batch. The engine's separator-merging trigger is
     * content-specific and deterministic (the same text merges every
     * time), but it is not size-monotonic across content - halves of a
     * failed batch usually translate cleanly, keeping cue-to-cue context
     * alive where a full multi-mode fallback would lose it entirely.
     *
     * Halves that fail again recurse deeper, bounded by MAX_RECOVERY_DEPTH;
     * at or below the 4-caption floor, multi mode takes over (a tiny join
     * has nothing left to preserve - multi is the same cost without the
     * risk).
     *
     * @param list<int> $chunkIndices global caption indexes
     * @param list<string> $chunkTexts prepared caption texts
     * @param array<int, string> $translations filled by reference
     * @param list<string>|null $allTexts context source (prepared texts)
     */
    private function translateChunkRecovery(
        array $chunkIndices,
        array $chunkTexts,
        string $separator,
        string $targetLang,
        ?string $sourceLang,
        bool $sameLanguage,
        array $options,
        array &$data,
        array &$translations,
        ?array $allTexts = null,
        int $depth = 0,
    ): void {
        $count = count($chunkTexts);
        if ($count <= 4 || $depth >= self::MAX_RECOVERY_DEPTH) {
            $from = $chunkIndices[0] ?? 0;
            $this->translateMulti($chunkIndices, $chunkTexts, $targetLang, $sourceLang, $options, $data, $translations, $allTexts, $from, $from + $count);
            return;
        }

        $mid = intdiv($count + 1, 2);
        foreach ([[0, $mid], [$mid, $count]] as [$start, $end]) {
            $halfIndices = array_slice($chunkIndices, $start, $end - $start);
            $halfTexts = array_slice($chunkTexts, $start, $end - $start);
            $joined = implode($separator, $halfTexts);
            $context = $allTexts !== null
                ? $this->buildContext($allTexts, $halfIndices[0], $halfIndices[0] + count($halfTexts), (int) ($options['context_chars'] ?? 1200))
                : '';

            $response = $this->callClient([$joined], $targetLang, $sourceLang, $context, $options, $data);
            $output = $response->firstText();
            $parts = self::splitOnSeparator($output, $separator, $halfTexts);
            $echoed = trim($output) === trim($joined);

            if ($parts === null || ($echoed && !$sameLanguage)) {
                $data['requests_fallback']++;
                $data['warnings'][] = sprintf(
                    'recovery: %d-caption half still failed%s - splitting again',
                    count($halfTexts),
                    $depth + 1 >= self::MAX_RECOVERY_DEPTH ? ' (max recovery depth)' : '',
                );
                $this->translateChunkRecovery($halfIndices, $halfTexts, $separator, $targetLang, $sourceLang, $sameLanguage, $options, $data, $translations, $allTexts, $depth + 1);
                continue;
            }

            foreach ($halfIndices as $k => $index) {
                $translations[$index] = $parts[$k];
            }
        }
    }

    /**
     * One API call with shared parameters + bookkeeping.
     *
     * @param list<string> $texts
     * @throws DeeplException
     */
    private function callClient(
        array $texts,
        string $targetLang,
        ?string $sourceLang,
        string $context,
        array $options,
        array &$data,
    ): TranslateResponse {
        $params = [
            'split_sentences' => (string) ($options['split_sentences'] ?? 'nonewlines'),
            'preserve_formatting' => (bool) ($options['preserve_formatting'] ?? true),
        ];
        if ($context !== '') {
            $params['context'] = $context;
        }
        foreach (['formality', 'glossary_id', 'tag_handling', 'model_type'] as $key) {
            if (isset($options[$key])) {
                $params[$key] = $options[$key];
            }
        }

        $response = $this->client->translate($texts, $targetLang, $sourceLang, $params);
        $data['requests']++;
        $data['billed_characters'] += $response->billedCharacters;

        $detected = $response->detectedSourceLanguage();
        if ($detected !== null) {
            if (!in_array($detected, $data['detected_source_languages'], true)) {
                $data['detected_source_languages'][] = $detected;
            }
        }

        return $response;
    }

    /**
     * Retry captions whose translation came back identical to the source
     * (the classic partial-passthrough symptom) once, individually.
     *
     * @param array<int, string> $work
     * @param array<int, string> $translations modified by reference
     */
    private function retryIdentical(
        array $work,
        array &$translations,
        string $targetLang,
        ?string $sourceLang,
        array $options,
        array &$data,
    ): void {
        $identical = [];
        foreach ($work as $index => $text) {
            if (isset($translations[$index]) && self::looksTranslatable($text) && trim((string) $translations[$index]) === trim($text)) {
                $identical[$index] = $text;
            }
        }
        if ($identical === []) {
            return;
        }

        $data['warnings'][] = sprintf('%d caption(s) came back identical to the source - retrying them once', count($identical));

        $indices = array_keys($identical);
        $texts = array_values($identical);
        $planner = new BatchPlanner($options);
        $chunks = $planner->planMulti($texts);
        $offset = 0;
        foreach ($chunks as $chunk) {
            $chunkIndices = array_slice($indices, $offset, count($chunk));
            $retry = [];
            $this->translateMulti($chunkIndices, $chunk, $targetLang, $sourceLang, $options, $data, $retry);
            foreach ($chunkIndices as $k => $index) {
                if (isset($retry[$index]) && trim($retry[$index]) !== trim((string) $identical[$index])) {
                    $translations[$index] = $retry[$index];
                    unset($identical[$index]);
                }
            }
            $offset += count($chunk);
        }

        $data['cues_identical'] = count($identical);
        if ($identical !== []) {
            $data['warnings'][] = sprintf('%d caption(s) still identical after retry (possible passthrough - inspect the output)', count($identical));
        }
    }

    /**
     * Script-anomaly gate: captions whose output contains scripts that are
     * neither legitimate for the target language nor inherited from the
     * source caption are retried once context-free. This is the verified
     * mitigation for the live en->nl #27 chimera ("toxкологически"): a
     * fragment translated mid-batch with topical framing hybridized scripts;
     * the isolated caption translated cleanly.
     *
     * Captions whose anomaly survives the retry keep their translation and
     * get a warning - the validator rejects such files, so shipping one
     * silently is never an option.
     *
     * @param array<int, string> $work
     * @param array<int, string> $translations modified by reference
     */
    private function retryScriptAnomalies(
        array $work,
        array &$translations,
        string $targetLang,
        ?string $sourceLang,
        array $options,
        array &$data,
    ): void {
        $allowed = ScriptAnomaly::allowedFor(LangCodes::baseCode($targetLang));
        $anomalous = [];
        foreach ($work as $index => $text) {
            $hit = ScriptAnomaly::findAnomalous((string) ($translations[$index] ?? ''), $allowed, $text);
            if ($hit !== null) {
                $anomalous[$index] = ['text' => $text, 'hit' => $hit];
            }
        }
        if ($anomalous === []) {
            return;
        }

        $data['warnings'][] = sprintf(
            '%d caption(s) contain scripts unexpected for %s - retrying them context-free',
            count($anomalous),
            $targetLang,
        );

        $indices = array_keys($anomalous);
        $texts = array_map(static fn (array $a): string => $a['text'], $anomalous);
        $planner = new BatchPlanner($options);
        $chunks = $planner->planMulti(array_values($texts));
        $offset = 0;
        foreach ($chunks as $chunk) {
            $chunkIndices = array_slice($indices, $offset, count($chunk));
            $retry = [];
            // no context on purpose: context + fragmentation is the trigger
            $this->translateMulti($chunkIndices, $chunk, $targetLang, $sourceLang, $options, $data, $retry);
            foreach ($chunkIndices as $k => $index) {
                $clean = isset($retry[$index])
                    && ScriptAnomaly::findAnomalous((string) $retry[$index], $allowed, (string) $texts[$index]) === null;
                if ($clean) {
                    $translations[$index] = $retry[$index];
                }
            }
            $offset += count($chunk);
        }

        $remaining = 0;
        foreach ($anomalous as $index => $a) {
            if (ScriptAnomaly::findAnomalous((string) ($translations[$index] ?? ''), $allowed, (string) $a['text']) !== null) {
                $remaining++;
                $data['warnings'][] = sprintf(
                    'cue #%d: output still contains %s characters unexpected for %s (example: %s)',
                    $index + 1,
                    $a['hit']['script'],
                    $targetLang,
                    $a['hit']['examples'],
                );
            }
        }
        $data['script_anomalies_retried'] = count($anomalous);
        $data['script_anomalies_remaining'] = $remaining;
    }

    /**
     * Resolve the separator for joined mode: explicit option, probed
     * winner, then unprobed defaults - each checked against the file's own
     * texts so the separator cannot collide with caption content.
     *
     * The live probe (when enabled) targets the actual translation
     * language, so a working separator is verified for exactly the
     * language pair this file will use.
     *
     * @param array<int, string> $work
     * @param array<int, string> $data result stats (warnings appended)
     */
    private function resolveSeparator(array $work, string $targetLang, array $options, array &$data): ?string
    {
        $explicit = $options['separator'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            if ($explicit === "\n" || !self::anyContains($work, $explicit)) {
                return $explicit;
            }
            $data['warnings'][] = sprintf('separator %s collides with caption text - trying other candidates', self::separatorLabel($explicit));
        }

        if (empty($options['no_probe']) && $this->prober !== null) {
            $probeTargets = $options['probe_targets'] ?? [];
            if ($probeTargets === []) {
                $probeTargets = [$targetLang];
            }

            // Content-collision pre-flight: a separator whose character
            // appears ANYWHERE in the source is disqualified before any
            // API call. Live forensics (uk->es #042, 2026-12-04): the file
            // carried 37 '#' characters inside <font color=#...> tags, and
            // the engine corrupted ### joins at every batch size - both
            // swallowing and duplicating separators - while the generic
            // probe canaries passed. Each corrupted batch re-bills via
            // recovery, so excluding colliding candidates up front is the
            // cheapest possible fix (zero API cost).
            $banned = [];
            foreach (SeparatorProber::CANDIDATES as $candidate) {
                if (self::candidateCollides($work, $candidate)) {
                    $banned[] = $candidate;
                }
            }
            $candidates = $banned === []
                ? null
                : array_values(array_diff(SeparatorProber::CANDIDATES, $banned));
            if ($banned !== []) {
                $data['warnings'][] = 'excluding separator candidate(s) whose character(s) appear in the source: ' . implode(', ', array_map([self::class, 'separatorLabel'], $banned));
            }

            try {
                $probe = $this->prober->probe($probeTargets, !empty($options['force_probe']), $candidates);
                if (is_string($probe['separator'] ?? null) && $probe['separator'] !== '') {
                    $selected = $probe['separator'];
                    if ($selected === "\n") {
                        // the probe's last-resort candidate survived, but a
                        // newline join flattens cue-internal line structure
                        // and CJK engines inflate newline counts at volume -
                        // multi with context is the stronger tool whenever
                        // newline is the best survivor (live it->ja: newline
                        // "won", 3 joined batches failed, then multi anyway)
                        $data['warnings'][] = sprintf('separator probe only survivor is %s - using multi mode with context', self::separatorLabel($selected));
                        return null;
                    }
                    if (self::anyContains($work, $selected)) {
                        $data['warnings'][] = sprintf('probed separator %s collides with caption text - using multi mode', self::separatorLabel($selected));
                        return null;
                    }

                    $data['warnings'][] = sprintf('separator probe selected %s (verified against %s)', self::separatorLabel($selected), implode(',', $probe['targets'] ?? []));
                    return $selected;
                }

                // The probe tested fragment AND volume canaries per target
                // and every candidate failed at least one leg (e.g. ja/ko
                // engines eat or mangle every separator at volume). Joined
                // mode would mean paying for separator losses on every
                // batch - multi mode with context is correct by
                // construction and costs no extra billing.
                $data['warnings'][] = sprintf('separator probe found no separator that survives %s - using multi mode with context', implode(',', $probeTargets));

                return null;
            } catch (DeeplException $e) {
                $data['warnings'][] = 'separator probe failed (' . $e->getMessage() . ') - using fallback candidates';
            }
        }

        // No probe possible (disabled, no prober, or probe API errors):
        // best-effort candidate order, per-batch fallback absorbs losses.
        foreach (SeparatorProber::UNPROBED_CANDIDATES as $candidate) {
            if (!self::candidateCollides($work, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * A candidate collides when any of its characters appears anywhere in
     * the source captions. For single-character candidates this equals the
     * exact-match check; for multi-character tokens like ### it is
     * deliberately stricter - one '#' in a <font color=#...> tag is enough
     * for the engine to corrupt ### joins (uk->es #042, 2026-12-04).
     */
    private static function candidateCollides(array $work, string $candidate): bool
    {
        if ($candidate === "\n") {
            return false;
        }

        foreach (preg_split('//u', $candidate, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (self::anyContains($work, $char)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Separator selection for dry runs (no API calls, no probe).
     *
     * @param array<int, string> $work
     */
    private function dryRunSeparator(array $work, array $options): ?string
    {
        $explicit = $options['separator'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            return $explicit === "\n" || !self::anyContains($work, $explicit) ? $explicit : null;
        }

        foreach (SeparatorProber::UNPROBED_CANDIDATES as $candidate) {
            if (!self::candidateCollides($work, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Context window around a chunk: the last captions before it and the
     * first captions after it (not translated, not billed - pure context).
     *
     * @param list<string> $texts
     */
    private function buildContext(array $texts, int $from, int $to, int $maxChars): string
    {
        if ($maxChars <= 0) {
            return '';
        }

        $parts = [];
        for ($i = max(0, $from - 2); $i < $from; $i++) {
            if (isset($texts[$i])) {
                $parts[] = self::flattenText($texts[$i]);
            }
        }
        for ($i = $to; $i < min(count($texts), $to + 2); $i++) {
            if (isset($texts[$i])) {
                $parts[] = self::flattenText($texts[$i]);
            }
        }

        $context = implode(' ', array_filter($parts, static fn (string $p): bool => trim($p) !== ''));

        return mb_strlen($context) > $maxChars ? mb_substr($context, 0, $maxChars) : $context;
    }

    /**
     * Split a joined translation back into caption segments.
     * Returns null when the segment count does not match, a segment is
     * empty, or a segment contains no letter at all - the last rule catches
     * misplaced separators (a lone quote/bracket around a boundary was
     * observed live against JA) - the caller then falls back to multi mode
     * for that batch.
     *
     * @return list<string>|null
     */
    /**
     * Split the translated joined text back into caption segments and
     * validate each segment against its SOURCE caption:
     *
     *   - an empty segment is always corruption (separator swallowed at
     *     a boundary - source cues are never empty, they are dropped
     *     upstream)
     *   - a letterless segment is corruption ONLY when the source caption
     *     has letters (separator misplaced into the caption body - the
     *     live JA "#" case). Letterless SOURCE captions (music notes,
     *     numbers) translate to letterless segments legitimately; live
     *     verification showed rejecting those burned ~11K chars per file
     *     on recovery for batches that were actually perfect
     *     (2026-12-04 proxy forensics, #127 en->es)
     *
     * @param list<string> $chunkTexts source captions, same order as segments
     * @return list<string>|null null when the output is corrupt
     */
    private static function splitOnSeparator(string $text, string $separator, array $chunkTexts): ?array
    {
        $parts = explode($separator, $text);
        if (count($parts) !== count($chunkTexts)) {
            return null;
        }

        $trimmed = array_map('trim', $parts);
        foreach ($trimmed as $k => $part) {
            if ($part === '') {
                return null;
            }
            $sourceHasLetters = isset($chunkTexts[$k]) && preg_match('/\p{L}/u', $chunkTexts[$k]) === 1;
            if (!$sourceHasLetters) {
                continue;
            }
            if (preg_match('/\p{L}/u', $part) !== 1) {
                return null;
            }
        }

        return $trimmed;
    }

    private static function textToLines(string $text): array
    {
        $lines = array_map('trim', explode("\n", str_replace("\r\n", "\n", $text)));

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    private static function flattenText(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function looksTranslatable(string $text): bool
    {
        return mb_strlen($text) >= 4 && preg_match('/\p{L}/u', $text) === 1;
    }

    /**
     * @param array<int, string> $texts
     */
    private static function anyContains(array $texts, string $needle): bool
    {
        foreach ($texts as $text) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function separatorLabel(string $separator): string
    {
        return match ($separator) {
            "\n" => 'newline',
            "\r\n" => 'crlf',
            default => '"' . $separator . '"',
        };
    }
}
