#!/bin/bash
#
# Builds the AA JavaScript library from aajslib-common.js:
#
#   javascript/aajslib-jquery.js       aa-jslib@2 and @3, readable
#   javascript/aajslib-jquery.min.js   the same minified - this is what loads
#   javascript/aajslib-legacy.min.js   aa-jslib@1 - the same functions followed by Prototype
#
# Each build is described by its aajslib-*-src.js: the marker line
#   INCLUDE_AAJSLIB_COMMON AA__LEGACY=true|false
# is replaced by aajslib-common.js with the word AA__LEGACY replaced by that value,
# so that the minifier can drop the branches of the other build.
#
# Both are minified the same way (directives=false: -c alone removes "use strict"
# and the library would run sloppy). Prototype is only added: it reads the names of
# function arguments from the source, so it must not be mangled, and it does not
# change - prototype-bundle.min.js is its ready form.
#
#   dev/aajslib/build.sh             after every edit of aajslib-common.js; then bump
#                                    AA_JS_VERSION in include/constants.php
#   dev/aajslib/build.sh prototype   also prototype-bundle.min.js again - after a change
#                                    of javascript/prototype/*.js or prototype-ext.js
#
# Needs uglify-js 3. When uglifyjs is not in PATH, give the command in UGLIFYJS:
#   UGLIFYJS="node /path/to/uglify-js/bin/uglifyjs" dev/aajslib/build.sh
#
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
js="$(cd "$here/../../javascript" && pwd)"
bundle="$here/prototype-bundle.min.js"

case "${1:-}" in
    ''|prototype) ;;
    *) echo "usage: $(basename "$0") [prototype]" >&2; exit 1 ;;
esac

read -r -a uglify <<< "${UGLIFYJS:-uglifyjs}"
command -v "${uglify[0]}" > /dev/null || { echo "uglifyjs not found - give the command in UGLIFYJS" >&2; exit 1; }

# everything is built here first: a failed build leaves the tree as it was
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

if [ "${1:-}" = prototype ]; then
    # no -c -m: Prototype finds $super by the name of the argument
    # --comments: the licences ask for their notice (the head of each library) to stay in copies
    "${uglify[@]}" "$js/prototype/prototype.js" "$js/prototype/prototip.js" "$js/prototype/control.tabs.js" \
        "$here/prototype-ext.js" --comments '/copyright|licen[cs]e/i' -o "$tmp/bundle.min.js"
else
    cp "$bundle" "$tmp/bundle.min.js"
fi
[ -s "$tmp/bundle.min.js" ] || { echo "$bundle is empty - run $(basename "$0") prototype" >&2; exit 1; }

# readable and minified build of aajslib-<name>-src.js into $tmp
build() {
    local src="$here/aajslib-$1-src.js" out="$tmp/aajslib-$1.js" legacy
    legacy="$(sed -n 's/^INCLUDE_AAJSLIB_COMMON AA__LEGACY=\(true\|false\)$/\1/p' "$src")"
    [ -n "$legacy" ] || { echo "$src: no line INCLUDE_AAJSLIB_COMMON AA__LEGACY=true|false" >&2; exit 1; }

    # comment lines keep the word - they explain it
    sed "/^[[:space:]]*\(\/\/\|\/\*\|\*\)/!s/\bAA__LEGACY\b/$legacy/g" "$here/aajslib-common.js" > "$tmp/common.js"
    sed "\#^INCLUDE_AAJSLIB_COMMON#{
        r $tmp/common.js
        d
    }" "$src" > "$out"

    "${uglify[@]}" "$out" -c directives=false -m -o "$tmp/aajslib-$1.min.js"
    # the minified file has no comments, so the word there is code that was not replaced
    if grep -q 'AA__LEGACY' "$tmp/aajslib-$1.min.js"; then
        echo "$src: AA__LEGACY left in the code" >&2; exit 1
    fi
}

build jquery
build legacy
{ cat "$tmp/aajslib-legacy.min.js"; echo; cat "$tmp/bundle.min.js"; } > "$tmp/legacy-with-prototype.min.js"

# cat into the files of the tree, so that they keep their permissions
[ "${1:-}" = prototype ] && cat "$tmp/bundle.min.js" > "$bundle"
cat "$tmp/aajslib-jquery.js"             > "$js/aajslib-jquery.js"
cat "$tmp/aajslib-jquery.min.js"         > "$js/aajslib-jquery.min.js"
cat "$tmp/legacy-with-prototype.min.js"  > "$js/aajslib-legacy.min.js"

echo "built: $js/aajslib-jquery.js, aajslib-jquery.min.js, aajslib-legacy.min.js"
