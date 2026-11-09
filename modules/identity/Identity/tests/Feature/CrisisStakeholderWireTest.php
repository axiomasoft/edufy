<?php

declare(strict_types=1);

use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Str;

uses(ServiceTestCase::class);

const IDENTITY_CRISIS_BEARER = 'identity-crisis-stakeholder-test-secret-01';

beforeEach(function (): void {
    config()->set('identity.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', IDENTITY_CRISIS_BEARER), 'testing' => true,
        'operations' => ['identity.crisis_stakeholder_reader.recipient_user_ids']]]);
    app()->forgetInstance(WireKernel::class);
});

it('does not expose crisis recipients through the removed Identity relay', function (string $input): void {
    $school = (string) Str::uuid7();
    $student = $input === 'invalid student' ? 'invalid' : (string) Str::uuid7();
    $roles = $input === 'invalid role' ? [123] : ['legal_representative', 'director'];
    $response = $this->withToken(IDENTITY_CRISIS_BEARER)->postJson('/internal/v1/crisis-stakeholder-reader/recipient-user-ids', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $input === 'platform' ? 'platform' : 'school',
            'owner' => $input === 'foreign owner' ? 'school' : 'identity',
            'id' => $input === 'platform' ? null : $school, 'purpose' => 'crisis_stakeholders.read'],
        'reason' => null, 'payload' => ['student_id' => $student, 'roles' => $roles],
    ]);
    // Retired routes reject every payload before reaching the wire kernel.
    expect($response->status())->toBe(404)
        ->and($response->json('data'))->toBeNull();
})->with(['school', 'platform', 'foreign owner', 'invalid student', 'invalid role']);

it('keeps the removed crisis relay closed to a caller without its operation grant', function (): void {
    config()->set('identity.wire.credentials.0.operations', []);
    $response = $this->withToken(IDENTITY_CRISIS_BEARER)->postJson('/internal/v1/crisis-stakeholder-reader/recipient-user-ids', []);
    expect($response->status())->toBe(404)->and($response->json('data'))->toBeNull();
});

it('has no crisis reader port client or handler in Identity', function (): void {
    expect(interface_exists('Identity\\Application\\Ports\\School\\CrisisStakeholderReader'))->toBeFalse()
        ->and(interface_exists('Identity\\Contracts\\CrisisStakeholderReader'))->toBeFalse()
        ->and(class_exists('Identity\\Infrastructure\\Clients\\School\\HttpCrisisStakeholderReader'))->toBeFalse()
        ->and(class_exists('Identity\\Infrastructure\\Unavailable\\SchoolCrisisStakeholderReader'))->toBeFalse()
        ->and(class_exists('Identity\\Presentation\\Internal\\CrisisStakeholderHandlers'))->toBeFalse();
});
