<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Run\ResolveSubjectScope;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->school = SchoolRef::create()->id;
    $this->student = UserRef::create()->id;
    $this->session = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiSession::query()->create([
        'student_id' => $this->student, 'school_id' => $this->school, 'status' => AiSessionStatus::Active, 'started_at' => now(),
    ]));
});

afterEach(fn () => app(TenantContext::class)->clear());

function sessionScopeRequest(?string $school = null, ?string $subject = null, ?string $student = null, ?string $external = null): AgentRunRequest
{
    return new AgentRunRequest(agentCode: 'tutor', schoolId: $school ?? test()->school, input: [],
        subjectType: 'ai_session', subjectId: $subject ?? test()->session->id, studentId: $student, externalSessionId: $external);
}

it('resolves the owned session and derives its actual student when the caller omits it', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $scope = app(ResolveSubjectScope::class)->resolve(sessionScopeRequest(external: $this->session->id), app(AgentRegistry::class)->get('tutor'));
        expect($scope->schoolId)->toBe($this->school)->and($scope->studentId)->toBe($this->student)
            ->and($scope->subjectId)->toBe($this->session->id)->and($scope->subjectType)->toBe('ai_session');
    });
});

it('refuses absent sessions another student and an unrelated external session correlation', function (string $invalid): void {
    $request = match ($invalid) {
        'missing' => sessionScopeRequest(subject: (string) Str::uuid7()),
        'student' => sessionScopeRequest(student: UserRef::create()->id),
        'external' => sessionScopeRequest(external: (string) Str::uuid7()),
    };
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($request): void {
        expect(fn () => app(ResolveSubjectScope::class)->resolve($request, app(AgentRegistry::class)->get('tutor')))->toThrow(ValidationException::class);
    });
})->with(['missing', 'student', 'external']);

it('refuses both a false requested school and a session hidden by the actual tenant', function (): void {
    $other = SchoolRef::create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($other): void {
        expect(fn () => app(ResolveSubjectScope::class)->resolve(sessionScopeRequest(school: $other), app(AgentRegistry::class)->get('tutor')))->toThrow(ValidationException::class);
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $other), function () use ($other): void {
        expect(fn () => app(ResolveSubjectScope::class)->resolve(sessionScopeRequest(school: $other), app(AgentRegistry::class)->get('tutor')))->toThrow(ValidationException::class);
    });
});

it('rejects a mismatched native session through real run admission before reserving money or creating work', function (): void {
    $entitlements = Mockery::mock(EntitlementPort::class);
    $entitlements->shouldReceive('isAgentEnabled')->once()->with($this->school, 'tutor')->andReturnTrue();
    app()->instance(EntitlementPort::class, $entitlements);
    $commerce = Mockery::mock(CommerceReservations::class);
    $commerce->shouldNotReceive('reserve');
    app()->instance(CommerceReservations::class, $commerce);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        expect(fn () => app(StartAgentRun::class)->run(sessionScopeRequest(student: UserRef::create()->id)))->toThrow(ValidationException::class)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count())->toBe(0)
            ->and(AiTask::query()->count())->toBe(0);
    });
});
