<?php

declare(strict_types=1);

namespace EdufyTools;

use RuntimeException;

const OCI_INDEX_TYPES = ['application/vnd.oci.image.index.v1+json', 'application/vnd.docker.distribution.manifest.list.v2+json'];
const OCI_MANIFEST_TYPES = ['application/vnd.oci.image.manifest.v1+json', 'application/vnd.docker.distribution.manifest.v2+json'];

function attestationJson(string $bytes, string $source): array
{
    $data = json_decode($bytes, true);
    if (! is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException("image-attestations: invalid JSON in {$source}");
    }

    return $data;
}

function loadImageBuildPolicy(string $root): array
{
    $path = $root.'/architecture/manifests/image-build-policy.json';
    $policy = attestationJson((string) @file_get_contents($path), $path);
    if (($policy['schema_version'] ?? null) !== 'edufy.image-build-policy.v1'
        || ($policy['builder']['require_buildkit'] ?? null) !== true
        || ! is_string($policy['builder']['min_buildx_version'] ?? null)
        || ! preg_match('/\A\d+\.\d+\.\d+\z/', $policy['builder']['min_buildx_version'])
        || ($policy['attestations']['sbom'] ?? null) != [
            'enabled' => true, 'format' => 'spdx', 'predicate_type' => 'https://spdx.dev/Document', 'generator_flag' => '--sbom=true',
        ]
        || ($policy['attestations']['provenance'] ?? null) != [
            'enabled' => true, 'mode' => 'max', 'version' => 'v1', 'predicate_type' => 'https://slsa.dev/provenance/v1',
            'generator_flag' => '--provenance=mode=max,version=v1',
        ]
        || ($policy['attestations']['sbom']['enabled'] ?? null) !== true
        || ($policy['attestations']['provenance']['enabled'] ?? null) !== true) {
        throw new RuntimeException('image-attestations: invalid image build policy');
    }
    foreach (['exporters' => ['allowed', 'forbidden_for_release_attestation'],
        'secret_hygiene' => ['allowed_build_args', 'forbidden_build_arg_patterns']] as $section => $keys) {
        foreach ($keys as $key) {
            $list = $policy[$section][$key] ?? null;
            if (! is_array($list) || ! array_is_list($list) || $list === [] || array_filter($list, 'is_string') !== $list
                || in_array('', $list, true)) {
                throw new RuntimeException("image-attestations: invalid policy {$section}.{$key}");
            }
        }
    }
    if (! in_array('classic-docker-load-only', $policy['exporters']['forbidden_for_release_attestation'], true)) {
        throw new RuntimeException('image-attestations: classic Docker store must be forbidden for release attestations');
    }
    forbiddenAttestationKey('', $policy);

    return $policy;
}

function forbiddenAttestationKey(string $name, array $policy): bool
{
    $forbidden = false;
    foreach ($policy['secret_hygiene']['forbidden_build_arg_patterns'] as $pattern) {
        $modifier = str_starts_with($pattern, '(?i)') ? 'i' : '';
        $regex = '~'.str_replace('~', '\\~', $modifier === 'i' ? substr($pattern, 4) : $pattern).'~'.$modifier;
        $matched = @preg_match($regex, $name);
        if ($matched === false) {
            throw new RuntimeException('image-attestations: invalid forbidden build-arg pattern');
        }
        $forbidden = $forbidden || $matched === 1;
    }

    return $forbidden;
}

function looksLikeAttestationSecret(string $value): bool
{
    return preg_match('/-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----|\bbase64:[A-Za-z0-9+\/_-]+={0,2}/i', $value) === 1;
}

function assertBuildArgsSafe(array $buildArgs, array $policy): void
{
    foreach ($buildArgs as $name => $value) {
        if (is_int($name) && is_string($value)) {
            [$name, $value] = array_pad(explode('=', $value, 2), 2, null);
        }
        if (! is_string($name) || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name)) {
            throw new RuntimeException('image-attestations: forbidden build-arg, expected NAME=VALUE');
        }
        if (! in_array($name, $policy['secret_hygiene']['allowed_build_args'], true) || forbiddenAttestationKey($name, $policy)
            || ! is_string($value) || str_contains($value, "\0") || looksLikeAttestationSecret($value)) {
            throw new RuntimeException("image-attestations: forbidden build-arg '{$name}'");
        }
    }
}

