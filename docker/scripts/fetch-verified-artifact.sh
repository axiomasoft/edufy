#!/usr/bin/env bash
set -euo pipefail

# Supply-chain verified artifact downloader (S16).
# Usage: fetch-verified-artifact.sh <https-url> <expected-sha256> <dest-file>

if [ "$#" -ne 3 ]; then
    echo "Usage: $0 <https-url> <expected-sha256> <dest-file>" >&2
    exit 64
fi

URL="$1"
SHA256="$2"
DEST="$3"

case "$URL" in
    https://*) ;;
    *) echo "fetch-verified-artifact: only https:// URLs allowed" >&2; exit 1 ;;
esac

tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT

curl --fail --silent --show-error --location --proto '=https' --tlsv1.2 --output "$tmp" "$URL"
printf '%s  %s\n' "$SHA256" "$tmp" | sha256sum --strict --check -
mv "$tmp" "$DEST"
