<?php

declare(strict_types=1);

namespace Government;

use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Settings\ScopeAncestryLeases;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Government\Application\Ministry\MinistryJurisdictionEvaluator;
use Government\Application\Ministry\SchoolJurisdictionWriteGuard;
use Government\Application\Ports\Files\ReplaceAttachments;
use Government\Application\Ports\Files\ResolveDownload;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Application\Ports\Notifications\CategoryRegistry;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Application\Ports\Platform\RetentionDays;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Ports\School\PrescreenPort;
use Government\Application\Ports\School\SchoolAttestationCountsReader;
use Government\Application\Ports\School\SchoolMinistryDenormWriter;
use Government\Application\Ports\School\SchoolReader;
use Government\Authorization\MinistryContextualRoleGrantSource;
use Government\Authorization\MinistryGrantSource;
use Government\Authorization\MinistryPanelProvider;
use Government\Contracts\MinistryJurisdiction;
use Government\Contracts\TerritoryReader;
use Government\Domain\Lifecycle\GovShowcaseLifecycleVerdict;
use Government\Domain\Lifecycle\MinistryStaffRetentionHandler;
use Government\Domain\Models\Country;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\Region;
use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Reporting\Services\ContingentSnapshotExporter;
use Government\Domain\Showcase\GovSourceRegistry;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Government\Domain\Showcase\Listeners\RecalculateOnJurisdictionChange;
use Government\Domain\Showcase\Services\AggregateSuppressor;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Government\Infrastructure\Authorization\LocalMinistryAuthorization;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Government\Infrastructure\Composition\GovernmentOperations;
use Government\Infrastructure\EloquentTerritoryReader;
use Government\Infrastructure\Unavailable\FilesReplaceAttachments;
use Government\Infrastructure\Unavailable\FilesResolveDownload;
use Government\Infrastructure\Unavailable\IdentityAccountReader;
use Government\Infrastructure\Unavailable\IdentityPlatformAdministratorDirectory;
use Government\Infrastructure\Unavailable\NotificationsCategoryRegistry;
use Government\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory;
use Government\Infrastructure\Unavailable\PlatformRetentionDays;
use Government\Infrastructure\Unavailable\PlatformSettingsPort;
use Government\Infrastructure\Unavailable\SchoolGovernmentSchoolFacts;
use Government\Infrastructure\Unavailable\SchoolPrescreenPort;
use Government\Infrastructure\Unavailable\SchoolSchoolAttestationCountsReader;
use Government\Infrastructure\Unavailable\SchoolSchoolMinistryDenormWriter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Opis\JsonSchema\Validator;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class GovernmentServiceProvider extends ServiceProvider
{
    private \WeakMap|\Closure|null $guardedConnections = null;

    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $pending = GovernmentOperations::pending();
        // Global callbacks run before Laravel's typed callback is_subclass_of lookup.
        $this->app->beforeResolving(static function (string $target) use ($pending): void {
            if (isset($pending[$target])) {
                GovernmentAdmission::require($pending[$target]);
            }
        });
        $this->app->bind(Contracts\MinistryVettingProcess::class, Application\Vetting\MinistryVettingProcessHandler::class);
        $this->app->singleton(MinistryContextualRoleGrantSource::class);
        $this->app->singleton(MinistryGrantSource::class);
        $this->app->register(MinistryPanelProvider::class);
        $this->app->bind(abstract: MinistryJurisdiction::class, concrete: MinistryJurisdictionEvaluator::class);
        $this->app->bind(abstract: TerritoryReader::class, concrete: EloquentTerritoryReader::class);
        $this->app->scoped(SchoolJurisdictionWriteGuard::class);
        $this->app->singleton(GovSourceRegistry::class);
        $this->app->scoped(JurisdictionFilter::class);
        $this->app->scoped(AggregateSuppressor::class);
        $this->app->scoped(MinistryDashboardBuilder::class);
        $this->app->scoped(RebuildMinistryStatsDailyJob::class);
        $this->app->scoped(RecalculateOnJurisdictionChange::class);
        $this->app->singleton(PayloadSchemaValidator::class, fn (): PayloadSchemaValidator => new PayloadSchemaValidator(validator: new Validator));
        $this->app->scoped(ContingentSnapshotBuilder::class);
        $this->app->scoped(ContingentSnapshotExporter::class);
        $this->app->scoped(BuildAnnualContingentSnapshotJob::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(ScopeAncestryLeases::class)->register(self::class, 'org_regions', 'region', ['country_id', 'region_id', 'network_id', 'type_id']);
        $machines = $this->app->make(StateMachineRegistrar::class);
        $machine = $this->app->make(Domain\Fsm\MinistryVettingMachine::class);
        $machines->register(subjectType: 'gov_vetting', modelClass: Domain\Models\MinistryStaffVerification::class, edges: $machine->transitions());
        $machines->registerCreation(subjectType: 'gov_vetting', edge: 'gov_vetting.submit', transitionFactory: fn () => $this->app->make(Domain\Fsm\MinistryVettingMachine::class)->creation());
        $machines->register(subjectType: 'gov_membership', modelClass: Domain\Models\MinistryStaff::class, edges: $machine->membershipTransitions(), carrier: $machine->membershipCarrier());
        $this->app->make(AttachmentRegistrar::class)->register(attachableType: Domain\Models\MinistryStaffVerification::class, visibility: function () {
            GovernmentAdmission::require('government.files.verification_visibility');

            return $this->app->make(Infrastructure\Files\MinistryVerificationAttachable::class);
        });
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(Domain\Ministry\Jobs\ExpireMinistryMembershipsJob::class)->daily()->withoutOverlapping();
        });
        Relation::morphMap([
            'org_countries' => Country::class,
            'org_ministries' => Ministry::class,
            'org_regions' => Region::class,
        ]);
        $settings = $this->app->make(SettingsScopeRegistrar::class);
        foreach (['country' => Country::class, 'region' => Region::class] as $level => $model) {
            $settings->registerScope(level: $level, authorize: function (?string $id, ?string $schoolId, bool $platform) use ($level, $model): bool {
                if (! $platform && $schoolId !== null) {
                    GovernmentAdmission::require('government.settings.school_reference');
                }
                if ($id === null || ! $model::query()->whereKey($id)->exists()) {
                    return false;
                }

                if ($platform || $schoolId === null) {
                    return $platform;
                }
                $school = $this->app->make(SchoolReader::class)->get(schoolId: $schoolId);

                return $level === 'country'
                    ? $school?->countryId === $id
                    : $school?->regionId === $id;
            });
        }
        $settings->registerParents(level: 'region', parents: function (string $id): array {
            $query = Region::query();
            if (DB::transactionLevel() > 0) {
                $query->sharedLock();
            }

            return ['country' => $query->findOrFail($id)->country_id];
        });

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->bindSchoolJurisdictionWriteGuard(connection: $event->connection);
        });
        foreach (DB::getConnections() as $connection) {
            $this->bindSchoolJurisdictionWriteGuard(connection: $connection);
        }

        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        MinistryStaffRetentionHandler::register(registry: $registry);
        $registry->registerErasure(contour: 'gov_staff_verifications', handler: Infrastructure\Vetting\MinistryVerificationRetainHandler::class, models: [Domain\Models\MinistryStaffVerification::class], retentionBasis: 'FSM-23 / INV-137: preserve the historical documentary basis of government access.');
        GovShowcaseLifecycleVerdict::register(registry: $registry);
    }

    private function bindSchoolJurisdictionWriteGuard(Connection $connection): void
    {
        $this->guardedConnections ??= new \WeakMap;
        if (isset($this->guardedConnections[$connection])) {
            return;
        }
        $connection->beforeExecuting(fn (string $sql) => $this->app->make(SchoolJurisdictionWriteGuard::class)->check(sql: $sql));
        $this->guardedConnections[$connection] = true;
    }

    /** A2.5: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(PrescreenPort::class, SchoolPrescreenPort::class);
        $this->app->bind(ReplaceAttachments::class, FilesReplaceAttachments::class);
        $this->app->bind(ResolveDownload::class, FilesResolveDownload::class);
        $this->app->bind(PlatformAdministratorDirectory::class, IdentityPlatformAdministratorDirectory::class);
        $this->app->bind(AccountReader::class, IdentityAccountReader::class);
        $this->app->bind(SettingsPort::class, PlatformSettingsPort::class);
        $this->app->bind(RetentionDays::class, PlatformRetentionDays::class);
        $this->app->bind(SchoolMinistryDenormWriter::class, SchoolSchoolMinistryDenormWriter::class);
        $this->app->bind(SchoolAttestationCountsReader::class, SchoolSchoolAttestationCountsReader::class);
        $this->app->bind(LifecycleSchoolDirectory::class, PlatformLifecycleSchoolDirectory::class);
        $this->app->bind(CategoryRegistry::class, NotificationsCategoryRegistry::class);
        $this->app->bind(MinistryAuthorization::class, LocalMinistryAuthorization::class);
        $this->app->bind(GovernmentSchoolFacts::class, SchoolGovernmentSchoolFacts::class);
    }
}