/** Preserve exact stdout bytes for digest verification and keep diagnostics separate. */
function attestationCommand(array $command, ?string $outputPath = null, ?string $input = null): string
{
    $errors = tmpfile();
    $stdin = $input === null ? fopen('/dev/null', 'r') : tmpfile();
    if ($errors === false || $stdin === false) {
        throw new RuntimeException('image-attestations: cannot open command streams');
    }
    if ($input !== null) {
        fwrite($stdin, $input);
        rewind($stdin);
    }
    $stdout = $outputPath === null ? ['pipe', 'w'] : ['file', $outputPath, 'wb'];
    $process = proc_open($command, [0 => $stdin, 1 => $stdout, 2 => $errors], $pipes);
    fclose($stdin);
    if (! is_resource($process)) {
        fclose($errors);
        throw new RuntimeException("image-attestations: could not start {$command[0]}");
    }
    $output = '';
    if ($outputPath === null) {
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
    }
    $exit = proc_close($process);
    rewind($errors);
    $diagnostic = trim((string) stream_get_contents($errors));
    fclose($errors);
    if ($exit !== 0 || $output === false || ($command[0] === 'tar' && $diagnostic !== '')) {
        throw new RuntimeException("image-attestations: {$command[0]} failed (exit {$exit})".($diagnostic === '' ? '' : ": {$diagnostic}"));
    }

    return $output;
}

function detectContainerdImageStore(string $dockerBin = 'docker'): bool
{
    try {
        $status = attestationJson(attestationCommand([$dockerBin, 'info', '--format', '{{json .DriverStatus}}']), 'docker info');
    } catch (RuntimeException) {
        return false;
    }

    return in_array(['driver-type', 'io.containerd.snapshotter.v1'], $status, true);
}

function assertBuildxSupported(array $policy, string $dockerBin = 'docker'): string
{
    $minimum = $policy['builder']['min_buildx_version'];
    try {
        $output = attestationCommand([$dockerBin, 'buildx', 'version']);
    } catch (RuntimeException $error) {
        throw new RuntimeException("image-attestations: Buildx >= {$minimum} is required", previous: $error);
    }
    if (! preg_match('/(?:^|\s)v?(\d+\.\d+\.\d+)(?:[-+\s]|$)/', $output, $match)
        || version_compare($match[1], $minimum, '<')) {
        throw new RuntimeException("image-attestations: Buildx >= {$minimum} is required");
    }

    return $match[1];
}

function assertAttestationDigest(mixed $digest): string
{
    if (! is_string($digest) || ! preg_match('/\Asha256:[0-9a-f]{64}\z/', $digest)) {
        throw new RuntimeException('image-attestations: expected a sha256 digest');
    }

    return $digest;
}

/** Check every path component before opening files or creating an OCI destination. */
function attestationDirectory(string $dir, bool $create = false): string
{
    if ($dir === '' || str_contains($dir, "\0")) {
        throw new RuntimeException('image-attestations: invalid OCI directory');
    }
    $path = str_starts_with($dir, '/') ? $dir : getcwd().'/'.$dir;
    $current = '';
    $parts = explode('/', $path);
    if (in_array('..', $parts, true)) {
        throw new RuntimeException('image-attestations: parent traversal in OCI directory');
    }
    foreach ($parts as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        $current .= '/'.$part;
        if (is_link($current) || (! is_dir($current) && (! $create || ! @mkdir($current)))) {
            throw new RuntimeException("image-attestations: missing, unsafe or unusable OCI directory {$current}");
        }
    }

    return $current === '' ? '/' : $current;
}

function attestationFile(string $path): string
{
    if (is_link($path) || ! is_file($path) || ($bytes = @file_get_contents($path)) === false) {
        throw new RuntimeException("image-attestations: missing or unsafe OCI file {$path}");
    }

    return $bytes;
}

