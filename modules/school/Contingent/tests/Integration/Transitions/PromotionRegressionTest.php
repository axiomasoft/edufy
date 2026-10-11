<?php

declare(strict_types=1);

use Contingent\Contracts\PromotionProcess;
use Contingent\Contracts\StudentAcademicRecordReader;
use Contingent\Domain\Fsm\PromotionState;
use Contingent\Domain\Models\PromotionFact;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\GiaAdmission;
use Journal\Tests\Support\ScriptedAccountHistory;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;

// C1.1: the scenario sets up through the Journal module of the same school service, so this file runs in the
// whole-app integration suite (tests/Integration), not in the Contingent-only application closure.
uses(RefreshDatabase::class);

// C1.1: identity serves no canonical_account_resolver.history_ids yet (production fails closed); script the owner.
beforeEach(fn () => ScriptedAccountHistory::current());

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

/** @param array{school: School, class: SchoolClass, student: User, actor: User} $fixture */
function promotionTestClass(array $fixture, int $year, int $grade): SchoolClass
{
    $academicYear = AcademicYear::query()->firstOrCreate(
        ['school_id' => $fixture['school']->id, 'name' => $year.'/'.($year + 1)],
        ['starts_on' => $year.'-09-01', 'ends_on' => ($year + 1).'-05-31', 'is_current' => false],
    );

    return SchoolClass::factory()->create(['school_id' => $fixture['school']->id, 'academic_year_id' => $academicYear->id, 'grade' => $grade]);
}

/** @param array{school: School, class: SchoolClass, student: User, actor: User} $fixture */
function promotionTestDebt(array $fixture, SchoolClass $class): AcademicDebt
{
    $subject = ClassSubject::factory()->create(['school_id' => $fixture['school']->id, 'class_id' => $class->id, 'group_id' => null, 'discipline_id' => Discipline::factory()]);

    return AcademicDebt::factory()->create(['school_id' => $fixture['school']->id, 'student_id' => $fixture['student']->id, 'academic_year_id' => $class->academic_year_id, 'class_subject_id' => $subject->id, 'created_by' => $fixture['actor']->id]);
}

/** @param array{school: School, class: SchoolClass, student: User, actor: User} $fixture
 * @return array{StudentEnrollment, AcademicDebt, SchoolClass}
 */
function promotionTestConditional(array $fixture, string $sourceId): array
{
    $next = promotionTestClass($fixture, 2027, $fixture['class']->grade + 1);
    $debt = promotionTestDebt($fixture, $fixture['class']);
    app(PromotionProcess::class)->fire(edge: 'promotion.promote_conditionally', classEnrollmentId: $sourceId, payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01', 'next_class_id' => $next->id], edge: 'promotion.promote_conditionally', subjectId: null), actorId: $fixture['actor']->id);

    return [StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->firstOrFail(), $debt, $next];
}

/** @return list<int> */
function promotionTestEffects(): array
{
    return [PromotionFact::query()->count(), DomainEventOutbox::query()->count(), AuditLog::query()->count(), StudentEnrollment::query()->count()];
}

/**
 * C1.1: effects of another school's tenant carriers. carrier_outbox has no school_id column yet (wave-C proposal), so
 * its count is shared across schools and is compared only inside the acting school.
 */
function promotionTenantEffects(): array
{
    $effects = promotionTestEffects();
    unset($effects[1]);

    return array_values($effects);
}

it('preserves the source membership and debt year and denies premature or wrong-year clearance', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        [$conditional, $debt, $next] = promotionTestConditional($f, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $basis = app(PromotionState::class)->basis($conditional->attributesToArray());
        expect($basis?->from_enrollment_id)->toBe($active->classEnrollmentId)
            ->and($basis?->academic_year_id)->toBe($f['class']->academic_year_id)
            ->and($debt->refresh()->status->value)->toBe('open')
            ->and(app(StudentAcademicRecordReader::class)->allAcademicDebtsLiquidated($f['student']->id, $next->academic_year_id))->toBeFalse();
        $newDebt = promotionTestDebt($f, $next);
        $newDebt->update(['status' => 'liquidated', 'resolved_on' => '2027-06-05']);
        $before = promotionTestEffects();
        foreach (['promotion.clear_debt', 'promotion.reroute_after_debt', 'promotion.retain_after_debt'] as $edge) {
            expect(fn () => app(PromotionProcess::class)->fire($edge, $conditional->id, [], $f['actor']->id))->toThrow(LogicException::class);
        }
        expect(app(PromotionState::class)->read($conditional->attributesToArray()))->toBe('promoted_conditionally')
            ->and(promotionTestEffects())->toBe($before);
    });
});

