<?php

declare(strict_types=1);

use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Platform\Domain\Models\AuditLog;
use Platform\Tests\Feature\Fixtures\SchoolRecord;

beforeEach(function (): void {
    Schema::create('fixture_school_records', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->uuid('school_id');
        $table->string('status')->default('draft');
        $table->timestampsTz();
    });
    $this->school = (string) Str::uuid();
});
it('runs creation Guard then Policy then Action then audit without a pre existing subject', function (): void {
    $order = [];
    $machine = app(StateMachinePort::class);
    $machine->registerCreation(subjectType: 'creation_fixture', edge: 'fixture.create', transitionFactory: function () use (&$order): NamedCreationTransition {
        return new NamedCreationTransition(name: 'fixture.create', from: 'approved', to: 'created',
            guard: function (array $payload) use (&$order): bool {
                $order[] = 'guard';

                return SchoolRecord::query()->count() === 0;
            },
            policy: function (?string $actor, array $payload) use (&$order): bool {
                $order[] = 'policy';

                return true;
            },
            action: function (array $payload, ?string $actor) use (&$order): string {
                $order[] = 'action';

                return SchoolRecord::query()->create(['school_id' => $this->school])->id;
            });
    });
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($machine, &$order): void {
        $id = $machine->create(edge: 'fixture.create', subjectType: 'creation_fixture', payload: []);
        expect($order)->toBe(['guard', 'policy', 'action'])->and(SchoolRecord::query()->whereKey($id)->exists())->toBeTrue()
            ->and(AuditLog::query()->firstOrFail()->payload)->toEqual(['from' => 'approved', 'to' => 'created']);
    });
});
it('does not execute Action after a failed creation Guard or Policy', function (bool $guard, bool $policy): void {
    $machine = app(StateMachinePort::class);
    $machine->registerCreation(subjectType: 'creation_fixture', edge: 'fixture.create', transitionFactory: fn () => new NamedCreationTransition(name: 'fixture.create', from: 'approved', to: 'created', guard: fn () => $guard, policy: fn () => $policy, action: function (): string {
        test()->fail('Action called');
    }));
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($machine): void {
        expect(fn () => $machine->create(edge: 'fixture.create', subjectType: 'creation_fixture', payload: []))->toThrow(LogicException::class);
        expect(SchoolRecord::query()->count())->toBe(0)->and(AuditLog::query()->count())->toBe(0);
    });
})->with([[false, true], [true, false]]);
it('rolls back a created subject when Action fails or returns an invalid identity', function (bool $throws): void {
    $machine = app(StateMachinePort::class);
    $machine->registerCreation(subjectType: 'creation_fixture', edge: 'fixture.create', transitionFactory: fn () => new NamedCreationTransition(name: 'fixture.create', from: 'approved', to: 'created', guard: fn () => true, policy: fn () => true, action: function () use ($throws): string {
        SchoolRecord::query()->create(['school_id' => $this->school]);
        if ($throws) {
            throw new LogicException('Action failure');
        }

        return 'invalid';
    }));
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($machine): void {
        expect(fn () => $machine->create(edge: 'fixture.create', subjectType: 'creation_fixture', payload: []))->toThrow(LogicException::class);
        expect(SchoolRecord::query()->count())->toBe(0)->and(AuditLog::query()->count())->toBe(0);
    });
})->with([true, false]);
it('resolves fresh creation dependencies across scoped workers instead of capturing a tenant at boot', function (): void {
    $machine = app(StateMachinePort::class);
    $machine->registerCreation(subjectType: 'creation_fixture', edge: 'fixture.create', transitionFactory: function (): NamedCreationTransition {
        $tenant = app(TenantContext::class);

        return new NamedCreationTransition(name: 'fixture.create', from: 'approved', to: 'created', guard: fn () => true, policy: fn () => true, action: fn () => SchoolRecord::query()->create(['school_id' => $tenant->key()->storedId()])->id);
    });
    $schools = [$this->school, (string) Str::uuid()];
    foreach ($schools as $school) {
        app()->forgetScopedInstances();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(StateMachinePort::class)->create(edge: 'fixture.create', subjectType: 'creation_fixture', payload: []));
    }
    foreach ($schools as $school) {
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => expect(SchoolRecord::query()->count())->toBe(1));
    }
    expect(fn () => app(StateMachinePort::class)->create(edge: 'fixture.create', subjectType: 'creation_fixture', payload: []))->toThrow(LogicException::class);
});
