<?php

declare(strict_types=1);

namespace EdufyTools\Tests\Docker;

use PHPUnit\Framework\TestCase;

/**
 * Verifies the 4-Net Zero-Trust modular production Compose topology (`compose.prod.zero-trust.yaml`)
 * enforces every FlexCRM container hardening invariant (S10).
 */
final class ComposeModuleCompositionTest extends TestCase
{
    /** @return array<string, mixed> */
    private function loadZeroTrustConfig(): array
    {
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
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), 'docker compose config failed: '.$stderr);

        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function test_four_net_zero_trust_isolation_and_hardening(): void
    {
        $cfg = $this->loadZeroTrustConfig();
        $nets = $cfg['networks'];
        self::assertArrayHasKey('net-edge', $nets);
        self::assertArrayHasKey('net-mesh', $nets);
        self::assertArrayHasKey('net-data', $nets);
        self::assertArrayHasKey('net-egress', $nets);
        self::assertTrue($nets['net-mesh']['internal'] ?? false);
        self::assertTrue($nets['net-data']['internal'] ?? false);

        $services = $cfg['services'];
        self::assertCount(44, $services); // 12 owners * 3 + 2 BFFs + 1 realtime + 5 chassis (edge-proxy, pgbouncer, pgsql, redis, proxyma)

        foreach ($services as $name => $svc) {
            $svcNets = array_keys($svc['networks'] ?? []);
            // Hardening parity on every single container (S10)
            self::assertSame('never', $svc['pull_policy'] ?? null, "{$name} pull_policy");
            self::assertTrue($svc['read_only'] ?? false, "{$name} read_only");
            self::assertSame(['ALL'], $svc['cap_drop'] ?? null, "{$name} cap_drop");
            self::assertContains('no-new-privileges:true', $svc['security_opt'] ?? [], "{$name} no-new-privileges");
            self::assertGreaterThanOrEqual(128, (int) ($svc['pids_limit'] ?? 0), "{$name} pids_limit");
            self::assertNotEmpty($svc['user'] ?? null, "{$name} non-root user");

            // Sole host-port publisher: edge-proxy
            if ($name !== 'edge-proxy') {
                self::assertEmpty($svc['ports'] ?? [], "{$name} must not publish host ports");
            }
            // edge-proxy and proxyma must NEVER touch net-data
            if ($name === 'edge-proxy' || $name === 'proxyma') {
                self::assertNotContains('net-data', $svcNets, "{$name} must not attach to net-data");
            }
            // Only proxyma may attach to net-egress
            if ($name !== 'proxyma') {
                self::assertNotContains('net-egress', $svcNets, "{$name} must not attach to net-egress");
            }
            // Schedulers must reap zombies via init: true
            if (str_ends_with($name, '-scheduler')) {
                self::assertTrue($svc['init'] ?? false, "{$name} requires init: true");
            }
            // Realtime needs elevated nofile ulimit
            if ($name === 'community-realtime') {
                self::assertSame(65536, $svc['ulimits']['nofile']['soft'] ?? null);
            }
        }
        self::assertSame('SIGINT', $services['pgsql']['stop_signal'] ?? null);
    }
}