function verifyOciLayoutAttestations(string $ociDir, array $policy, ?string $expectedDigest = null): array
{
    $dir = attestationDirectory($ociDir);
    if (file_exists($dir.'/image.tar') || is_link($dir.'/image.tar')) {
        return verifyOciArchiveAttestations($dir.'/image.tar', $policy, $expectedDigest);
    }
    $blobs = attestationDirectory($dir.'/blobs/sha256');

    return verifyAttestationIndex(attestationFile($dir.'/index.json'), static fn (string $digest): string => attestationFile($blobs.'/'.substr($digest, 7)),
        $policy, 'oci-layout', $expectedDigest);
}

function verifyOciArchiveAttestations(string $archive, array $policy, ?string $expectedDigest = null, string $exporter = 'oci-layout'): array
{
    if (! is_file($archive) || is_link($archive)) {
        throw new RuntimeException('image-attestations: missing or unsafe OCI archive');
    }

    // Read selected members to stdout. No member is ever extracted to the filesystem.
    $listing = attestationCommand(['tar', '--list', '--verbose', '--numeric-owner', '--quoting-style=escape', '--file', $archive]);
    $members = [];
    foreach (explode("\n", rtrim($listing, "\n")) as $entry) {
        if (! preg_match('~\A([-d])\S*\s+\d+/\d+\s+\d+\s+\d{4}-\d\d-\d\d\s+\d\d:\d\d\s+((?:\./)?[A-Za-z0-9._/-]+)\z~', $entry, $match)) {
            throw new RuntimeException('image-attestations: unsafe or unsupported OCI archive member');
        }
        $name = str_starts_with($match[2], './') ? substr($match[2], 2) : $match[2];
        if (str_starts_with($name, '/') || in_array('..', explode('/', $name), true) || isset($members[$name])) {
            throw new RuntimeException('image-attestations: unsafe or duplicate OCI archive member');
        }
        $members[$name] = [$match[1], $match[2]];
    }
    $read = static function (string $path) use ($archive, $members): string {
        if (($members[$path][0] ?? null) !== '-') {
            throw new RuntimeException("image-attestations: missing OCI archive member {$path}");
        }

        return attestationCommand(['tar', '--extract', '--to-stdout', '--occurrence=1', '--file', $archive, '--', $members[$path][1]]);
    };

    return verifyAttestationIndex($read('index.json'), static fn (string $digest): string => $read('blobs/sha256/'.substr($digest, 7)),
        $policy, $exporter, $expectedDigest);
}

