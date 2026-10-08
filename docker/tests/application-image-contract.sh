#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
# A2 checks materialized source. Actual final layers/rollout belong to D3.
exec python3 docker/tests/owner-artifact-contract.py "$@"
