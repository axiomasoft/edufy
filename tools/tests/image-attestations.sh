#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."
case "${1:-}" in
    ''|--buildx-smoke) ;;
    *) printf 'Usage: %s [--buildx-smoke]\n' "$0" >&2; exit 64 ;;
esac

work=$(mktemp -d)
smoke_tag=
trap 'if [[ -n "$smoke_tag" ]]; then docker image rm "$smoke_tag" >/dev/null 2>&1 || true; fi; find "$work" -depth -delete' EXIT
image=(php tools/bin/image)

reject() {
    local expected_exit=$1 expected_text=$2 actual=0
    shift 2
    "$@" >"$work/rejection" 2>&1 || actual=$?
    if [[ "$actual" != "$expected_exit" ]] || ! grep -Fq -- "$expected_text" "$work/rejection"; then
        cat "$work/rejection" >&2
        printf 'Expected exit %s and diagnostic "%s", received exit %s\n' "$expected_exit" "$expected_text" "$actual" >&2
        exit 1
    fi
}

php -r '
require "tools/bin/lib/image-attestations.php";
$policy = EdufyTools\loadImageBuildPolicy(getcwd());
$attestations = $policy["attestations"];
if ($attestations["sbom"]["format"] !== "spdx"
    || $attestations["provenance"]["predicate_type"] !== "https://slsa.dev/provenance/v1"
    || $attestations["provenance"]["mode"] !== "max" || $attestations["provenance"]["version"] !== "v1"
    || ! in_array("classic-docker-load-only", $policy["exporters"]["forbidden_for_release_attestation"], true)) {
    exit(1);
}
EdufyTools\assertBuildArgsSafe([
    "BASE_IMAGE=example.test/base@sha256:".str_repeat("a", 64), "SERVICE=school", "GIT_SHA=".str_repeat("b", 40),
    "LOCK_HASH=".str_repeat("c", 32), "BASE_DIGEST=sha256:".str_repeat("a", 64), "COMPOSER_OFFLINE=0", "BOOT_PROBE=strict",
], $policy);
'
echo 'PASS 1 policy schema'

for argument in APP_KEY=foo DB_PASSWORD=bar COMPOSER_AUTH=baz GITHUB_TOKEN=x UNKNOWN_ARG=1 SERVICE=base64:YWJjZA==; do
    reject 1 'forbidden build-arg' "${image[@]}" build school --attest=off "--build-arg=$argument"
done
reject 1 'forbidden build-arg' "${image[@]}" build school --attest=off '--build-arg=BASE_IMAGE=-----BEGIN RSA PRIVATE KEY-----'
reject 1 'forbidden build-arg' "${image[@]}" build school --attest=off --build-arg=SERVICE=base64:YWJjZA== --build-arg=SERVICE=school
echo 'PASS 2 build-arg allowlist, secret names and values, repeated arguments'

mkdir "$work/bin"
cat > "$work/bin/docker" <<'SH'
#!/usr/bin/env bash
if [[ "$*" == 'info --format {{json .DriverStatus}}' ]]; then
    echo '[["Backing Filesystem","extfs"]]'
else
    echo 'Unexpected Docker invocation' >&2
    exit 99
fi
SH
chmod +x "$work/bin/docker"
reject 1 'silently drops OCI attestations' env "PATH=$work/bin:$PATH" "${image[@]}" build school --attest=required
reject 64 'at most one attested exporter' "${image[@]}" build school --attest=off "--oci-dir=$work/export"
reject 64 'at most one attested exporter' "${image[@]}" build school --attest=off --push
echo 'PASS 3 classic load refused before build and off cannot export'

php -- "$work" <<'PHP'
<?php
declare(strict_types=1);