function verifyAttestationIndex(string $bytes, callable $readBlob, array $policy, string $exporter, ?string $expectedDigest): array
{
    if (! in_array($exporter, $policy['exporters']['allowed'], true)) {
        throw new RuntimeException("image-attestations: exporter {$exporter} is forbidden by policy");
    }
    if ($expectedDigest !== null) {
        assertAttestationDigest($expectedDigest);
    }
    $rootDigest = 'sha256:'.hash('sha256', $bytes);
    $read = static function (array $descriptor) use ($readBlob): array {
        $digest = assertAttestationDigest($descriptor['digest'] ?? null);
        $blob = $readBlob($digest, $descriptor['mediaType'] ?? null);
        if ('sha256:'.hash('sha256', $blob) !== $digest || ($descriptor['size'] ?? null) !== strlen($blob)) {
            throw new RuntimeException("image-attestations: OCI blob digest or size mismatch for {$digest}");
        }

        return attestationJson($blob, $digest);
    };
    $indices = [];
    $walk = static function (array $index, string $indexDigest, int $depth) use (&$walk, &$indices, $read): array {
        if ($depth > 16 || ($index['schemaVersion'] ?? null) !== 2 || ! is_array($index['manifests'] ?? null)
            || ! array_is_list($index['manifests'])) {
            throw new RuntimeException('image-attestations: invalid OCI image index');
        }
        $images = [];
        $attached = [];
        foreach ($index['manifests'] as $descriptor) {
            $digest = assertAttestationDigest($descriptor['digest'] ?? null);
            $type = $descriptor['mediaType'] ?? null;
            if (in_array($type, OCI_INDEX_TYPES, true)) {
                $child = $indices[$digest] ?? $walk($read($descriptor), $digest, $depth + 1);
                $images += $child['images'];
                foreach ($child['attached'] as $subject => $descriptors) {
                    $attached[$subject] = ($attached[$subject] ?? []) + $descriptors;
                }
            } elseif (in_array($type, OCI_MANIFEST_TYPES, true)) {
                $annotations = $descriptor['annotations'] ?? [];
                if (($annotations['vnd.docker.reference.type'] ?? null) === 'attestation-manifest') {
                    $subject = assertAttestationDigest($annotations['vnd.docker.reference.digest'] ?? null);
                    $attached[$subject][$digest] = $descriptor;
                } elseif (($descriptor['platform']['architecture'] ?? null) !== 'unknown'
                    && ($descriptor['platform']['os'] ?? null) !== 'unknown') {
                    $images[$digest] = $descriptor;
                }
            }
        }

        return $indices[$indexDigest] = ['images' => $images, 'attached' => $attached];
    };
    ['images' => $images, 'attached' => $attached] = $walk(attestationJson($bytes, 'OCI index'), $rootDigest, 0);
    if ($expectedDigest === null) {
        if (count($images) !== 1) {
            throw new RuntimeException('image-attestations: expected exactly one image manifest or an explicit digest');
        }
        $expectedDigest = array_key_first($images);
    }
    if (isset($indices[$expectedDigest])) {
        ['images' => $selected, 'attached' => $attached] = $indices[$expectedDigest];
    } else {
        $selected = isset($images[$expectedDigest]) ? [$expectedDigest => $images[$expectedDigest]] : [];
    }
    if ($selected === []) {
        throw new RuntimeException("image-attestations: image with expected digest {$expectedDigest} is absent from OCI index");
    }
    $reports = [];
    foreach ($selected as $digest => $image) {
        $manifest = $read($image);
        if (($manifest['schemaVersion'] ?? null) !== 2 || ! is_array($manifest['config'] ?? null) || ! is_array($manifest['layers'] ?? null)) {
            throw new RuntimeException("image-attestations: invalid image manifest {$digest}");
        }
        $reports[$digest] = verifyImageStatements($digest, $attached[$digest] ?? [], $read, $policy);
    }
    $report = [
        'ok' => true,
        'policy_version' => $policy['schema_version'],
        'image_digest' => $expectedDigest,
        'exporter' => $exporter,
        ...reset($reports),
        'secret_hygiene_ok' => true,
    ];
    if (! isset($reports[$expectedDigest])) {
        $report['platform_manifests'] = $reports;
    }

    return $report;
}

function verifyImageStatements(string $digest, array $descriptors, callable $read, array $policy): array
{
    $reports = [];
    $sbom = $policy['attestations']['sbom']['predicate_type'];
    $provenance = $policy['attestations']['provenance']['predicate_type'];
    foreach ($descriptors as $descriptor) {
        $manifest = $read($descriptor);
        if (($manifest['schemaVersion'] ?? null) !== 2 || ! is_array($manifest['layers'] ?? null)
            || (array_key_exists('subject', $manifest) && ($manifest['subject']['digest'] ?? null) !== $digest)) {
            throw new RuntimeException("image-attestations: invalid attestation manifest for {$digest}");
        }
        foreach ($manifest['layers'] as $layer) {
            if (($layer['mediaType'] ?? null) !== 'application/vnd.in-toto+json') {
                continue;
            }
            $statement = $read($layer);
            $type = $statement['predicateType'] ?? null;
            if (! in_array($statement['_type'] ?? null, ['https://in-toto.io/Statement/v0.1', 'https://in-toto.io/Statement/v1'], true)
                || ($statement['subject'][0]['digest']['sha256'] ?? null) !== substr($digest, 7)
                || ($layer['annotations']['in-toto.io/predicate-type'] ?? $type) !== $type) {
                throw new RuntimeException("image-attestations: invalid in-toto statement or subject digest for {$digest}");
            }
            $predicate = $statement['predicate'] ?? null;
            if ($type === $sbom) {
                $packages = $predicate['packages'] ?? null;
                if (! is_array($packages) || ! array_is_list($packages) || $packages === []) {
                    throw new RuntimeException('image-attestations: SPDX SBOM has no packages');
                }
                $reports['sbom'] = ['predicate_type' => $type, 'packages' => count($packages), 'spdx_version' => $predicate['spdxVersion'] ?? null, 'digest' => $layer['digest']];
            } elseif ($type === $provenance) {
                $definition = $predicate['buildDefinition'] ?? null;
                if (! is_array($definition) || ! is_string($definition['buildType'] ?? null) || $definition['buildType'] === '') {
                    throw new RuntimeException('image-attestations: SLSA provenance has no valid buildDefinition');
                }
                foreach (['externalParameters', 'internalParameters'] as $field) {
                    $parameters = array_key_exists($field, $definition) ? $definition[$field] : [];
                    if (! is_array($parameters)) {
                        throw new RuntimeException("image-attestations: invalid provenance {$field}");
                    }
                    assertProvenanceParametersSafe($parameters, $policy);
                }
                if (($predicate['runDetails']['metadata']['buildkit_completeness']['request'] ?? null) !== true) {
                    throw new RuntimeException('image-attestations: SLSA provenance does not confirm mode=max');
                }
                $reports['provenance'] = ['predicate_type' => $type, 'mode' => $policy['attestations']['provenance']['mode'],
                    'build_type' => $definition['buildType'], 'digest' => $layer['digest']];
            }
        }
    }
    if (! isset($reports['sbom'], $reports['provenance'])) {
        $missing = isset($reports['sbom']) ? $provenance : $sbom;
        throw new RuntimeException("image-attestations: missing {$missing} for {$digest}");
    }

    return $reports;
}

