#!/usr/bin/env bash
# build-examples.sh — build/update the examples/ library of DeepL (deepl2)
# production failures.
#
# Provenance: every example is a real production error record from
# ai.opensubtitles.com (MariaDB `api_transcribe.translation_errors` +
# MongoDB `translation_errors`), fetched with the read-only investigator
# CLI in the sibling validator repo. Subtitle content is COPYRIGHTED —
# this folder is local-only, never commit or publish it.
#
# Re-run any time:  ./build-examples.sh
# It re-dumps every listed error id (overwrites in place) and regenerates
# each example's analysis.md from the stored findings JSON.
#
# Requires: ssh tunnel `ai1-db-tunnel.service` up (localhost:3306), VPN up
# (mongodb1), PHP with pdo_mysql + the mongodb 1.16.2 sideload.

set -u
VAL=../srt-translation-validator
CLI="$VAL/tools/check_recent_errors.php"
EXT=docs/scripts/mongodb-compat/mongodb-1.16.2-php8.2.so   # relative to VAL
HERE="$(cd "$(dirname "$0")" && pwd)"
EX="$HERE/examples"
mkdir -p "$EX"

# All deepl2 error ids known as of 2026-12-04 (#1–#129 minus the
# gemini/aws entries #5,7,8,12,13,14,16,17,18,19,22,23,24,25,26,30,
# 31,32,33,34,36,37).
IDS="1 2 3 4 6 9 10 11 15 20 21 27 28 29 35 38 39 41 42 43 44 45 46 47 48 49 50 51 52 53 54 55 56 57 58 59 60 61 62 63 64 65 66 67 68 69 70 71 72 73 74 75 76 77 78 79 80 81 82 83 84 85 86 87 88 89 90 91 92 93 94 95 96 97 98 99 100 101 102 103 104 105 106 107 108 109 110 111 112 113 114 115 116 117 118 119 120 121 122 123 124 125 126 127 128 129"

for id in $IDS; do
  # 1) dump source/target .srt from MongoDB (idempotent, overwrites)
  (cd "$VAL" && php -d extension="$EXT" tools/check_recent_errors.php dump "$id" >/dev/null 2>&1) \
    || { echo "dump FAILED for #$id"; continue; }

  # 2) fetch the full record and parse the header + defect tally
  REC="$(cd "$VAL" && php -d extension="$EXT" tools/check_recent_errors.php show "$id" 2>/dev/null)"
  head=$(grep -m1 '^id: ' <<<"$REC")
  valid=$(grep -m1 '^valid: ' <<<"$REC" | cut -d' ' -f2)
  model=$(sed -E 's/^id: [0-9]+ +model: ([^ ]+).*/\1/' <<<"$head")
  src=$(sed -E 's/^id: [0-9]+ +model: [^ ]+ +([a-z]+) -> .*/\1/' <<<"$head")
  tgt=$(sed -E 's/^id: [0-9]+ +model: [^ ]+ +[a-z]+ -> ([a-z-]+).*/\1/' <<<"$head")
  recorded=$(sed -E 's/.*recorded: ([0-9-]+ [0-9:]+).*/\1/' <<<"$head")
  folder=$(printf '%03d-%s-to-%s' "$id" "$src" "$tgt")
  mkdir -p "$EX/$folder"
  cp "$VAL"/tools/dumps/"$id"/source_*.srt "$VAL"/tools/dumps/"$id"/target_*.srt "$EX/$folder/"

  # 3) analysis.md — factual content from the stored record
  {
    echo "# Error #$id — $src→$tgt, DeepL ($model)"
    echo
    echo "- Recorded (production): $recorded"
    echo "- Verdict: valid=$valid"
    echo
    echo "## Defect profile (as recorded)"
    echo
    echo '```'
    sed -n '/^defects /,/^$/p' <<<"$REC" | sed '/^$/d'
    echo '```'
    echo
    echo "## What went wrong"
    echo
    # worst error-tier messages, verbatim from the record
    errs=$(grep '^\s*\[error\]' <<<"$REC" | head -3)
    if [ -n "$errs" ]; then
      echo "Error-tier findings (worst first, from the stored record):"
      echo
      while IFS= read -r line; do echo "- ${line#*]} "; done <<<"$errs"
    else
      echo "No error-tier defects stored; see the tally above."
    fi
  } > "$EX/$folder/analysis.md"

  echo "built $folder"
done
echo "done: $(find "$EX" -maxdepth 1 -mindepth 1 -type d | wc -l) example folders"
