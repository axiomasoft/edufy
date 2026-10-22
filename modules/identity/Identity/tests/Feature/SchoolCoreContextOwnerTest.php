<?php

declare(strict_types=1);

use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Identity\Application\Authorization\ExplicitSchoolContextResolver;
use Identity\Application\Authorization\SchoolContextException;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__).'/Support/IdentitySchoolCoreTransport.php';

uses(ServiceTestCase::class, IdentitySchoolCoreTransport::class);

// Real local Identity owner SQL plus the School contract double; not School-owner SQL evidence.
beforeEach(function (): void {
    OwnerRuntimeFixture::connect();
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('identity_runtime');
    User::factory()->create(['id' => IDENTITY_CORE_ACTOR]);
    $this->startSchoolCoreTransport();
});

afterEach(function (): void {
    try {
        $this->double?->stop();
    } finally {
        OwnerRuntimeFixture::restore();
    }
});

it('uses the real adapter for explicit school selection and refuses stale membership', function (): void {
    $resolver = new ExplicitSchoolContextResolver(memberships: $this->reader);
    expect($resolver->availableSchools(IDENTITY_CORE_ACTOR))->toBe([IDENTITY_CORE_SCHOOL]);
    expect(fn () => $resolver->resolve(IDENTITY_CORE_ACTOR, null))->toThrow(SchoolContextException::class)
        ->and($resolver->resolve(IDENTITY_CORE_ACTOR, IDENTITY_CORE_SCHOOL))->toBe(IDENTITY_CORE_SCHOOL);
    expect(fn () => $resolver->resolve(IDENTITY_CORE_ACTOR, IDENTITY_CORE_OTHER))->toThrow(SchoolContextException::class);
    $facts = identityCoreFacts();
    $facts['memberships'] = [];
    $facts['decision_version'] = 'v1:removed';
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    expect(fn () => $resolver->resolve(IDENTITY_CORE_ACTOR, IDENTITY_CORE_SCHOOL))->toThrow(SchoolContextException::class);
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => identityCoreFacts()]]]);
    $actor = User::query()->findOrFail(IDENTITY_CORE_ACTOR);
    $actor->forceFill(['merged_into_id' => User::factory()->create()->id, 'merged_at' => now()])->save();
    $reads = count($this->history);
    expect($resolver->availableSchools(IDENTITY_CORE_ACTOR))->toBe([])
        ->and(fn () => $resolver->resolve(IDENTITY_CORE_ACTOR, IDENTITY_CORE_SCHOOL))->toThrow(SchoolContextException::class)
        ->and($this->history)->toHaveCount($reads);
});
