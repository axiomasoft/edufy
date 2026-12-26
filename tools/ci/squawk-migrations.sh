#!/usr/bin/env bash
set -euo pipefail

# Lint changed PostgreSQL 19 migration files using Squawk (.squawk.toml).
SQUAWK_BIN="${SQUAWK:-squawk}"
if ! command -v "$SQUAWK_BIN" >/dev/null 2>&1 && [ ! -x "$SQUAWK_BIN" ]; then
    echo "squawk-migrations: squawk binary not found: $SQUAWK_BIN" >&2
    exit 2
fi

if [ "$#" -eq 0 ]; then
    echo "squawk-migrations: no changed migrations"
    exit 0
fi

rc=0
for file in "$@"; do
    [ -f "$file" ] || continue
    echo "squawk-migrations: scanning $file"
    # Extract static SQL strings from Laravel Schema::/DB::statement() migrations without booting prod DB.
    sql=$(php -r '
        $code = (string) file_get_contents($argv[1]);
        if (preg_match_all("/(?:DB::statement|DB::unprepared)\\s*\\(\\s*(?:<<<[\x27\"]?SQL[\x27\"]?\\R(.*?)\\RSQL|\x27([^\x27]*)\x27|\"([^\"]*)\")/si", $code, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $stmt = trim($hit[1] ?: ($hit[2] ?: $hit[3]));
                if ($stmt !== "") {
                    echo rtrim($stmt, ";").";\n";
                }
            }
        }
    ' "$file")
    if [ -z "$sql" ]; then
        continue
    fi
    if ! printf '%s\n' "$sql" | "$SQUAWK_BIN" --config .squawk.toml; then
        rc=1
    fi
done
exit "$rc"
