<?php

declare(strict_types=1);

namespace Government\Infrastructure\Composition;

/** Exact existing resolution targets; this does not export any neighbor source. */
final class GovernmentOperations
{
    public static function pending(): array
    {
        return [
            'Government\\Contracts\\MinistryVettingProcess' => 'government.vetting.execute',
            'Government\\Application\\Vetting\\MinistryVettingProcessHandler' => 'government.vetting.execute',
            'Government\\Infrastructure\\Files\\MinistryVerificationAttachable' => 'government.files.verification_visibility',
            'Government\\Domain\\Showcase\\Services\\MinistryDashboardBuilder' => 'government.school.daily_projection',
            'Government\\Domain\\Showcase\\Jobs\\RebuildMinistryStatsDailyJob' => 'government.school.daily_projection',
            'Government\\Domain\\Showcase\\Listeners\\RecalculateOnJurisdictionChange' => 'government.school.daily_projection',
            'Government\\Domain\\Reporting\\Services\\ContingentSnapshotBuilder' => 'government.school.contingent_projection',
            'Government\\Domain\\Reporting\\Jobs\\BuildAnnualContingentSnapshotJob' => 'government.school.contingent_projection',
            'Government\\Domain\\Reporting\\Services\\ContingentSnapshotExporter' => 'government.contingent.export',
            'Government\\Application\\Ministry\\MinistryContextRunner' => 'government.identity.ministry_context',
            'Government\\Application\\Ministry\\MinistrySchoolDashboardReader' => 'government.dashboard.read',
            'Government\\Domain\\Ministry\\Actions\\ChangeSchoolJurisdiction' => 'government.jurisdiction.change',
            'Government\\Domain\\Ministry\\Services\\SchoolJurisdictionService' => 'government.jurisdiction.change',
            'Government\\Domain\\Ministry\\Actions\\RevokeMinistryMembership' => 'government.membership.expire',
            'Government\\Domain\\Ministry\\Jobs\\ExpireMinistryMembershipsJob' => 'government.membership.expire',
            'Government\\Infrastructure\\Notifications\\RegisterCategories' => 'government.notifications.category',
        ];
    }
}
