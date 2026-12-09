<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Onboarding;

use Carbon\CarbonImmutable;
use Closure;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use SchoolOrg\Application\Ports\Government\TerritoryReader;
use SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer;
use SchoolOrg\Contracts\SchoolOnboarder;
use SchoolOrg\Domain\Enums\SchoolBillingMode;
use SchoolOrg\Domain\Enums\SchoolOwnershipKind;
use SchoolOrg\Domain\Models\School;

final readonly class EnsureSchool implements SchoolOnboarder
{
    public function __construct(
        private TerritoryReader|Closure|null $territories = null,
        private SchoolCreationAuthorizer|Closure|null $authorizer = null,
        private AuditPort|Closure|null $audit = null,
        private TenantContext|Closure|null $tenant = null,
    ) {}

    /** @param (Closure(): void)|null $beforeCommit */
    public function ensure(
        string $actorId,
        string $countryCode,
        string $regionCode,
        string $schoolKey,
        ?string $name = null,
        ?Closure $beforeCommit = null,
        ?SchoolOwnershipKind $ownershipKind = null,
        ?SchoolBillingMode $billingMode = null,
    ): string {
        ServiceCatalog::requireCapability('school.onboarding.create');
        if (preg_match('/^[a-z0-9][a-z0-9-]{2,63}$/D', $schoolKey) !== 1) {
            throw new RuntimeException('School key must use 3–64 lowercase letters, digits or hyphens.');
        }
        if (($ownershipKind === null) !== ($billingMode === null)) {
            throw new InvalidArgumentException('School ownership and billing mode must be supplied together.');
        }
        if ($ownershipKind !== null && $billingMode !== null) {
            $billingMode->assertCompatibleWith($ownershipKind);
        }

        $territory = $this->resolveTerritories()->activePair(countryCode: $countryCode, regionCode: $regionCode);
        if ($territory === null) {
            throw new RuntimeException('Country and region must be an active reference pair.');
        }

        $this->resolveAuthorizer()->assertAllowed(actorId: $actorId, countryId: $territory->countryId);

        return DB::transaction(function () use ($actorId, $territory, $countryCode, $regionCode, $schoolKey, $name, $beforeCommit, $ownershipKind, $billingMode): string {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['edufy-school-onboard']);
            $school = School::query()->firstOrCreate(
                attributes: ['public_slug' => $schoolKey],
                values: [
                    'name' => $name ?: $schoolKey,
                    'country_id' => $territory->countryId,
                    'region_id' => $territory->regionId,
                    'onboarded_at' => now(),
                    'billing_classification_status' => $ownershipKind === null ? 'pending_classification' : 'classified',
                    'ownership_kind' => $ownershipKind,
                    'billing_mode' => $billingMode,
                    'billing_profile_classified_at' => $ownershipKind === null
                        ? null
                        : CarbonImmutable::parse(DB::scalar('SELECT clock_timestamp()')),
                ],
            );

            if ($school->country_id !== $territory->countryId || $school->region_id !== $territory->regionId) {
                throw new RuntimeException('Existing school key belongs to another territory.');
            }

            if ($school->wasRecentlyCreated) {
                $this->resolveTenant()->runFor(new TenantKey('school', $school->id), function () use ($actorId, $school, $territory, $countryCode, $regionCode, $schoolKey): void {
                    $this->resolveAudit()->write(new AuditRecord(
                        action: 'admin.school.create',
                        actorId: $actorId,
                        actorRole: 'platform_admin',
                        panel: 'admin',
                        schoolId: $school->id,
                        objectType: 'school',
                        objectId: $school->id,
                        scopeType: 'region',
                        scopeId: $territory->regionId,
                        payload: [
                            'country_code' => $countryCode,
                            'region_code' => $regionCode,
                            'school_key' => $schoolKey,
                        ],
                    ));
                });
            }

            if ($beforeCommit !== null) {
                $beforeCommit();
            }

            return $school->id;
        });
    }

    private function resolveTerritories(): TerritoryReader
    {
        $dependency = $this->territories;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TerritoryReader::class));
    }

    private function resolveAuthorizer(): SchoolCreationAuthorizer
    {
        $dependency = $this->authorizer;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(SchoolCreationAuthorizer::class));
    }

    private function resolveAudit(): AuditPort
    {
        $dependency = $this->audit;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuditPort::class));
    }

    private function resolveTenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }
}
