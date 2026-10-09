<?php

namespace SchoolOrg;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use App\Runtime\CompositionManifest;
use AzGuard\Contracts\PermissionLayer;
use Identity\Contracts\SchoolPermissionReader;
use SchoolOrg\Infrastructure\Authorization\MembershipPermissionLayer;
use SchoolOrg\Infrastructure\Authorization\MembershipPermissionReader;
use SchoolOrg\Infrastructure\Authorization\MembershipRoleSource;
use App\Runtime\RuntimeSelection;
use Platform\Contracts\LifecycleSchoolDirectory;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use SchoolOrg\Application\Onboarding\EnsureSchool;
use SchoolOrg\Contracts\ClassGroupMembershipWriter;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Contracts\ClassTeachingReader;
use SchoolOrg\Contracts\HomeroomClassReader;
use SchoolOrg\Contracts\JournalSubjectReader;
use SchoolOrg\Contracts\ScheduleRecalculator;
use SchoolOrg\Contracts\ScheduleSource;
use SchoolOrg\Contracts\SchoolClassReader;
use SchoolOrg\Contracts\SchoolMinistryDenormWriter;
use SchoolOrg\Contracts\SchoolOnboarder;
use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Infrastructure\ClassGroupMembershipEloquentWriter;
use SchoolOrg\Infrastructure\ClassSubjectStudentEloquentReader;
use SchoolOrg\Infrastructure\ClassTeachingEloquentReader;
use SchoolOrg\Infrastructure\Erasure\SchoolLifecycleDirectory;
use SchoolOrg\Infrastructure\Erasure\SchoolOrgRetainHandler;
use SchoolOrg\Infrastructure\HomeroomClassEloquentReader;
use SchoolOrg\Infrastructure\ScheduleSourceReader;
use SchoolOrg\Infrastructure\SchoolClassEloquentReader;
use SchoolOrg\Infrastructure\SchoolEloquentReader;
use SchoolOrg\Infrastructure\SchoolMinistryDenormEloquentWriter;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class SchoolOrgServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/az-guard.php', 'az-guard');
        foreach ([PermissionLayer::class => MembershipPermissionLayer::class, SchoolPermissionReader::class => MembershipPermissionReader::class, MembershipRoleSource::class => MembershipRoleSource::class] as $abstract => $concrete) {
            $this->app->scoped($abstract, function () use ($concrete) {
                $this->app->make(CompositionManifest::class)->requireCapability('school.identity_account_validation');

                return $this->app->build($concrete);
            });
        }
        $this->app->bind(LifecycleSchoolDirectory::class, SchoolLifecycleDirectory::class);
        $this->app->bind(abstract: JournalSubjectReader::class, concrete: Infrastructure\JournalSubjectReader::class);
        $this->app->bind(abstract: ScheduleSource::class, concrete: ScheduleSourceReader::class);
        $this->app->bind(abstract: ClassSubjectStudentReader::class, concrete: ClassSubjectStudentEloquentReader::class);
        $this->app->bind(abstract: ClassGroupMembershipWriter::class, concrete: ClassGroupMembershipEloquentWriter::class);
        $this->app->bind(abstract: HomeroomClassReader::class, concrete: HomeroomClassEloquentReader::class);
        $this->app->bind(abstract: ClassTeachingReader::class, concrete: ClassTeachingEloquentReader::class);
        $this->app->bind(abstract: SchoolReader::class, concrete: SchoolEloquentReader::class);
        $this->app->bind(abstract: SchoolOnboarder::class, concrete: EnsureSchool::class);
        $this->app->bind(abstract: SchoolMinistryDenormWriter::class, concrete: SchoolMinistryDenormEloquentWriter::class);
        $this->app->bind(abstract: SchoolClassReader::class, concrete: SchoolClassEloquentReader::class);
    }

    public function boot(): void
    {
        // AzGuard Context installs its default layer after owner register().
        $this->app->forgetInstance(PermissionLayer::class);
        $this->app->scoped(PermissionLayer::class, function () {
            $this->app->make(CompositionManifest::class)->requireCapability('school.identity_account_validation');

            return $this->app->build(MembershipPermissionLayer::class);
        });
        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'org_archive', handler: SchoolOrgRetainHandler::class, models: [ClassSubject::class, ClassGroupMember::class, SchoolEventParticipant::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        $this->app->make(SettingsScopeRegistrar::class)->registerParents(
            level: 'school',
            parents: function (string $id): array {
                $query = School::query();
                if (DB::transactionLevel() > 0) {
                    $query->sharedLock();
                }
                $school = $query->findOrFail($id);

                return array_filter(['country' => $school->country_id, 'region' => $school->region_id,
                    'network' => $school->network_id, 'school_type' => $school->type_id], fn ($id): bool => $id !== null);
            },
        );
        foreach (['network' => SchoolNetwork::class, 'school_type' => SchoolType::class] as $level => $model) {
            $this->app->make(SettingsScopeRegistrar::class)->registerScope(level: $level, authorize: function (?string $id, ?string $schoolId, bool $platform) use ($level, $model): bool {
                $column = $level === 'network' ? 'network_id' : 'type_id';

                return $id !== null && $model::query()->whereKey($id)->exists()
                    && ($platform || School::query()->whereKey($schoolId)->where($column, $id)->exists());
            });
        }
        $this->app->make(SettingsScopeRegistrar::class)->registerScope(
            level: 'class',
            authorize: fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || SchoolClass::query()->whereKey($id)->where(column: 'school_id', operator: '=', value: $schoolId)->exists(),
        );
        $this->app->make(SettingsScopeRegistrar::class)->registerScope(
            level: 'class_subject',
            authorize: fn (?string $id, ?string $schoolId, bool $platform): bool => $platform || ClassSubject::query()->whereKey($id)->where(column: 'school_id', operator: '=', value: $schoolId)->exists(),
        );
        foreach (['saved', 'deleted'] as $verb) {
            Event::listen('eloquent.'.$verb.': '.CalendarDay::class, function (CalendarDay $day): void {
                $date = $day->date->toDateString();
                $this->app->make(ScheduleRecalculator::class)->recalculate(schoolId: $day->school_id, from: $date, to: $date);
                $originalDate = $day->getOriginal('date');
                if ($originalDate instanceof Carbon && $originalDate->toDateString() !== $date) {
                    $old = $originalDate->toDateString();
                    $this->app->make(ScheduleRecalculator::class)->recalculate(schoolId: $day->school_id, from: $old, to: $old);
                }
            });
        }
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if ($this->app->make(RuntimeSelection::class)->isProcess('console') && is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