function assertProvenanceParametersSafe(array $parameters, array $policy): void
{
    foreach ($parameters as $key => $value) {
        if (forbiddenAttestationKey((string) $key, $policy)) {
            throw new RuntimeException('image-attestations: forbidden parameter key in provenance');
        }
        if (is_array($value)) {
            assertProvenanceParametersSafe($value, $policy);
        } elseif (is_string($value) && looksLikeAttestationSecret($value)) {
            throw new RuntimeException('image-attestations: forbidden parameter value in provenance');
        }
    }
}

function verifyRegistryOrContainerdAttestations(string $imageRefWithDigest, array $policy, string $dockerBin = 'docker'): array
{
    if (! preg_match('~\A([a-zA-Z0-9][a-zA-Z0-9._:/-]*)@(sha256:[a-f0-9]{64})\z~', $imageRefWithDigest, $match)) {
        throw new RuntimeException('image-attestations: expected image reference pinned by sha256 digest');
    }
    [, $name, $digest] = $match;
    // The final colon after any slash separates a tag, while a colon in the registry can be a port.
    $repository = preg_replace('~:[^/:]+\z~', '', $name);
    $immutableRef = $repository.'@'.$digest;
    if (detectContainerdImageStore($dockerBin)) {
        try {
            attestationCommand([$dockerBin, 'image', 'inspect', '--format', '{{.Id}}', $immutableRef]);
            $local = $immutableRef;
        } catch (RuntimeException) {
            $local = null;
        }
        if ($local !== null) {
            return verifyContainerdAttestations($local, $digest, $policy, $dockerBin);
        }
    }

    return verifyRegistryAttestations($repository, $digest, $policy, $dockerBin, $name === $repository ? null : $name);
}

function verifyContainerdAttestations(string $ref, string $digest, array $policy, string $dockerBin = 'docker'): array
{
    $archive = tempnam(sys_get_temp_dir(), 'edufy-image-');
    if ($archive === false) {
        throw new RuntimeException('image-attestations: cannot allocate OCI archive');
    }
    try {
        attestationCommand([$dockerBin, 'image', 'save', $ref], $archive);

        return verifyOciArchiveAttestations($archive, $policy, $digest, 'containerd-store');
    } finally {
        unlink($archive);
    }
}

