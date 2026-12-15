<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AgenTools\Schema\CanonProfile;
use AgenTools\Schema\HashProfileVerifier;
use AgenTools\Schema\Legacy202609Canonicalizer;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\CanonicalJson;
use AgenToolsPlatform\Core\Common\TenantId;
use AiCore\Infrastructure\AgenTools\SdkCanonicalJson;
use DomainException;
use Edufy\Testing\ServiceTestCase;
use InvalidArgumentException;

final class DualHashCompatReadTest extends ServiceTestCase
{
    public function test_twenty_frozen_vectors_through_the_host_bindings(): void
    {
        $path = getenv('AGENTOOLS_F1_VECTORS') ?: dirname(__DIR__, 5)
            .'/plans/MASTER-PLAN/examples/golden-vectors/canon-2026-09-vs-v1.vectors.json';
        if (! is_file($path) && ! getenv('AGENTOOLS_F1_VECTORS')) {
            // Linked worktrees can share the supervisor's read-only fixtures.
            $path = getenv('HOME').'/projects/edufy/plans/MASTER-PLAN/examples/golden-vectors/canon-2026-09-vs-v1.vectors.json';
        }
        if (! is_file($path) && ! getenv('AGENTOOLS_F1_VECTORS')) {
            // The suite container mounts the worktree alone. Verify the staged frozen input.
            $path = dirname(__DIR__, 5).'/storage/hybrid/master-plan/phase-05/P5.2/tmp/canon-2026-09-vs-v1.vectors.json';
            self::assertFileExists($path);
            self::assertSame('241b639123d97076a98f443d9d53e466568fc5107545e1f4a3de9d5c1562e277', hash_file('sha256', $path));
        }
        self::assertFileExists($path);
        $fixture = json_decode(file_get_contents($path), false, 513, JSON_THROW_ON_ERROR);
        $json = app(CanonicalJson::class);
        $sdk = app(SdkCanonicalJson::class);
        $hasher = app(CanonicalHasher::class);
        $profiles = app(HashProfileVerifier::class);
        $legacy = new Legacy202609Canonicalizer;
        // The v1 vectors use a scoped wire ID. Platform TenantId only accepts the unscoped spelling.
        $wireTenant = 'school:demo';
        $tenant = new TenantId('school-demo');
        self::assertSame(HashProfileVerifier::HASH_DOMAIN_V1, $fixture->hash_domain_v1);
        $ids = [];
        foreach ($fixture->value_vectors as $row) {
            $ids[] = $row->id;
            $value = $row->input;
            $bytes = $sdk->canonicalize($value);
            self::assertSame($row->expected_jcs_v1, $bytes, $row->id);
            self::assertSame($row->expected_jcs_2026_09, $legacy->canonicalize($value), $row->id);
            self::assertSame($row->differs_between_profiles, $bytes !== $row->expected_jcs_2026_09);
            $envelope = $sdk->canonicalize([
                'domain' => 'demo', 'hash_domain' => $fixture->hash_domain_v1,
                'payload' => $value, 'tenant_id' => $wireTenant,
            ]);
            self::assertSame($row->expected_hash_v1, 'sha-256:'.hash('sha256', $envelope), $row->id);
            self::assertSame($row->expected_hash_v1, $profiles->hashV1($wireTenant, 'demo', $value), $row->id);
            self::assertSame(CanonProfile::Rfc8785V1, $profiles->verifyStored($row->id,
                CanonProfile::Rfc8785V1, $row->expected_hash_v1, $wireTenant, 'demo', $value));

            $current = $profiles->hashV1($tenant->value, 'demo', $value);
            self::assertNotSame($row->expected_hash_v1, $current, $row->id);
            self::assertSame($current, $hasher->hash($tenant, 'demo', $value)->value);
            self::assertSame($current, $hasher->hashV1($tenant, 'demo', $value)->value);
            self::assertSame(CanonProfile::Rfc8785V1, $hasher->verifyStored($row->id,
                CanonProfile::Rfc8785V1, $current, $tenant, 'demo', $value));
            $old = $row->expected_hash_legacy_2026_09;
            self::assertSame(CanonProfile::Legacy202609Escaped, $hasher->verifyStored($row->id,
                CanonProfile::Legacy202609Escaped, $old, $tenant, 'demo', $value));
            self::assertSame($bytes, $sdk->canonicalize($value));
            if ($row->id === 'JCS-02') {
                self::assertSame(CanonProfile::Legacy202609Escaped, $hasher->verifyStored('untagged',
                    CanonProfile::Legacy202609Untagged, $old, $tenant, 'demo', $value));
            }
        }
        foreach ($fixture->number_and_rejection_vectors as $row) {
            $ids[] = $row->id;
            try {
                if (isset($row->stored_profile)) {
                    $hasher->verifyStored($row->id, CanonProfile::from($row->stored_profile),
                        $hasher->hashV1($tenant, 'demo', $row->input)->value, $tenant, 'demo', $row->input);
                    self::fail($row->id);
                }
                $canonical = $json->canonicalizeJson($row->raw_json);
                self::assertNull($row->expect_error);
                self::assertSame($row->expected_jcs_v1, $canonical, $row->id);
            } catch (DomainException|InvalidArgumentException $error) {
                self::assertNotNull($row->expect_error);
                self::assertSame($row->expect_error, $error->getMessage(), $row->id);
            }
        }
        self::assertSame(array_map(fn (int $id) => sprintf('JCS-%02d', $id), range(1, 20)), $ids);
    }

    public function test_a_tagged_receipt_cannot_downgrade_to_the_other_profile(): void
    {
        $hasher = app(CanonicalHasher::class);
        $tenant = new TenantId('school-demo');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('HASH_MISMATCH');
        $hasher->verifyStored('receipt', CanonProfile::Legacy202609Escaped, $hasher->hashV1($tenant, 'demo', 1)->value,
            $tenant, 'demo', 1);
    }
}