$root = $argv[1];
$indexType = 'application/vnd.oci.image.index.v1+json';
$manifestType = 'application/vnd.oci.image.manifest.v1+json';
$sbom = 'https://spdx.dev/Document';
$provenance = 'https://slsa.dev/provenance/v1';
$foreign = 'sha256:'.str_repeat('f', 64);
foreach (['valid', 'missing-sbom', 'missing-provenance', 'foreign-annotation', 'foreign-subject', 'secret', 'internal-secret',
    'empty-packages', 'schema-v02', 'empty-provenance', 'dependencies-only', 'mode-min', 'tampered', 'outside-index'] as $fixture) {
    $dir = "{$root}/{$fixture}";
    mkdir("{$dir}/blobs/sha256", 0777, true);
    file_put_contents("{$dir}/oci-layout", '{"imageLayoutVersion":"1.0.0"}');
    $blob = static function (string $type, array $data) use ($dir): array {
        $bytes = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $hex = hash('sha256', $bytes);
        file_put_contents("{$dir}/blobs/sha256/{$hex}", $bytes);

        return ['mediaType' => $type, 'digest' => 'sha256:'.$hex, 'size' => strlen($bytes)];
    };
    $config = $blob('application/vnd.oci.image.config.v1+json', ['architecture' => 'amd64', 'os' => 'linux']);
    $image = $blob($manifestType, ['schemaVersion' => 2, 'mediaType' => $manifestType, 'config' => $config, 'layers' => []]);
    $image['platform'] = ['architecture' => 'amd64', 'os' => 'linux'];
    $statement = static fn (string $type, array $predicate): array => $blob('application/vnd.in-toto+json', [
        '_type' => 'https://in-toto.io/Statement/v1',
        'subject' => [['name' => 'example.test/image', 'digest' => ['sha256' => substr($fixture === 'foreign-subject' ? $foreign : $image['digest'], 7)]]],
        'predicateType' => $type, 'predicate' => $predicate,
    ]);
    $layers = [];
    if ($fixture !== 'missing-sbom') {
        $layers[] = $statement($sbom, ['spdxVersion' => 'SPDX-2.3', 'packages' => $fixture === 'empty-packages' ? [] : [['name' => 'example']]]);
    }
    if ($fixture !== 'missing-provenance') {
        $layers[] = $statement($fixture === 'schema-v02' ? 'https://slsa.dev/provenance/v0.2' : $provenance, [
            'buildDefinition' => [
                'buildType' => 'https://example.test/build',
                'externalParameters' => match ($fixture) {
                    'secret' => ['request' => ['args' => ['build-arg:DB_PASSWORD' => 'dummy']]],
                    'empty-provenance', 'dependencies-only' => [],
                    'mode-min' => ['request' => ['frontend' => 'dockerfile.v0']],
                    default => ['request' => ['args' => ['build-arg:SERVICE' => 'school']]],
                },
                'internalParameters' => match ($fixture) {
                    'internal-secret' => ['metadata' => ['App_Key' => 'dummy']],
                    'mode-min' => ['buildkitPlatform' => 'linux/amd64'],
                    default => [],
                },
                'resolvedDependencies' => in_array($fixture, ['dependencies-only', 'mode-min'], true) ? [['uri' => 'pkg:docker/example']] : [],
            ],
            'runDetails' => in_array($fixture, ['empty-provenance', 'dependencies-only'], true) ? [] : [
                'metadata' => ['buildkit_completeness' => ['request' => $fixture !== 'mode-min']],
            ],
        ]);
    }
    $attachment = $blob($manifestType, ['schemaVersion' => 2, 'mediaType' => $manifestType, 'config' => $config, 'layers' => $layers]);
    $attachment['annotations'] = ['vnd.docker.reference.type' => 'attestation-manifest',
        'vnd.docker.reference.digest' => $fixture === 'foreign-annotation' ? $foreign : $image['digest']];
    $index = static fn (array $manifests): array => ['schemaVersion' => 2, 'mediaType' => $indexType, 'manifests' => $manifests];
    $inner = $blob($indexType, $index($fixture === 'outside-index' ? [$image] : [$image, $attachment]));
    file_put_contents("{$dir}/index.json", json_encode($index($fixture === 'outside-index' ? [$inner, $attachment] : [$inner]), JSON_THROW_ON_ERROR));
    if ($fixture === 'tampered') {
        file_put_contents("{$dir}/blobs/sha256/".substr($layers[0]['digest'], 7), ' ', FILE_APPEND);
    }
    if ($fixture === 'valid') {
        file_put_contents("{$root}/digest", $image['digest']);
    }
    if ($fixture === 'outside-index') {
        file_put_contents("{$root}/outside-digest", $inner['digest']);
    }
}
PHP