it('opens only the matching resolution edge and preserves history without duplicate effects', function (string $resolution, string $allowed, string $state): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $resolution, $allowed, $state): void {
        [$conditional, $debt, $next] = promotionTestConditional($f, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $original = $conditional->getAttributes();
        $newDebt = promotionTestDebt($f, $next); // New-year debt cannot block resolution of the original basis.
        $debt->update($resolution === 'liquidated'
            ? ['status' => 'liquidated', 'resolved_on' => '2027-06-05']
            : ['status' => 'expired', 'resolution' => $resolution, 'resolved_on' => '2027-06-05']);
        $retained = promotionTestClass($f, 2027, 7);
        $payload = EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-10', 'retained_class_id' => $retained->id]);
        foreach (array_diff(['promotion.clear_debt', 'promotion.reroute_after_debt', 'promotion.retain_after_debt'], [$allowed]) as $edge) {
            $before = promotionTestEffects();
            expect(fn () => app(PromotionProcess::class)->fire($edge, $conditional->id, $payload, $f['actor']->id))->toThrow(LogicException::class)
                ->and(promotionTestEffects())->toBe($before);
        }
        app(PromotionProcess::class)->fire($allowed, $conditional->id, $payload, $f['actor']->id);
        $fresh = $conditional->refresh();
        $current = StudentEnrollment::query()->where('student_id', $f['student']->id)->where('is_active', true)->firstOrFail();
        expect($fresh->conditional_promotion)->toBeTrue()
            ->and(app(PromotionState::class)->read($current->attributesToArray()))->toBe($state)
            ->and($newDebt->refresh()->status->value)->toBe('open')
            ->and(PromotionFact::query()->where('from_enrollment_id', $conditional->id)->where('stage', 'debt_resolution')->count())->toBe(1);
        if ($allowed === 'promotion.retain_after_debt') {
            expect($fresh->left_reason?->value)->toBe('debt_not_liquidated')->and($current->class_id)->toBe($retained->id)->and($current->conditional_promotion)->toBeFalse();
        } else {
            expect($fresh->getAttributes())->toBe($original);
        }
        $before = promotionTestEffects();
        expect(fn () => app(PromotionProcess::class)->fire($allowed, $conditional->id, $payload, $f['actor']->id))->toThrow(LogicException::class)
            ->and(promotionTestEffects())->toBe($before);
    });
})->with([
    ['liquidated', 'promotion.clear_debt', 'promoted'],
    ['adapted_program', 'promotion.reroute_after_debt', 'promoted'],
    ['individual_plan', 'promotion.reroute_after_debt', 'promoted'],
    ['repeat_year', 'promotion.retain_after_debt', 'enrolled_current_year'],
]);

