#!/bin/sh
# Assemble index.html from src/*.html and expand the {i:name} icon shorthand.
# Run from anywhere: sh build.sh
set -e
cd "$(dirname "$0")"
cat src/*.html | sed 's/{i:\([a-z0-9-]*\)}/<svg class="icon" aria-hidden="true"><use href="#i-\1"\/><\/svg>/g' > index.html

# Syntax-check the inline script when Node is available.
if command -v node >/dev/null 2>&1; then
  tmp="${TMPDIR:-/tmp}/hub-check-$$.js"
  awk '/^<script>$/{f=1;next}/^<\/script>$/{f=0}f' index.html > "$tmp"
  node --check "$tmp" && echo "script ok"
  rm -f "$tmp"
fi

# Every icon that is used must exist in the sprite.
for n in $(grep -o 'href="#i-[a-z0-9-]*"' index.html | sort -u | sed 's/href="#i-//;s/"//'); do
  grep -q "id=\"i-$n\"" index.html || echo "MISSING ICON: $n"
done
# Every in-page link must point at a view that exists.
for n in $(grep -o 'href="#[a-z0-9-]*"' index.html | grep -v '#i-' | sort -u | sed 's/href="#//;s/"//'); do
  grep -q "id=\"v-$n\"" index.html || echo "MISSING VIEW: $n"
done
wc -c index.html
