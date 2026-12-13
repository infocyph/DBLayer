#!/usr/bin/env bash
set -euo pipefail

# Install a pinned current SQLite into the runner's temporary directory only.
version=3.55.0
archive=sqlite-amalgamation-3550000.zip
digest=d1ae05ff834bde94ce8d795034d3727ea12fae09711b96703539ba580b824214
: "${RUNNER_TEMP:?}" "${GITHUB_ENV:?}"
work="$RUNNER_TEMP/dblayer-sqlite-$version"
mkdir -p "$work"
curl --fail --silent --show-error --location --proto '=https' --tlsv1.2 \
    --retry 3 --output "$work/$archive" "https://sqlite.org/2026/$archive"
actual="$(openssl dgst -sha3-256 "$work/$archive" | awk '{print $NF}')"
[[ "$actual" == "$digest" ]] || { echo 'SQLite source checksum mismatch' >&2; exit 1; }
unzip -oq "$work/$archive" -d "$work"
cc -O2 -fPIC -shared -Wl,-soname,libsqlite3.so.0 \
    -DSQLITE_THREADSAFE=1 -DSQLITE_ENABLE_COLUMN_METADATA \
    -DSQLITE_ENABLE_FTS5 -DSQLITE_ENABLE_RTREE -DSQLITE_ENABLE_DBSTAT_VTAB \
    -DSQLITE_ENABLE_STAT4 -DSQLITE_ENABLE_MATH_FUNCTIONS \
    -DSQLITE_ENABLE_UNLOCK_NOTIFY -DSQLITE_ENABLE_PREUPDATE_HOOK \
    -DSQLITE_ENABLE_SESSION -DSQLITE_USE_URI=1 \
    "$work/sqlite-amalgamation-3550000/sqlite3.c" -o "$work/libsqlite3.so.0" -ldl -lpthread -lm
library_path="$work${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
LD_LIBRARY_PATH="$library_path" php -r '
    $pdo = new PDO("sqlite::memory:");
    $version = $pdo->query("SELECT sqlite_version()")->fetchColumn();
    if ($version !== "3.55.0") {
        fwrite(STDERR, "PDO SQLite did not load the required runtime: " . $version . PHP_EOL);
        exit(1);
    }
    $pdo->exec("CREATE TABLE probe (id INTEGER)");
    $pdo->exec("ALTER TABLE probe ADD CONSTRAINT positive CHECK (id > 0)");
    $pdo->exec("ALTER TABLE probe DROP CONSTRAINT positive");
    echo "PDO SQLite " . $version . " native ALTER verified" . PHP_EOL;
'
printf 'LD_LIBRARY_PATH=%s\n' "$library_path" >> "$GITHUB_ENV"
