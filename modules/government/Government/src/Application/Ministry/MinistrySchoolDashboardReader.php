<?php

declare(strict_types=1);

namespace Government\Application\Ministry;

use Government\Infrastructure\Composition\GovernmentAdmission;

use AzGuard\Contracts\PermissionResolverInterface;
use Government\Authorization\GovPermission;
use Government\Contracts\MinistryJurisdiction;
use Government\Contracts\MinistrySeeLevel;
use Government\Contracts\MinistryVisibilityTarget;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Identity\Domain\Models\User;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MinistrySchoolDashboardReader
{
    public function __construct(
        private MinistryJurisdiction|\Closure|null $jurisdiction = null,
        private MinistryContextRunner|\Closure|null $context = null,
        private PermissionResolverInterface|\Closure|null $permissions = null,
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
        $dashboard = $this->tenant->runForSchool(
            schoolId: $schoolId,
            operation: function () use ($officialUserId, $ministryId, $schoolId): ?array {
                $inJurisdiction = $this->jurisdiction->isSchoolUnderMinistry(
                    ministryId: $ministryId,
                    schoolId: $schoolId,
                );
                if ($this->jurisdiction->seeLevel(
                    target: MinistryVisibilityTarget::SchoolOrganization,
                    schoolInJurisdiction: $inJurisdiction,
                ) !== MinistrySeeLevel::Dashboard) {
                    return null;
                }

                /** @var array<string, mixed>|null $ministryDashboard */
                $ministryDashboard = $this->context->runForMinistry(
                    userId: $officialUserId,
                    ministryId: $ministryId,
                    operation: function () use ($officialUserId, $ministryId, $schoolId): array|null {
                        $user = User::query()->findOrFail($officialUserId);
                        if (! $this->permissions
                            ->forUser(user: $user, panelId: 'gov')
                            ->grants('gov.'.GovPermission::SchoolsDashboardView->value)) {
                            return null;
                        }

                        /** @var array<string, mixed>|null $result */
                        $result = $this->audit->sensitiveRead(
                            record: new AuditRecord(
                                action: 'gov.school_dashboard.read',
                                actorId: $officialUserId,
                                actorRole: $user->is_platform_admin ? 'platform_admin' : 'ministry_official',
                                panel: 'gov',
                                schoolId: $schoolId,
                                accessKind: 'read',
                                objectType: 'gov_ministry_school_stats_daily',
                                objectId: $schoolId,
                                scopeType: 'ministry',
                                scopeId: $ministryId,
                            ),
                            read: function () use ($ministryId, $schoolId): ?array {
                                $stats = new GovMinistrySchoolStatsDaily;
                                $row = GovMinistrySchoolStatsDaily::query()
                                    ->where(column: $stats->qualifyColumn('ministry_id'), operator: '=', value: $ministryId)
                                    ->where(column: $stats->qualifyColumn('school_id'), operator: '=', value: $schoolId)
                                    ->orderByDesc(column: 'date')
                                    ->first();

                                if ($row === null) {
                                    return null;
                                }

                                return [
                                    'school_id' => $schoolId,
                                    'students_active_count' => $row->students_active_count,
                                    'attendance_rate' => $row->attendance_rate !== null ? (float) $row->attendance_rate : null,
                                    'avg_mark' => $row->avg_mark !== null ? (float) $row->avg_mark : null,
                                ];
                            },
                        );

                        return $result;
                    },
                );

                return $ministryDashboard;
            },
        );

        return $dashboard;
    }
}
