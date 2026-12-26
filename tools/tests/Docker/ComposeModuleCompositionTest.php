<?php

declare(strict_types=1);

/**
 * Verifies the 4-Net Zero-Trust modular production Compose topology (`compose.prod.zero-trust.yaml`)
 * enforces every container hardening invariant (S10).
 */
describe('Compose zero-trust topology', function (): void {
    it('enforces four-net isolation and hardening on all 44 services', function (): void {
        $root = dirname(__DIR__, 3);
        $dig = 'sha256:'.str_repeat('1', 64);
        $env = [
            'DB_DATABASE' => 'edufy_zt',
            'DB_USERNAME' => 'bootstrap',
            'EDUFY_SECRETS_DIR' => '/tmp/edufy-zt-secrets',
            'PATH' => (string) getenv('PATH'),
        ];
        foreach (['ADMIN', 'AI', 'COMMERCE', 'COMMUNITY', 'CONTENT', 'FILES', 'GOVERNMENT', 'IDENTITY', 'MODERATION', 'NOTIFICATIONS', 'PLATFORM', 'PUBLIC', 'SCHOOL', 'STUDENT', 'PROXYMA'] as $s) {
            $env["EDUFY_{$s}_IMAGE"] = 'example.invalid/edufy/'.strtolower($s).'@'.$dig;
        }
        $proc = proc_open(
            ['docker', 'compose', '--env-file', '/dev/null', '-f', $root.'/compose.prod.zero-trust.yaml', '--profile', 'realtime', 'config', '--format', 'json'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $env,
        );
        expect($proc)->toBeResource();
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($proc))->toBe(0, 'docker compose config failed: '.$stderr);

        $cfg = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        expect($cfg)->toBeArray();

        $nets = $cfg['networks'];
        expect($nets)->toHaveKeys(['net-edge', 'net-mesh', 'net-data', 'net-egress'])
            ->and($nets['net-mesh']['internal'] ?? false)->toBeTrue()
            ->and($nets['net-data']['internal'] ?? false)->toBeTrue();

        $services = $cfg['services'];
        expect($services)->toHaveCount(44);

        foreach ($services as $name => $svc) {
            $svcNets = array_keys($svc['networks'] ?? []);
            expect($svc['pull_policy'] ?? null)->toBe('never', "{$name} pull_policy")
                ->and($svc['read_only'] ?? false)->toBeTrue("{$name} read_only")
                ->and($svc['cap_drop'] ?? null)->toBe(['ALL'], "{$name} cap_drop")
                ->and($svc['security_opt'] ?? [])->toContain('no-new-privileges:true')
                ->and((int) ($svc['pids_limit'] ?? 0))->toBeGreaterThanOrEqual(128, "{$name} pids_limit")
                ->and($svc['user'] ?? null)->not->toBeEmpty();

            if ($name !== 'edge-proxy') {
                expect($svc['ports'] ?? [])->toBeEmpty("{$name} must not publish host ports");
            }
            if ($name === 'edge-proxy' || $name === 'proxyma') {
                expect($svcNets)->not->toContain('net-data');
            }
            if ($name !== 'proxyma') {
                expect($svcNets)->not->toContain('net-egress');
            }
            if (str_ends_with($name, '-scheduler')) {
                expect($svc['init'] ?? false)->toBeTrue("{$name} requires init: true");
            }
            if ($name === 'community-realtime') {
                expect($svc['ulimits']['nofile']['soft'] ?? null)->toBe(65536);
            }
        }
        expect($services['pgsql']['stop_signal'] ?? null)->toBe('SIGINT');
    });
});
