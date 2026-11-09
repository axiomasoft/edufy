<?php

declare(strict_types=1);

namespace Government\Application\Ministry;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Authorization\GovPermission;
use Government\Contracts\MinistryJurisdiction;
use Government\Contracts\MinistrySeeLevel;
use Government\Contracts\MinistryVisibilityTarget;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Infrastructure\Composition\GovernmentAdmission;

final readonly class MinistrySchoolDashboardReader
{
    public function __construct(
        private MinistryJurisdiction|\Closure|null $jurisdiction = null,
        private MinistryContextRunner|\Closure|null $context = null,
        private MinistryAuthorization|\Closure|null $permissions = null,
        private TenantContext|\Closure|null $tenant = null,
        private AuditPort|\Closure|null $audit = null,
    ) {
        GovernmentAdmission::require('government.dashboard.read');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(string $officialUserId, string $ministryId, string $schoolId): ?array
    {
        GovernmentAdmission::require('government.dashboard.read');
        /** @var array<string, mixed>|null $dashboard */
        $dashboard = $this->tenant()->runFor(new TenantKey('school', $schoolId), function () use ($officialUserId, $ministryId, $schoolId): ?array {
            $inJurisdiction = $this->jurisdiction()->isSchoolUnderMinistry(
                ministryId: $ministryId,
                schoolId: $schoolId,
            );
            if ($this->jurisdiction()->seeLevel(
                target: MinistryVisibilityTarget::SchoolOrganization,
                schoolInJurisdiction: $inJurisdiction,
            ) !== MinistrySeeLevel::Dashboard) {
                return null;
            }

            /** @var array<string, mixed>|null $ministryDashboard */
            $ministryDashboard = $this->context()->runForMinistry(
                userId: $officialUserId,
                ministryId: $ministryId,
                operation: function () use ($officialUserId, $ministryId, $schoolId): ?array {
                    if (! $this->permissions()->grants(userId: $officialUserId, panelId: 'gov', permission: 'gov.'.GovPermission::SchoolsDashboardView->value)) {
                        return null;
                    }

                    /** @var array<string, mixed>|null $result */
                    $result = $this->audit()->sensitiveRead(
                        record: new AuditRecord(
                            action: 'gov.school_dashboard.read',
                            actorId: $officialUserId,
                            actorRole: $this->permissions()->isPlatformAdmin($officialUserId) ? 'platform_admin' : 'ministry_official',
                            panel: 'gov',
                            schoolId: $schoolId,
                            accessKind: 'read',
                            objectType: 'gov_ministry_school_stats_daily',
                            objectId: $schoolId,
                            scopeType: 'ministry',
                            scopeId: $ministryId,
                        ),
                        read: function () use ($ministryId, $schoolId): ?array {
                            $row = GovMinistrySchoolStatsDaily::latestVisible($ministryId, $schoolId);

                            if ($row === null) {
                                return null;
                            }

                            return [
                                'school_id' => $schoolId,
                                'students_active_count' => $row->students_active_count,
                                'attendance_rate' => $row->attendance_rate !== null ? (float) $row->attendance_rate : null,
                                'avg_mark' => $row->avg_mark !== null ? (float) $row->avg_mark : null,
                                'source_provenance' => $row->source_provenance,
                                'completeness' => $row->source_provenance['completeness'] ?? 'missing',
                            ];
                        },
                    );

                    return $result;
                },
            );

            return $ministryDashboard;
        });

        return $dashboard;
    }

    private function jurisdiction(): MinistryJurisdiction
    {
        return GovernmentAdmission::resolve($this->jurisdiction, MinistryJurisdiction::class);
    }

    private function context(): MinistryContextRunner
    {
        return GovernmentAdmission::resolve($this->context, MinistryContextRunner::class);
    }

    private function permissions(): MinistryAuthorization
    {
        return GovernmentAdmission::resolve($this->permissions, MinistryAuthorization::class);
    }

    private function tenant(): TenantContext
    {
        return GovernmentAdmission::resolve($this->tenant, TenantContext::class);
    }

    private function audit(): AuditPort
    {
        return GovernmentAdmission::resolve($this->audit, AuditPort::class);
    }
}
