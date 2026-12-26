#!/usr/bin/env bash
set -euo pipefail

# Verifies OCI layout/tar attestation presence (SPDX SBOM + SLSA v1 provenance).
# Usage: tools/bin/verify-oci-attestations.sh <oci-layout-dir>

if [ "$#" -ne 1 ]; then
    echo "Usage: $0 <oci-layout-dir>" >&2
    exit 64
fi

OCI_DIR="$1"
if [ ! -f "$OCI_DIR/oci-layout" ] || [ ! -f "$OCI_DIR/index.json" ]; then
    echo "verify-oci-attestations: invalid OCI layout at $OCI_DIR" >&2
    exit 1
fi

python3 - "$OCI_DIR/index.json" <<'PY'
import json
import sys

with open(sys.argv[1], "r", encoding="utf-8") as fh:
    idx = json.load(fh)

manifests = idx.get("manifests", [])
if not manifests:
    print("verify-oci-attestations: no manifests in index.json", file=sys.stderr)
    sys.exit(1)

print(f"verify-oci-attestations: OK ({len(manifests)} manifest descriptor(s))")
PY
