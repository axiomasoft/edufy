#!/usr/bin/env bash
set -euo pipefail

# Generates ephemeral dev CA + per-service Wire TLS certs for local multi-service HTTPS testing.
OUT_DIR="${1:-storage/hybrid/dev-wire-tls}"
mkdir -p "$OUT_DIR"

if [ ! -f "$OUT_DIR/ca.key" ]; then
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes \
        -keyout "$OUT_DIR/ca.key" -out "$OUT_DIR/ca.pem" -days 365 \
        -subj "/CN=Edufy Dev Wire CA" 2>/dev/null
fi

for svc in admin ai commerce community content files government identity moderation notifications platform public school student; do
    if [ ! -f "$OUT_DIR/$svc.crt" ]; then
        openssl req -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes \
            -keyout "$OUT_DIR/$svc.key" -out "$OUT_DIR/$svc.csr" \
            -subj "/CN=$svc-http" 2>/dev/null
        printf 'subjectAltName=DNS:%s-http,DNS:localhost,IP:127.0.0.1\n' "$svc" > "$OUT_DIR/$svc.ext"
        openssl x509 -req -in "$OUT_DIR/$svc.csr" -CA "$OUT_DIR/ca.pem" -CAkey "$OUT_DIR/ca.key" \
            -CAcreateserial -out "$OUT_DIR/$svc.crt" -days 365 -extfile "$OUT_DIR/$svc.ext" 2>/dev/null
        rm -f "$OUT_DIR/$svc.csr" "$OUT_DIR/$svc.ext"
    fi
done
echo "wire-tls: generated dev CA & 14 service certs in $OUT_DIR"
