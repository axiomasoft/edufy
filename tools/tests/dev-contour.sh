#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/bin" "$tmp/runtime"
python3 - "$tmp/runtime/docker.sock" <<'PY'
import socket
import sys
with socket.socket(socket.AF_UNIX) as server:
    server.bind(sys.argv[1])
PY

cat > "$tmp/bin/docker" <<'STUB'
#!/usr/bin/env bash
set -eu
printf '%s|%s\n' "$*" "${DOCKER_HOST:-}" >> "$STUB_TRACE"
case "$*" in
    'context show') echo "${STUB_CONTEXT:-default}" ;;
    'info --format {{.ServerVersion}}')
        [[ ${STUB_INFO:-fail} == ok || ${DOCKER_HOST:-} == "unix://$XDG_RUNTIME_DIR/docker.sock" ]] || exit 1
        echo 29.9.3 ;;
    'compose version --short')
        [[ ${STUB_VERSION:-} != missing ]] || exit 1
        echo "${STUB_VERSION:-2.24.4}" ;;
    'compose up') printf '%s\n' "${DOCKER_HOST:-unset}" ;;
    'compose '*config' --quiet') ;;
    *) echo "unexpected docker command: $*" >&2; exit 90 ;;
esac
STUB
chmod +x "$tmp/bin/docker"

stub() {
    env -u DOCKER_HOST -u DOCKER_CONTEXT -u EDUFY_WORKSPACE_REQUIRE_COMPOSE \
        PATH="$tmp/bin:$PATH" XDG_RUNTIME_DIR="$tmp/runtime" STUB_TRACE="$tmp/trace" "$@"
}

expect_version_failure() {
    local version=$1 status=0
    shift
    : > "$tmp/trace"
    stub STUB_INFO=ok STUB_VERSION="$version" "$@" >"$tmp/out" 2>&1 || status=$?
    [[ $status == 2 ]]
    grep -Fq 'docker compose >= 2.24.4 required' "$tmp/out"
    if grep -Eq '^compose .*(up|config --quiet)\|' "$tmp/trace"; then
        cat "$tmp/trace" >&2
        return 1
    fi
}

expect_version_failure 2.20.0 tools/bin/workspace-env run docker compose up
expect_version_failure malformed tools/bin/workspace-env check
expect_version_failure missing tools/bin/workspace-env check
: > "$tmp/trace"
stub STUB_INFO=ok STUB_VERSION=v2.24.4+desktop.1 tools/bin/workspace-env check
grep -Fq 'config --quiet|' "$tmp/trace"
[[ $(stub STUB_INFO=ok tools/bin/workspace-env run docker compose up) == unset ]]
: > "$tmp/trace"
[[ $(stub DOCKER_HOST=unix:///custom.sock tools/bin/workspace-env run docker compose up) == unix:///custom.sock ]]
if grep -Eq '^(context|info)' "$tmp/trace"; then exit 1; fi
: > "$tmp/trace"
[[ $(stub STUB_CONTEXT=rootless tools/bin/workspace-env run docker compose up) == unset ]]
grep -Fq 'context show|' "$tmp/trace"
if grep -q '^info ' "$tmp/trace"; then exit 1; fi
: > "$tmp/trace"
[[ $(stub tools/bin/workspace-env run docker compose up) == "unix://$tmp/runtime/docker.sock" ]]
grep -Fq "info --format {{.ServerVersion}}|unix://$tmp/runtime/docker.sock" "$tmp/trace"
grep -Fq "compose version --short|unix://$tmp/runtime/docker.sock" "$tmp/trace"
echo 'Compose version checks and Docker endpoint priority passed'

mkdir -p "$tmp/w10/tools/bin/lib" "$tmp/w10/architecture/manifests"
cp tools/bin/new-service "$tmp/w10/tools/bin/"
cp tools/bin/lib/workspace.php "$tmp/w10/tools/bin/lib/"
printf '%s\n' '{"repositories": []}' > "$tmp/w10/architecture/manifests/private-packages.json"
for services in 'services: {app: {image: legacy}}' \
    $'services: {\n  pgsql: {image: postgres, command: [echo, ok]},\n  "svc-foo": {image: legacy}\n}'; do
    printf '%s\n' "$services" > "$tmp/w10/compose.yaml"
    status=0
    php "$tmp/w10/tools/bin/new-service" --check >"$tmp/out" 2>&1 || status=$?
    [[ $status == 1 ]]
    grep -Fq 'new-service --check: compose.yaml (forbidden legacy app/svc-* or host path)' "$tmp/out"
done
printf '%s\n' 'services: {pgsql: {image: postgres, labels: {app: example}, command: ["echo, svc-foo: ok"]}}' \
    > "$tmp/w10/compose.yaml"
php "$tmp/w10/tools/bin/new-service" --check
echo 'W10 checks service names in flow-style Compose YAML'

run() { tools/bin/workspace-env run "$@"; }
run docker compose -f compose.yaml config --quiet
services=$(run docker compose -f compose.yaml config --services | sort)
[[ $services == $'pgsql\nredis' ]]
if grep -En '(app:|vite:|queue:|scheduler:|svc-|/home/)' compose.yaml; then
    exit 1
fi
run docker compose -f docker/compose.scenarios.yaml --profile enrollment config --quiet
tools/bin/dev-contour list | grep -E '^enrollment[[:space:]]'

run_id=$(python3 -c 'import secrets; print(secrets.token_hex(6))')
project="edufy-contour-enrollment-$run_id"
out=storage/hybrid/modernization/T31/enrollment-receipt.json
mkdir -p "$(dirname "$out")"
tools/bin/dev-contour verify enrollment --run-id="$run_id" --out="$out"
python3 - "$out" "$project" <<'PY'
import json
import sys
from pathlib import Path

receipt = json.loads(Path(sys.argv[1]).read_text())
assert receipt["project"] == sys.argv[2]
assert receipt["status"] == "passed" and receipt["binding_mode"] == "mixed"
assert receipt["live_edges"] == ["public->school:school.enrollment.activate"]
assert receipt["synthetic_edges"] == ["identity-fixture"]
checks = receipt["checks"]
assert checks["canonical_reference"] == "K1"
assert checks["idempotent_replay_http"] == 200
assert checks["enrollments"] == checks["publications"] == checks["e1_deliveries"] == 1
assert checks["cleaned"] is True
PY

label="label=com.docker.compose.project=$project"
for resource in container network volume; do
    args=()
    if [[ $resource == container ]]; then args+=(--all); fi
    remaining=$(run docker "$resource" ls "${args[@]}" --filter "$label" --quiet)
    if [[ -n $remaining ]]; then
        printf '%s left %s resources: %s\n' "$project" "$resource" "$remaining" >&2
        exit 1
    fi
done
echo "No containers, networks or volumes remain for $project"
