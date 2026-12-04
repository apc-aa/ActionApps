#!/bin/bash
#
# Replaces the INCLUDE_AAJSLIB_COMMON marker in one aajslib-*-src.js with the
# contents of aajslib-common.js, and writes the result to its runtime location.
#
#   dev/aajslib/aajslib-legacy-src.js  ->  javascript/aajslib-legacy.js
#
# Usage:  merge_common_js.sh aajslib-jquery-src.js       (bare name or path)
#
# The marker line also says what AA__LEGACY is in that build (AA__LEGACY=true|false);
# the word is replaced by that value in the code of the common part, so that the
# minifier can drop the branches of the other build.
#
# This only produces the readable build. What actually loads is the minified
# file, so follow up with:
#
#   uglifyjs javascript/aajslib-jquery.js -c directives=false -m -o javascript/aajslib-jquery.min.js
#   uglifyjs javascript/aajslib-legacy.js                          -o javascript/aajslib-legacy.min.js
#
# (directives=false: -c alone removes "use strict" and the library would run sloppy;
# no -c -m for the legacy build: Prototype reads the names of function arguments
# from the source) and bump AA_JS_VERSION in include/constants.php.
#
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
common_js="$here/aajslib-common.js"
out_dir="$(cd "$here/../../javascript" && pwd)"

input_js="${1:-}"
[ -n "$input_js" ] || { echo "usage: $(basename "$0") <name>-src.js" >&2; exit 1; }
# accept a bare filename as well as a path, from any working directory
[ -f "$input_js" ] || input_js="$here/$(basename "$input_js")"
[ -f "$input_js" ] || { echo "no such input: $input_js" >&2; exit 1; }

filename="$(basename "$input_js")"
output_js="$out_dir/${filename/-src/}"

legacy="$(sed -n 's/^INCLUDE_AAJSLIB_COMMON AA__LEGACY=\(true\|false\)$/\1/p' "$input_js")"
[ -n "$legacy" ] || { echo "$filename: no line INCLUDE_AAJSLIB_COMMON AA__LEGACY=true|false" >&2; exit 1; }

common_tmp="$(mktemp)"
trap 'rm -f "$common_tmp"' EXIT
# comment lines keep the word - they explain it
sed "/^[[:space:]]*\(\/\/\|\/\*\|\*\)/!s/\bAA__LEGACY\b/$legacy/g" "$common_js" > "$common_tmp"

sed "\#^INCLUDE_AAJSLIB_COMMON#{
    r $common_tmp
    d
}" "$input_js" > "$output_js"

if grep -n 'AA__LEGACY' "$output_js" | grep -v '^[0-9]*:[[:space:]]*\(//\|/\*\|\*\)'; then
    echo "$filename: AA__LEGACY left in the code" >&2; exit 1
fi

echo "built: $output_js"
