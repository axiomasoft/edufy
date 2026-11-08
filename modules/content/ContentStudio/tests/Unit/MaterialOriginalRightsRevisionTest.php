<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Unit;

use Carbon\CarbonImmutable;
use ContentStudio\Application\Knowledge\Rights\MaterialRightsLifecycleService;
use ContentStudio\Domain\Knowledge\Models\KbMaterialRightsRevision;
use ContentStudio\Infrastructure\Unavailable\Domain\AzguardMaterialRightsAuthority;
use ContentStudio\Infrastructure\Unavailable\Domain\VaulterMaterialOriginalCustody;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

final class MaterialOriginalRightsRevisionTest extends TestCase
{
    private mixed $previousDatabase;

    private ?ConnectionResolverInterface $previousConnectionResolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDatabase = DB::getFacadeRoot();
        $this->previousConnectionResolver = Model::getConnectionResolver();

        // Pure unit tests must not inherit a database manager from a torn-down app.
        DB::swap(new class
        {
            public function transactionLevel(): int
            {
                return 0;
            }
        });
        Model::unsetConnectionResolver();
    }

    protected function tearDown(): void
    {
        $this->previousDatabase === null
            ? DB::clearResolvedInstance('db')
            : DB::swap($this->previousDatabase);
        if ($this->previousConnectionResolver !== null) {
            Model::setConnectionResolver($this->previousConnectionResolver);
        }

        parent::tearDown();
    }

    public function test_default_vaulter_and_azguard_ports_fail_closed_with_capability_unavailable(): void
    {
        $vaulter = new VaulterMaterialOriginalCustody;

        try {
            $vaulter->verifyOriginalVersion(
                fileVersionId: '01920000-0000-7000-8000-000000000001',
                versionNumber: 1,
                sha256: str_repeat('a', 64),
                sizeBytes: 1024,
                contentType: 'application/pdf',
                actorId: '01920000-0000-7000-8000-0000000000b1',
            );
            self::fail('Default VaulterMaterialOriginalCustody must fail closed.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('content.vaulter.material_original_custody', $e->operation);
            self::assertSame('vaulter', $e->owner);
        }

        $azguard = new AzguardMaterialRightsAuthority;

        try {
            $azguard->authorizeRightsRevision(
                reviewerId: '01920000-0000-7000-8000-0000000000b1',
                sourceId: '01920000-0000-7000-8000-000000000010',
                sourceRevision: 1,
                originalId: '01920000-0000-7000-8000-000000000020',
                rightsBasis: 'publisher_license',
                evidenceRef: 'evidence:contract-2026',
                processingPolicyRef: 'policy:ru-edu-v1',
                processingPolicyRevision: 'rev-1',
                allowedActions: ['acquisition.storage', 'transformation.publication'],
                allowedPurposes: ['knowledge.publication'],
                allowedRegions: ['RU'],
                requestIndefiniteTerm: false,
                requestUnboundedAge: false,
            );
            self::fail('Default AzguardMaterialRightsAuthority must fail closed.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('content.azguard.material_rights_authority', $e->operation);
            self::assertSame('azguard', $e->owner);
        }
    }

    public function test_canonical_constants_enforce_byte_ceiling_mime_allowlist_and_action_taxonomy(): void
    {
        self::assertSame(33_554_432, MaterialRightsLifecycleService::MAX_ORIGINAL_BYTES);
        self::assertContains('application/pdf', MaterialRightsLifecycleService::ALLOWED_CONTENT_TYPES);
        self::assertNotContains('application/x-msdownload', MaterialRightsLifecycleService::ALLOWED_CONTENT_TYPES);
        self::assertContains('model.training', MaterialRightsLifecycleService::CANONICAL_ACTIONS);
        self::assertContains('provider.transfer', MaterialRightsLifecycleService::CANONICAL_ACTIONS);
        self::assertContains('transformation.publication', MaterialRightsLifecycleService::CANONICAL_ACTIONS);
    }

    public function test_rights_revision_model_checks_source_revision_and_original_binding_freshness(): void
    {
        $effectiveFrom = CarbonImmutable::parse('2026-01-01T00:00:00Z');
        $expiresAt = CarbonImmutable::parse('2027-01-01T00:00:00Z');

        $revision = new KbMaterialRightsRevision([
            'source_revision' => 2,
            'original_id' => '01920000-0000-7000-8000-0000000000aa',
            'rights_revision' => 1,
            'effective_from' => $effectiveFrom,
            'expires_at' => $expiresAt,
            'indefinite_term_adjudicated' => false,
            'status' => 'active',
            'revoked_at' => null,
        ]);

        $at = CarbonImmutable::parse('2026-06-01T00:00:00Z');

        self::assertTrue($revision->isCurrentAt($at, 2, '01920000-0000-7000-8000-0000000000aa'));
        self::assertFalse($revision->isCurrentAt($at, 3, '01920000-0000-7000-8000-0000000000aa'));
        self::assertFalse($revision->isCurrentAt($at, 2, '01920000-0000-7000-8000-0000000000bb'));
        self::assertFalse($revision->isCurrentAt($at, 2, null));
    }
}