function verifyRegistryAttestations(string $repository, string $digest, array $policy, string $dockerBin = 'docker', ?string $taggedRef = null): array
{
    assertAttestationDigest($digest);
    assertBuildxSupported($policy, $dockerBin);
    $read = static fn (string $ref): string => attestationCommand([$dockerBin, 'buildx', 'imagetools', 'inspect', '--raw', $ref]);
    $bytes = $read($repository.'@'.$digest);
    if ('sha256:'.hash('sha256', $bytes) !== $digest) {
        throw new RuntimeException('image-attestations: registry digest mismatch');
    }
    // A pinned platform manifest has no backlinks. An explicit tag can locate the
    // enclosing index, but selection and statement validation still use the pinned digest.
    if (! isset(attestationJson($bytes, 'registry manifest')['manifests']) && $taggedRef !== null) {
        $bytes = $read($taggedRef);
    }

    $readBlob = static fn (string $blob, ?string $mediaType): string => $mediaType === 'application/vnd.in-toto+json'
        ? registryAttestationBlob($repository, $blob)
        : $read($repository.'@'.$blob);

    return verifyAttestationIndex($bytes, $readBlob, $policy, 'registry', $digest);
}

/** Buildx supplies the raw manifests. Statement contents use the registry's blob endpoint. */
function registryAttestationBlob(string $repository, string $digest): string
{
    $parts = explode('/', $repository, 2);
    $host = 'docker.io';
    $path = count($parts) === 1 ? 'library/'.$repository : $repository;
    if (count($parts) === 2 && (strpbrk($parts[0], '.:') !== false || $parts[0] === 'localhost')) {
        [$host, $path] = $parts;
    }
    if ($host === 'docker.io' && ! str_contains($path, '/')) {
        $path = 'library/'.$path;
    }
    $server = in_array($host, ['docker.io', 'index.docker.io'], true) ? 'registry-1.docker.io' : $host;
    $loopback = preg_match('/\A(?:localhost|127\.0\.0\.1)(?::[0-9]+)?\z/', $server) === 1;
    $origin = ($loopback ? 'http://' : 'https://').$server;
    $url = $origin.'/v2/'.$path.'/blobs/'.$digest;
    [$code, $body, $challenge] = registryAttestationRequest($url, $loopback);
    if ($code === 401 && $challenge !== '') {
        [$username, $secret] = registryAttestationCredentials($host);
        if (preg_match('/\ABearer\s+(.+)\z/i', $challenge, $match)) {
            preg_match_all('/([a-z]+)="([^"]*)"/i', $match[1], $entries, PREG_SET_ORDER);
            $parameters = array_column($entries, 2, 1);
            $realm = $parameters['realm'] ?? '';
            if (! registryAttestationRealmAllowed($realm, $origin, $username !== '')) {
                throw new RuntimeException('image-attestations: unsafe registry token endpoint');
            }
            $query = http_build_query(['service' => $parameters['service'] ?? '', 'scope' => 'repository:'.$path.':pull']);
            $tokenUrl = $realm.(str_contains($realm, '?') ? '&' : '?').$query;
            if ($username === '<token>') {
                [$tokenCode, $tokenBody] = registryAttestationRequest($realm, $loopback, post: $query.'&'.http_build_query([
                    'grant_type' => 'refresh_token', 'refresh_token' => $secret, 'client_id' => 'edufy-image',
                ]));
            } else {
                [$tokenCode, $tokenBody] = registryAttestationRequest(
                    $tokenUrl, $loopback, $username === '' ? null : [$username, $secret], followRedirects: false,
                );
            }
            $token = $tokenCode === 200 ? attestationJson($tokenBody, 'registry token response') : [];
            $bearer = $token['token'] ?? $token['access_token'] ?? null;
            if (! is_string($bearer) || ! preg_match('~\A[A-Za-z0-9._\~+/=-]+\z~', $bearer)) {
                throw new RuntimeException("image-attestations: registry token request failed (HTTP {$tokenCode})");
            }
            [$code, $body] = registryAttestationRequest($url, $loopback, bearer: $bearer);
        } elseif (str_starts_with(strtolower($challenge), 'basic ') && $username !== '' && $username !== '<token>') {
            [$code, $body] = registryAttestationRequest($url, $loopback, [$username, $secret]);
        }
    }
    if ($code !== 200) {
        throw new RuntimeException("image-attestations: could not read registry blob {$digest} (HTTP {$code})");
    }

    return $body;
}