it('makes the next annual cycle available after debt resolution', function (string $edge, string $resolution): void {
    $f = enrollmentFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), fn () => $f['class']->update(['grade' => 8]));
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $edge, $resolution): void {
        [$conditional, $debt, $next] = promotionTestConditional($f, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $debt->update($resolution === 'liquidated' ? ['status' => 'liquidated', 'resolved_on' => '2027-06-05'] : ['status' => 'expired', 'resolution' => $resolution, 'resolved_on' => '2027-06-05']);
        app(PromotionProcess::class)->fire($resolution === 'liquidated' ? 'promotion.clear_debt' : 'promotion.reroute_after_debt', $conditional->id, [], $f['actor']->id);
        $payload = EnrollmentOrderFixture::payload(['transitioned_at' => '2028-06-01']);
        if ($edge === 'promotion.promote') {
            $payload['next_class_id'] = promotionTestClass($f, 2028, 10)->id;
        } else {
            GiaAdmission::factory()->admitted()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'academic_year_id' => $next->academic_year_id, 'level' => 'basic_general']);
        }
        app(PromotionProcess::class)->fire($edge, $conditional->id, $payload, $f['actor']->id);
        expect($conditional->refresh()->is_active)->toBeFalse()->and($conditional->refresh()->conditional_promotion)->toBeTrue();
        $before = promotionTestEffects();
        expect(fn () => app(PromotionProcess::class)->fire($edge, $conditional->id, $payload, $f['actor']->id))->toThrow(LogicException::class)->and(promotionTestEffects())->toBe($before);
    });
})->with(['promotion.promote', 'promotion.graduate'])->with(['liquidated', 'individual_plan']);

it('rejects an invalid annual target without closing the source', function (string $edge, string $invalid): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    $other = enrollmentFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $edge, $invalid, $other): void {
        $grade = $edge === 'promotion.retain' ? 7 : 8;
        $target = promotionTestClass($f, 2027, $grade);
        SchoolClass::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $target->academic_year_id, 'grade' => 11]);
        if ($edge === 'promotion.promote_conditionally') {
            promotionTestDebt($f, $f['class']);
        }
        $targetId = match ($invalid) {
            'same_class' => $f['class']->id,
            'school' => $other['class']->id,
            'same_year' => promotionTestClass($f, 2026, $grade)->id,
            'past_year' => promotionTestClass($f, 2025, $grade)->id,
            'skipped_year' => promotionTestClass($f, 2028, $grade)->id,
            default => $target->id,
        };
        if ($invalid === 'grade') {
            $target->update(['grade' => $grade + 2]);
        }
        if ($invalid === 'inactive') {
            $target->update(['is_active' => false]);
        }
        $before = promotionTestEffects();
        expect(fn () => app(PromotionProcess::class)->fire($edge, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), ['transitioned_at' => '2027-06-01', 'next_class_id' => $targetId], $f['actor']->id))->toThrow(LogicException::class)
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeTrue()
            ->and(promotionTestEffects())->toBe($before);
    });
})->with(['promotion.promote', 'promotion.retain', 'promotion.promote_conditionally'])->with(['same_class', 'same_year', 'past_year', 'skipped_year', 'grade', 'inactive', 'school']);

it('retains annually in the same grade of the next year', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        $target = promotionTestClass($f, 2027, 7);
        app(PromotionProcess::class)->fire('promotion.retain', $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01', 'next_class_id' => $target->id], edge: 'promotion.retain', subjectId: $active->classEnrollmentId), $f['actor']->id);
        expect(StudentEnrollment::query()->where('is_active', true)->sole()->class_id)->toBe($target->id)
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->left_reason?->value)->toBe('year_end');
    });
});

it('rejects a debt retention target in a different year or grade', function (int $year, int $grade): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $year, $grade): void {
        [$conditional, $debt] = promotionTestConditional($f, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $debt->update(['status' => 'expired', 'resolution' => 'repeat_year', 'resolved_on' => '2027-06-05']);
        $target = promotionTestClass($f, $year, $grade);
        $before = promotionTestEffects();
        expect(fn () => app(PromotionProcess::class)->fire('promotion.retain_after_debt', $conditional->id, EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-10', 'retained_class_id' => $target->id], edge: 'promotion.retain_after_debt', subjectId: $conditional->id), $f['actor']->id))->toThrow(LogicException::class)
            ->and($conditional->refresh()->is_active)->toBeTrue()->and(promotionTestEffects())->toBe($before);
    });
})->with([[2026, 7], [2028, 7], [2027, 8], [2027, 6]]);

