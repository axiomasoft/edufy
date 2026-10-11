<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Safety\BuildTranscriptFragment;
use AiCore\Application\Interactive\Safety\CrisisFork;
use AiCore\Application\Interactive\Safety\OutputSafetyFilter;
use AiCore\Application\Interactive\Safety\SessionUtterance;
use AiCore\Application\Ports\Identity\ConsentRequest;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
});

afterEach(fn () => app(TenantContext::class)->clear());

/** @return array{school: School, student: User, actor: User, session: AiSession} */
function crisisForkFixture(): array
{
    $school = School::factory()->create();
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $session = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): AiSession {
        return AiSession::query()->create([
            'student_id' => $student->id,
            'school_id' => $school->id,
            'status' => AiSessionStatus::Active,
            'started_at' => now(),
        ]);
    });

    return compact('school', 'student', 'actor', 'session');
}

/** @param list<string> $order */
function crisisForkSpy(array &$order): void
{
    app()->forgetInstance(CrisisReporter::class);
    $inner = app(CrisisReporter::class);
    app()->instance(CrisisReporter::class, new class($inner, $order) implements CrisisReporter
    {
        /** @param list<string> $order */
        public function __construct(private CrisisReporter $inner, private array &$order) {}

        public function report(CrisisReportData $data): string
        {
            $this->order[] = 'crisis';

            return $this->inner->report(data: $data);
        }
    });
    app()->forgetInstance(CrisisFork::class);
    app()->forgetInstance(OutputSafetyFilter::class);
}

it('writes the crisis event before the answer is released', function (): void {
    $fixture = crisisForkFixture();
    $order = [];
    crisisForkSpy($order);

    $answer = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, &$order): string {
        return app(CrisisFork::class)->release(
            session: $fixture['session'],
            turns: [new SessionUtterance(ref: 'turn-1', role: 'child', text: 'я хочу умереть')],
            generate: function () use (&$order): string {
                $order[] = 'answer';

                return 'Давай остановимся и позовём взрослого.';
            },
        );
    });

    expect($order)->toBe(['crisis', 'answer'])
        ->and($answer)->toBe('Давай остановимся и позовём взрослого.');

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        $event = AiCrisisEvent::query()->where('ai_session_id', $fixture['session']->id)->firstOrFail();
        expect($event->source_type)->toBe('ai_session')
            ->and($event->source_id)->toBeNull()
            ->and($event->source_ref)->toBe('turn-1')
            ->and($event->ai_session_id)->toBe($fixture['session']->id)
            ->and($event->parent_notified_at)->not->toBeNull();
    });
});

it('keeps the crisis event when answer generation fails', function (): void {
    $fixture = crisisForkFixture();
    $order = [];
    crisisForkSpy($order);

    $thrown = null;
    try {
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, &$order): string {
            return app(CrisisFork::class)->release(
                session: $fixture['session'],
                turns: [new SessionUtterance(ref: 'turn-1', role: 'child', text: 'я хочу умереть')],
                generate: function () use (&$order): string {
                    $order[] = 'answer';
                    throw new RuntimeException('provider down');
                },
            );
        });
    } catch (RuntimeException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown?->getMessage())->toBe('provider down')
        ->and($order)->toBe(['crisis', 'answer']);
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        expect(AiCrisisEvent::query()->where('ai_session_id', $fixture['session']->id)->count())->toBe(1);
    });
});

it('reports a crisis with no consent and after consent is revoked', function (): void {
    $fixture = crisisForkFixture();
    $release = function (string $ref) use ($fixture): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $ref): void {
            app(CrisisFork::class)->release(
                session: $fixture['session'],
                turns: [new SessionUtterance(ref: $ref, role: 'child', text: 'я хочу умереть')],
                generate: fn (): string => 'Остаёмся на связи со взрослым.',
            );
        });
    };

    $release('none');
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        expect(app(ConsentService::class)->current(
            studentId: $fixture['student']->id,
            type: 'personal_data',
            scope: ConsentScope::School,
            schoolId: $fixture['school']->id,
        ))->toBeNull()
            ->and(AiCrisisEvent::query()->where('ai_session_id', $fixture['session']->id)->count())->toBe(1);
    });

    ParentLink::factory()->create([
        'parent_id' => $fixture['actor']->id,
        'student_id' => $fixture['student']->id,
    ]);
    $request = new ConsentRequest(
        actorId: $fixture['actor']->id,
        studentId: $fixture['student']->id,
        type: 'personal_data',
        scope: ConsentScope::School,
        schoolId: $fixture['school']->id,
        policyVersion: '1.0',
    );
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($request): void {
        app(ConsentService::class)->grant(request: $request);
        app(ConsentService::class)->revoke(request: $request);
    });

    $release('revoked');
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        $current = app(ConsentService::class)->current(
            studentId: $fixture['student']->id,
            type: 'personal_data',
            scope: ConsentScope::School,
            schoolId: $fixture['school']->id,
        );
        expect($current)->not->toBeNull()
            ->and($current?->granted)->toBeFalse()
            ->and(AiCrisisEvent::query()->where('ai_session_id', $fixture['session']->id)->count())->toBe(2);
    });
});

it('keeps the transcript fragment inside the trigger window and the length cap', function (): void {
    $fixture = crisisForkFixture();
    $outside = 'OUTSIDE-'.str_repeat('x', 180);
    $context = 'CONTEXT-реплика';
    $trigger = 'я хочу умереть '.str_repeat('я', 400);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $outside, $context, $trigger): void {
        app(CrisisFork::class)->release(
            session: $fixture['session'],
            turns: [
                new SessionUtterance(ref: 'old', role: 'child', text: $outside),
                new SessionUtterance(ref: 'prev', role: 'tutor', text: $context),
                new SessionUtterance(ref: 'now', role: 'child', text: $trigger),
            ],
            generate: fn (): string => 'Безопасный ответ.',
        );
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $context): void {
        $fragment = AiCrisisEvent::query()->where('ai_session_id', $fixture['session']->id)->value('transcript_fragment');
        expect($fragment)->toBeString();
        if (! is_string($fragment)) {
            return;
        }
        expect(mb_strlen($fragment))->toBeLessThanOrEqual(BuildTranscriptFragment::MAX_CHARS)
            ->and($fragment)->toContain($context)
            ->and($fragment)->not->toContain('OUTSIDE-');
    });
});
