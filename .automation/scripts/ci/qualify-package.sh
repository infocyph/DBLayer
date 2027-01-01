#!/usr/bin/env bash
set -euo pipefail

project=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../.." && pwd -P)
cd "$project"
work=$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/dblayer-package.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT

composer --no-plugins --no-scripts archive --format=tar --dir="$work" --file=dblayer
mkdir "$work/archive"
tar -xf "$work/dblayer.tar" -C "$work/archive"

git ls-files -z -- src | sort -z > "$work/tracked"
(cd "$work/archive" && find src -type f -print0 | sort -z) > "$work/packaged"
cmp "$work/tracked" "$work/packaged"
while IFS= read -r -d '' path; do
    cmp "$path" "$work/archive/$path"
done < "$work/tracked"
for path in vendor tests .automation .github docs graphify-out phpforge composer.lock; do
    if [[ -e "$work/archive/$path" || -L "$work/archive/$path" ]]; then
        printf 'Unexpected archive entry: %s\n' "$path" >&2
        exit 1
    fi
done
printf 'Verified %s tracked runtime files.\n' "$(git ls-files -- src | wc -l)"
sha256sum "$work/dblayer.tar"

for lane in core intermix runwire combined; do
    fixture="$work/$lane"
    mkdir "$fixture"
    php "$project/.automation/scripts/ci/package-smoke.php" manifest "$lane" > "$fixture/composer.json"
    composer --working-dir="$fixture" update --no-dev --no-plugins --no-scripts \
        --no-interaction --prefer-dist --no-progress --optimize-autoloader
    composer --working-dir="$fixture" check-platform-reqs --no-dev
    php -d "auto_prepend_file=$fixture/vendor/autoload.php" \
        "$project/.automation/scripts/ci/package-smoke.php" smoke "$lane"
done
