<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use AzGuard\Contracts\PermissionLayer;
use AzGuard\Registry\Values\PermissionSet;
use Carbon\CarbonImmutable;
use Contingent\Contracts\StudentAcademicRecordReader;
use Contingent\Contracts\StudentEducationLifecycle;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use DomainException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Application\Users\MergeDuplicateAccounts;
use Identity\Contracts\AccountReader;
use Identity\Contracts\CanonicalAccountResolver;
use Identity\Contracts\ConsentService;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\ParentDigestReader;
use Journal\Domain\Models\AcademicDebt;
use Journal\Tests\Feature\Marks\JournalFixture;
use Platform\Domain\Models\AuditLog;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class CanonicalAccountTest extends TestCase
{
    use RefreshDatabase;

    private function merge(User $source, User $target, ?User $actor = null): string
    {
        $actor ??= User::factory()->create(['is_platform_admin' => true]);

        return app(TenantContext::class)->runPlatform(fn () => app(MergeDuplicateAccounts::class)->merge(
            $actor->id, $source->id, $target->id, $source->id.':'.$target->id, 'human-reviewed duplicate evidence',
        ));
    }

    public function test_one_hop_history_and_idempotent_audit_preserve_raw_references(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $parent = User::factory()->create();
        $link = ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $a->id]);
        $this->assertSame($b->id, $this->merge($a, $b));
        $this->assertSame($b->id, $this->merge($a, $b));
        $reader = app(CanonicalAccountResolver::class);
        $this->assertSame($b->id, $reader->effectiveId($a->id));
        $this->assertSame($reader->historyIds($b->id), $reader->historyIds($a->id));
        $this->assertCount(2, $reader->historyIds($a->id));
        $this->assertSame($a->id, $link->refresh()->student_id);
        $this->assertNotNull($a->refresh()->merged_at);
        $this->assertSame(1, app(TenantContext::class)->runPlatform(fn () => AuditLog::query()->where('action', 'identity.account.merged')->count()));
        $this->assertSame([$b->id], app(AccountReader::class)->notificationRecipientIds([$a->id, $b->id]));
    }

    public function test_merge_flattens_existing_aliases_and_rejects_chain_cycle_and_self(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        $this->merge($a, $b);
        $this->merge($b, $c);
        $this->assertSame($c->id, $a->refresh()->merged_into_id);
        $this->assertSame($c->id, $b->refresh()->merged_into_id);
        $this->assertCount(3, app(CanonicalAccountResolver::class)->historyIds($a->id));
        foreach ([[$c, $a], [$a, $b], [$c, $c]] as [$source, $target]) {
            try {
                $this->merge($source, $target);
                $this->fail('Invalid merge accepted.');
            } catch (DomainException|AuthorizationException) {
                $this->assertNull($c->refresh()->merged_into_id);
            }
        }
    }

    public function test_authority_context_and_confirmed_pair_are_required(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $service = app(MergeDuplicateAccounts::class);
        foreach (['outsider', 'anonymous', 'self', 'unconfirmed', 'empty-evidence', 'school'] as $case) {
            try {
                $operation = fn () => $service->merge(
                    match ($case) {
                        'outsider' => User::factory()->create()->id, 'anonymous' => '', 'self' => $a->id, default => $admin->id
                    },
                    $a->id, $b->id, $case === 'unconfirmed' ? $b->id.':'.$a->id : $a->id.':'.$b->id,
                    $case === 'empty-evidence' ? '' : 'verified pair',
                );
                $case === 'school'
                    ? app(TenantContext::class)->runForSchool(School::factory()->create()->id, $operation)
                    : app(TenantContext::class)->runPlatform($operation);
                $this->fail('Unauthorized merge accepted: '.$case);
            } catch (AuthorizationException) {
                $this->assertNull($a->refresh()->merged_into_id);
            }
        }
        $this->assertSame(0, app(TenantContext::class)->runPlatform(fn () => AuditLog::query()->where('action', 'identity.account.merged')->count()));
    }

    public function test_audit_failure_rolls_back_carrier_and_alias_retargeting(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        $this->merge($a, $b);
        $audit = \Mockery::mock(AuditPort::class);
        $audit->shouldReceive('write')->once()->andThrow(new \RuntimeException('audit unavailable'));
        $this->app->instance(AuditPort::class, $audit);
        try {
            $this->merge($b, $c);
            $this->fail('Merge survived failed audit.');
        } catch (\RuntimeException $e) {
            $this->assertSame('audit unavailable', $e->getMessage());
        }
        $this->assertSame($b->id, $a->refresh()->merged_into_id);
        $this->assertNull($b->refresh()->merged_into_id);
    }

    public function test_sql_and_eloquent_reject_new_alias_references_but_allow_unrelated_history_updates(): void
    {
        [$a, $b, $parent, $child] = User::factory()->count(4)->create()->all();
        $link = ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $a->id]);
        $other = ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $child->id]);
        $this->merge($a, $b);
        $pdo = DB::connection()->getPdo();
        $query = $pdo->prepare('UPDATE idt_parent_links SET updated_at = updated_at WHERE id = ?');
        $query->execute([$link->id]);
        $this->assertSame($a->id, $link->refresh()->student_id);
        foreach ([
            fn () => ParentLink::factory()->create(['parent_id' => $a->id, 'student_id' => $child->id]),
            fn () => $pdo->prepare('UPDATE idt_parent_links SET student_id = ? WHERE id = ?')->execute([$a->id, $other->id]),
            fn () => $pdo->prepare('INSERT INTO sessions (id, user_id, payload, last_activity) VALUES (?, ?, ?, ?)')->execute(['alias-session', $a->id, '', 1]),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Alias reference accepted.');
            } catch (\PDOException $e) {
                $this->assertStringContainsString('account alias forbidden', $e->getMessage());
            }
        }
        DB::transaction(fn () => app(CanonicalAccountResolver::class)->assertWritable($b->id));
        $this->expectException(DomainException::class);
        DB::transaction(fn () => app(CanonicalAccountResolver::class)->assertWritable($a->id));
    }

    public function test_sql_rejects_carrier_cycles_chains_and_unmerge(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        $this->merge($a, $b);
        foreach ([[$b->id, $a->id], [$c->id, $a->id], [$c->id, $c->id], [$a->id, null]] as [$source, $target]) {
            try {
                DB::transaction(fn () => DB::connection()->getPdo()->prepare('UPDATE users SET merged_into_id = ?, merged_at = ? WHERE id = ?')->execute([$target, $target === null ? null : now()->toDateTimeString(), $source]));
                $this->fail('Invalid SQL merge accepted.');
            } catch (\PDOException) {
                $this->assertSame($b->id, $a->refresh()->merged_into_id);
                $this->assertNull($b->refresh()->merged_into_id);
            }
        }
    }

    public function test_real_journal_and_contingent_consumers_resolve_history_inside_each_tenant(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
        $a = JournalFixture::make();
        $b = JournalFixture::make();
        $marks = [];
        foreach ([$a, $b] as $f) {
            $marks[] = JournalFixture::run($f, function () use ($f): string {
                $enrollment = SchoolEnrollment::query()->where('student_id', $f['student']->id)->firstOrFail();
                EnrollmentLeave::factory()->create(['school_id' => $f['school']->id, 'enrollment_id' => $enrollment->id, 'created_by' => $f['teacher']->id, 'starts_at' => '2026-09-10', 'ended_at' => '2026-09-12']);

                AcademicDebt::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id, 'academic_year_id' => $f['year']->id, 'created_by' => $f['teacher']->id]);

                return app(MarkWriter::class)->record(JournalFixture::input($f), $f['teacher']->id)->id;
            });
        }
        $this->merge($a['student'], $b['student']);
        foreach ([$a, $b] as $i => $f) {
            JournalFixture::run($f, function () use ($a, $b, $marks, $i, $f): void {
                foreach ([$a['student']->id, $b['student']->id] as $id) {
                    $this->assertTrue(app(StudentAcademicRecordReader::class)->forStudent($id)->hasOpenAcademicDebt);
                    $this->assertSame([$marks[$i]], app(ParentDigestReader::class)->markIdsForStudent($id, $f['school']->id));
                    $this->assertSame([['start' => '2026-09-10', 'end' => '2026-09-12']], app(StudentEducationLifecycle::class)->leaves($id));
                }
            });
        }
        app(TenantContext::class)->runForSchool(School::factory()->create()->id, function () use ($a): void {
            $this->assertSame([], app(ParentDigestReader::class)->markIdsForStudent($a['student']->id, null));
            $this->assertSame([], app(StudentEducationLifecycle::class)->leaves($a['student']->id));
            $this->assertFalse(app(StudentAcademicRecordReader::class)->forStudent($a['student']->id)->hasOpenAcademicDebt);
        });
        $this->assertSame([], app(SchoolContextResolver::class)->availableSchools($a['student']->id));
        $this->assertNotContains($a['school']->id, app(SchoolContextResolver::class)->availableSchools($b['student']->id));
    }

    public function test_conflicting_pre_merge_consents_fail_closed_until_fresh_canonical_confirmation(): void
    {
        [$a, $b, $parent] = User::factory()->count(3)->create()->all();
        app(TenantContext::class)->runPlatform(function () use ($a, $b, $parent): void {
            foreach ([[$a, false], [$b, true]] as [$user, $grant]) {
                Consent::factory()->create(['parent_id' => $parent->id, 'student_id' => $user->id, 'school_id' => null, 'type' => 'media_publication', 'granted' => $grant, 'granted_at' => now()->subDay()]);
            }
        });
        $this->merge($a, $b);
        app(TenantContext::class)->runPlatform(function () use ($a, $b, $parent): void {
            $this->assertFalse(app(ConsentService::class)->isGranted($a->id, 'media_publication'));
            $this->assertFalse(app(ConsentService::class)->isGranted($b->id, 'media_publication'));
            $this->travel(1)->seconds();
            Consent::factory()->create(['parent_id' => $parent->id, 'student_id' => $b->id, 'school_id' => null, 'type' => 'media_publication', 'granted' => true]);
            $this->assertTrue(app(ConsentService::class)->isGranted($b->id, 'media_publication'));
            $this->assertFalse(app(ConsentService::class)->isGranted($a->id, 'media_publication'));
        });
    }

    public function test_alias_permissions_and_consents_are_not_inherited_by_canonical_account(): void
    {
        $a = User::factory()->create(['is_platform_admin' => true]);
        $b = User::factory()->create();
        $parent = User::factory()->create();
        app(TenantContext::class)->runPlatform(fn () => Consent::factory()->create(['parent_id' => $parent->id, 'student_id' => $a->id, 'school_id' => null, 'type' => 'media_publication']));
        $this->merge($a, $b);
        app(TenantContext::class)->runPlatform(function () use ($a, $b): void {
            foreach ([$a, $b] as $user) {
                $this->assertSame([], app(PermissionLayer::class)->apply(PermissionSet::wildcard(), $user, 'admin')->keys());
                $this->assertFalse(app(ConsentService::class)->isGranted($user->id, 'media_publication'));
                $this->assertFalse(app(AccountReader::class)->isPlatformAdministrator($user->id));
            }
        });
        $this->assertTrue($a->refresh()->is_platform_admin);
        $this->assertFalse($b->refresh()->is_platform_admin);
    }
}