it('rolls back promotion memberships facts audit and outbox on publication failure', function (string $edge): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $edge): void {
        $source = StudentEnrollment::query()->findOrFail($active->classEnrollmentId);
        $target = promotionTestClass($f, 2027, 8);
        if ($edge !== 'promotion.promote_conditionally') {
            [$source, $debt] = promotionTestConditional($f, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
            $debt->update($edge === 'promotion.clear_debt' ? ['status' => 'liquidated', 'resolved_on' => '2027-06-05'] : ['status' => 'expired', 'resolution' => $edge === 'promotion.reroute_after_debt' ? 'individual_plan' : 'repeat_year', 'resolved_on' => '2027-06-05']);
            $target = promotionTestClass($f, 2027, 7);
        } else {
            promotionTestDebt($f, $f['class']);
        }
        $payload = EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-10', 'next_class_id' => $target->id, 'retained_class_id' => $target->id]);
        $before = promotionTestEffects();
        $original = $source->getAttributes();
        DB::connection()->beforeExecuting(function (string $sql): void {
            if (str_starts_with($sql, 'insert into "carrier_outbox"')) {
                throw new RuntimeException('publication failed');
            }
        });
        expect(fn () => app(PromotionProcess::class)->fire($edge, $source->id, $payload, $f['actor']->id))->toThrow(RuntimeException::class, 'publication failed')
            ->and($source->refresh()->getAttributes())->toBe($original)->and(promotionTestEffects())->toBe($before);
    });
})->with(['promotion.promote_conditionally', 'promotion.clear_debt', 'promotion.reroute_after_debt', 'promotion.retain_after_debt']);

it('does not accept a lying promotion action as a reached state', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        $machines = app(StateMachinePort::class);
        $state = app(PromotionState::class);
        $machines->register('promotion_no_effect', StudentEnrollment::class, [new NamedTransition(name: 'promotion.promote', from: ['enrolled_current_year'], to: 'promoted', guard: fn () => true, policy: fn () => true, action: fn () => 'promoted')], new NamedStateCarrier(fields: ['is_active'], read: $state->read(...), verify: fn ($result, $snapshot, $target) => $state->verify($snapshot, $target)));
        $before = promotionTestEffects();
        expect(fn () => $machines->fire('promotion.promote', 'promotion_no_effect', $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), $f['actor']->id))->toThrow(LogicException::class, 'Owner Action did not reach')
            ->and(promotionTestEffects())->toBe($before);
    });
});

it('keeps debts facts and class memberships isolated between schools of the same student', function (): void {
    $a = enrollmentFixture();
    $aActive = activateEnrollmentFixture($a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);
    $bActive = activateEnrollmentFixture($b, enrolledAt: '2026-09-01');
    $bBefore = app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($b, $bActive): array {
        [$conditional, $debt] = promotionTestConditional($b, $bActive->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $debt->update(['status' => 'liquidated', 'resolved_on' => '2027-06-05']);

        return [StudentEnrollment::query()->get()->toArray(), SchoolEnrollment::query()->get()->toArray(), PromotionFact::query()->get()->toArray(), AcademicDebt::query()->get()->toArray(), promotionTenantEffects()];
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $aActive, $b): void {
        [$conditional, $debt] = promotionTestConditional($a, $aActive->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $before = promotionTestEffects();
        expect(fn () => app(PromotionProcess::class)->fire('promotion.clear_debt', $conditional->id, [], $a['actor']->id))->toThrow(LogicException::class)
            ->and(promotionTestEffects())->toBe($before);
        $debt->update(['status' => 'liquidated', 'resolved_on' => '2027-06-05']);
        expect(fn () => app(PromotionProcess::class)->fire('promotion.clear_debt', $conditional->id, [], $b['actor']->id))->toThrow(LogicException::class);
        app(PromotionProcess::class)->fire('promotion.clear_debt', $conditional->id, [], $a['actor']->id);
        expect(app(PromotionState::class)->read($conditional->refresh()->attributesToArray()))->toBe('promoted');
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($bBefore): void {
        expect([StudentEnrollment::query()->get()->toArray(), SchoolEnrollment::query()->get()->toArray(), PromotionFact::query()->get()->toArray(), AcademicDebt::query()->get()->toArray(), promotionTenantEffects()])->toBe($bBefore);
    });
});

it('requires all original debts to be liquidated and never resolves an expired debt without a decision', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        [$conditional, $first] = promotionTestConditional($f, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $second = promotionTestDebt($f, $f['class']);
        $first->update(['status' => 'liquidated', 'resolved_on' => '2027-06-05']);
        expect(fn () => app(PromotionProcess::class)->fire('promotion.clear_debt', $conditional->id, [], $f['actor']->id))->toThrow(LogicException::class);
        expect(fn () => DB::transaction(fn () => $second->update(['status' => 'expired', 'resolved_on' => '2027-06-05'])))->toThrow(QueryException::class);
        $second->refresh();
        foreach (['promotion.clear_debt', 'promotion.reroute_after_debt', 'promotion.retain_after_debt'] as $edge) {
            expect(fn () => app(PromotionProcess::class)->fire($edge, $conditional->id, [], $f['actor']->id))->toThrow(LogicException::class);
        }
        expect(PromotionFact::query()->where('stage', 'debt_resolution')->count())->toBe(0);
    });
});