digest=$(cat "$work/digest")
"${image[@]}" verify-attestations school "--oci-dir=$work/valid" "--expected-digest=$digest" "--out=$work/receipt.json"
php -r '
$r = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
exit($r["ok"] === true && $r["image_digest"] === $argv[2] && $r["exporter"] === "oci-layout"
    && $r["sbom"]["packages"] === 1 && $r["sbom"]["spdx_version"] === "SPDX-2.3"
    && $r["provenance"]["mode"] === "max" && $r["secret_hygiene_ok"] === true ? 0 : 1);
' "$work/receipt.json" "$digest"
mkdir "$work/archive"
tar -cf "$work/archive/image.tar" -C "$work/valid" .
"${image[@]}" verify-attestations school "--oci-dir=$work/archive" "--expected-digest=$digest"
echo 'PASS 4 nested OCI directory and archive with digest-bound SPDX and SLSA v1'

reject 1 'missing https://spdx.dev/Document' "${image[@]}" verify-attestations school "--oci-dir=$work/missing-sbom"
reject 1 'SPDX SBOM has no packages' "${image[@]}" verify-attestations school "--oci-dir=$work/empty-packages"
echo 'PASS 5 missing and empty SPDX SBOM rejected'

for fixture in missing-provenance schema-v02; do
    reject 1 'missing https://slsa.dev/provenance/v1' "${image[@]}" verify-attestations school "--oci-dir=$work/$fixture"
done
for fixture in mode-min dependencies-only empty-provenance; do
    reject 1 'SLSA provenance does not confirm mode=max' "${image[@]}" verify-attestations school "--oci-dir=$work/$fixture"
done
echo 'PASS 6 absent, v0.2-only, minimal and incomplete SLSA provenance rejected'

reject 1 'missing https://spdx.dev/Document' "${image[@]}" verify-attestations school "--oci-dir=$work/foreign-annotation"
reject 1 'invalid in-toto statement or subject digest' "${image[@]}" verify-attestations school "--oci-dir=$work/foreign-subject"
reject 1 'absent from OCI index' "${image[@]}" verify-attestations school "--oci-dir=$work/valid" "--expected-digest=sha256:$(printf '%064d' 0)"
reject 1 'blob digest or size mismatch' "${image[@]}" verify-attestations school "--oci-dir=$work/tampered"
reject 1 'missing https://spdx.dev/Document' "${image[@]}" verify-attestations school "--oci-dir=$work/outside-index" "--expected-digest=$(cat "$work/outside-digest")"
echo 'PASS 7 annotations, subjects, descriptor hashes and expected digest enforced'

for fixture in secret internal-secret; do
    reject 1 'forbidden parameter key in provenance' "${image[@]}" verify-attestations school "--oci-dir=$work/$fixture"
done
echo 'PASS 8 nested external and internal provenance secrets rejected'

ln -s "$work/valid" "$work/alias"
reject 1 'unsafe or unusable OCI directory' "${image[@]}" verify-attestations school "--oci-dir=$work/alias"
ln -s index.json "$work/valid/linked-entry"
tar -cf "$work/archive/image.tar" -C "$work/valid" .
reject 1 'unsafe or unsupported OCI archive member' "${image[@]}" verify-attestations school "--oci-dir=$work/archive"
tar -cf "$work/archive/image.tar" -C "$work/valid" --transform='s|^index.json$|../index.json|' index.json
reject 1 'tar failed' "${image[@]}" verify-attestations school "--oci-dir=$work/archive"
echo 'PASS OCI path traversal and symlinks rejected'