function registryAttestationOrigin(string $url): ?array
{
    $parts = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');
    if (! isset($parts['host']) || ! in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    return [$scheme, strtolower($parts['host']), $parts['port'] ?? ($scheme === 'https' ? 443 : 80)];
}

function registryAttestationRealmAllowed(string $realm, string $registry, bool $hasCredentials): bool
{
    if (preg_match('~[[:cntrl:][:space:]\\\\]~', $realm)) {
        return false;
    }
    $parts = parse_url($realm);
    $endpoint = registryAttestationOrigin($realm);
    if ($endpoint === null || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        return false;
    }
    $origin = registryAttestationOrigin($registry);
    if ($endpoint === $origin) {
        return true;
    }

    return $endpoint[0] === 'https' && (! $hasCredentials
        || ($origin === ['https', 'registry-1.docker.io', 443] && $endpoint === ['https', 'auth.docker.io', 443]));
}

function registryAttestationCredentials(string $host): array
{
    $directory = getenv('DOCKER_CONFIG') ?: (getenv('HOME') ?: '/nonexistent').'/.docker';
    $path = $directory.'/config.json';
    $config = is_file($path) ? attestationJson(attestationFile($path), 'Docker config') : [];
    $key = in_array($host, ['docker.io', 'index.docker.io', 'registry-1.docker.io'], true) ? 'https://index.docker.io/v1/' : $host;
    $helper = $config['credHelpers'][$host] ?? $config['credHelpers'][$key] ?? $config['credsStore'] ?? null;
    if (is_string($helper) && preg_match('/\A[A-Za-z0-9_-]+\z/', $helper)) {
        try {
            $credentials = attestationJson(attestationCommand(['docker-credential-'.$helper, 'get'], input: $key."\n"), 'Docker credential helper');

            return [(string) ($credentials['Username'] ?? ''), (string) ($credentials['Secret'] ?? '')];
        } catch (RuntimeException) {
            // Allow inline credentials or an anonymous token when no helper entry exists.
        }
    }
    $credentials = $config['auths'][$key] ?? $config['auths'][$host] ?? [];
    if (isset($credentials['identitytoken'])) {
        return ['<token>', (string) $credentials['identitytoken']];
    }
    $decoded = base64_decode((string) ($credentials['auth'] ?? ''), true);

    return array_pad(explode(':', (string) $decoded, 2), 2, '');
}

function registryAttestationRequest(
    string $url, bool $allowHttp, ?array $basic = null, ?string $bearer = null, ?string $post = null, bool $followRedirects = true,
): array
{
    if (! function_exists('curl_init')) {
        throw new RuntimeException('image-attestations: PHP cURL is required to verify registry blobs');
    }
    $handle = curl_init($url);
    $challenge = '';
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $followRedirects && $post === null,
        CURLOPT_UNRESTRICTED_AUTH => false,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_PROTOCOLS => $allowHttp ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_MAXFILESIZE => 84 * 1024 * 1024,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$challenge): int {
            if (str_starts_with($header, 'HTTP/')) {
                $challenge = '';
            } elseif (str_starts_with(strtolower($header), 'www-authenticate:')) {
                $challenge = trim(substr($header, strlen('www-authenticate:')));
            }

            return strlen($header);
        },
    ]);
    if ($basic !== null) {
        curl_setopt($handle, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($handle, CURLOPT_USERPWD, implode(':', $basic));
    }
    if ($bearer !== null) {
        curl_setopt($handle, CURLOPT_HTTPAUTH, CURLAUTH_BEARER);
        curl_setopt($handle, CURLOPT_XOAUTH2_BEARER, $bearer);
    }
    if ($post !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $post);
    }
    $body = curl_exec($handle);
    $code = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $effectiveUrl = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
    curl_close($handle);
    if ($body === false) {
        throw new RuntimeException('image-attestations: registry blob or token request failed');
    }

    $sameOrigin = is_string($effectiveUrl) && registryAttestationOrigin($effectiveUrl) === registryAttestationOrigin($url);

    return [$code, $body, $sameOrigin ? $challenge : ''];
}