it('rejects foreign and inactive current-year debt retention classes', function (string $invalid): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    $b = enrollmentFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $b, $invalid): void {
        [$conditional, $debt] = promotionTestConditional($f, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $debt->update(['status' => 'expired', 'resolution' => 'repeat_year', 'resolved_on' => '2027-06-05']);
        $target = promotionTestClass($f, 2027, 7);
        $target->update(['is_active' => false]);
        $before = promotionTestEffects();
        expect(fn () => app(PromotionProcess::class)->fire('promotion.retain_after_debt', $conditional->id, EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-10', 'retained_class_id' => $invalid === 'school' ? $b['class']->id : $target->id], edge: 'promotion.retain_after_debt', subjectId: $conditional->id), $f['actor']->id))->toThrow(LogicException::class)
            ->and(promotionTestEffects())->toBe($before)->and($conditional->refresh()->is_active)->toBeTrue();
    });
})->with(['school', 'inactive']);

it('does not invent a debt basis for an old conditional flag without a source fact', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        EnrollmentFixture::run(fn () => StudentEnrollment::query()->whereKey($active->classEnrollmentId)->update(['conditional_promotion' => true]));
        $row = StudentEnrollment::query()->findOrFail($active->classEnrollmentId);
        expect(app(PromotionState::class)->read($row->attributesToArray()))->toBe('missing_promotion_basis');
        expect(fn () => app(PromotionProcess::class)->fire('promotion.clear_debt', $row->id, [], $f['actor']->id))->toThrow(LogicException::class);
    });
});

it('rejects ambiguous next-year calendars and facts contradicting the source debt', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        $target = promotionTestClass($f, 2027, 8);
        $ambiguous = AcademicYear::factory()->create(['school_id' => $f['school']->id, 'name' => 'duplicate-calendar', 'starts_on' => '2027-09-01', 'ends_on' => '2028-05-31']);
        expect(fn () => app(PromotionProcess::class)->fire('promotion.promote', $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01', 'next_class_id' => $target->id], edge: 'promotion.promote', subjectId: $active->classEnrollmentId), $f['actor']->id))->toThrow(LogicException::class);
        $ambiguous->delete();
        [$conditional, $debt] = promotionTestConditional($f, $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'));
        $debt->update(['status' => 'liquidated', 'resolved_on' => '2027-06-05']);
        app(PromotionProcess::class)->fire('promotion.clear_debt', $conditional->id, [], $f['actor']->id);
        $debt->update(['status' => 'open', 'resolved_on' => null]);
        expect(app(PromotionState::class)->read($conditional->refresh()->attributesToArray()))->toBe('promoted_conditionally');
        $third = promotionTestClass($f, 2028, 9);
        expect(fn () => app(PromotionProcess::class)->fire('promotion.promote', $conditional->id, EnrollmentOrderFixture::payload(['transitioned_at' => '2028-06-01', 'next_class_id' => $third->id], edge: 'promotion.promote', subjectId: $conditional->id), $f['actor']->id))->toThrow(LogicException::class);
    });
});