mkdir "$work/receipts"
ln -s "$work/receipts" "$work/receipt-alias"
reject 1 'parent traversal' "${image[@]}" verify-attestations school "--oci-dir=$work/valid" "--out=$work/receipts/../escaped.json"
reject 1 'unsafe or unusable OCI directory' "${image[@]}" verify-attestations school "--oci-dir=$work/valid" "--out=$work/receipt-alias/nested/escaped.json"
[[ ! -e "$work/escaped.json" && ! -e "$work/receipts/nested" ]]
"${image[@]}" verify-attestations school "--oci-dir=$work/valid" "--out=$work/receipts/nested/receipt.json"
[[ -s "$work/receipts/nested/receipt.json" ]]
echo 'PASS receipt output rejects traversal and symlink parents'

php -r '
require "tools/bin/lib/image-attestations.php";
foreach ([
    ["https://registry.example/token", "https://registry.example", true, true],
    ["https://registry.example:8443/token", "https://registry.example", true, false],
    ["https://registry.example.other.test/token", "https://registry.example", true, false],
    ["https://registry.example@other.test/token", "https://registry.example", true, false],
    ["https://other.test/token", "https://registry.example", true, false],
    ["https://other.test/token", "https://registry.example", false, true],
    ["https://auth.docker.io/token", "https://registry-1.docker.io", true, true],
    ["https://auth.docker.io/token", "https://registry.example", true, false],
    ["http://localhost:5000/token", "http://localhost:5000", true, true],
    ["http://localhost:5001/token", "http://localhost:5000", true, false],
] as [$realm, $registry, $hasCredentials, $expected]) {
    if (EdufyTools\registryAttestationRealmAllowed($realm, $registry, $hasCredentials) !== $expected) {
        fwrite(STDERR, "Unexpected trust decision for realm {$realm} and registry {$registry}\n");
        exit(1);
    }
}
'
echo 'PASS registry token realm trust checks'

if [[ "${1:-}" == --buildx-smoke ]]; then
    mkdir "$work/context" "$work/buildx-oci"
    cat > "$work/context/Dockerfile" <<'DOCKERFILE'
FROM php:8.6-cli-alpine
ARG SERVICE
LABEL example.service=$SERVICE
DOCKERFILE
    build=(docker buildx build --build-arg SERVICE=school --sbom=true --provenance=mode=max,version=v1)
    metadata="$work/metadata.json"
    build_digest() {
        php -r 'echo json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["containerimage.digest"];' "$metadata"
    }
    "${build[@]}" "--metadata-file=$metadata" --output "type=oci,dest=$work/buildx-oci/image.tar" "$work/context"
    "${image[@]}" verify-attestations school "--oci-dir=$work/buildx-oci" "--expected-digest=$(build_digest)"
    echo 'PASS live BuildKit OCI export'

    if [[ "$(docker info --format '{{json .DriverStatus}}')" == *io.containerd.snapshotter.v1* ]]; then
        smoke_tag="edufy-t37-attestations:smoke-${work##*.}"
        "${build[@]}" "--metadata-file=$metadata" --load --tag "$smoke_tag" "$work/context"
        "${image[@]}" verify-attestations school "--digest=${smoke_tag%:*}@$(build_digest)"
        echo 'PASS live BuildKit containerd export'
    fi
    if [[ -n "${T37_TEST_REGISTRY:-}" ]]; then
        repo="$T37_TEST_REGISTRY/edufy-t37-attestations"
        "${build[@]}" "--metadata-file=$metadata" --output "type=image,name=$repo:smoke-${work##*.},push=true" "$work/context"
        "${image[@]}" verify-attestations school "--digest=$repo@$(build_digest)" "--out=$work/registry-receipt.json"
        php -r '
        $receipt = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
        exit(($receipt["exporter"] ?? null) === "registry" ? 0 : 1);
        ' "$work/registry-receipt.json"
        echo 'PASS live BuildKit registry export'
    fi
fi
