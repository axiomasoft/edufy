<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Onboarding;

use Identity\Contracts\SchoolCreationAuthorizer;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\TenantContext;
use RuntimeException;
use SchoolOrg\Contracts\SchoolOnboarder;
use SchoolOrg\Contracts\TerritoryReader;
use SchoolOrg\Domain\Models\School;

final readonly class EnsureSchool implements SchoolOnboarder
{
    public function __construct(
        private TerritoryReader $territories,
        private SchoolCreationAuthorizer $authorizer,
        private AuditPort $audit,
        private TenantContext $tenant,
    ) {}

    public function ensure(string $actorId, string $countryCode, string $regionCode, string $schoolKey, ?string $name = null): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{2,63}$/D', $schoolKey) !== 1) {
            throw new RuntimeException('School key must use 3–64 lowercase letters, digits or hyphens.');
        }

        $territory = $this->territories->activePair(countryCode: $countryCode, regionCode: $regionCode);
        if ($territory === null) {
            throw new RuntimeException('Country and region must be an active reference pair.');
        }

        $this->authorizer->assertAllowed(actorId: $actorId, countryId: $territory->countryId);

        return DB::transaction(function () use ($actorId, $territory, $countryCode, $regionCode, $schoolKey, $name): string {
            $school = School::query()->firstOrCreate(
                attributes: ['public_slug' => $schoolKey],
                values: [
                    'name' => $name ?: $schoolKey,
                    'country_id' => $territory->countryId,
                    'region_id' => $territory->regionId,
                    'onboarded_at' => now(),
                ],
            );

            if ($school->country_id !== $territory->countryId || $school->region_id !== $territory->regionId) {
                throw new RuntimeException('Existing school key belongs to another territory.');
            }

            if ($school->wasRecentlyCreated) {
                $this->tenant->runForSchool($school->id, function () use ($actorId, $school, $territory, $countryCode, $regionCode, $schoolKey): void {
                    $this->audit->write(new AuditRecord(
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

            return $school->id;
        });
    }
}
