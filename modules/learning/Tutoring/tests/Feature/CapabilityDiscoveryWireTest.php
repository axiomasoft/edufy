<?php

declare(strict_types=1);

use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireConfigurationError;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tutoring\Application\Capabilities\LearningCapabilities;

/** C3.2: learning skeleton — discovery over the wire, honest not_implemented, fake production denial. */
const LEARNING_BEARER = 'learning-discovery-bearer-000000001';

function learningWireKernel(bool $testing): void
{
    config()->set('learning.wire.credentials', [['caller' => 'platform', 'sha256' => hash('sha256', LEARNING_BEARER), 'testing' => $testing,
        'operations' => ['learning.capabilities.discover']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
}

function learningDiscover(): TestResponse
{
    return test()->withToken(LEARNING_BEARER)->postJson('/internal/v1/capabilities/discover', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => 'platform', 'owner' => 'learning', 'id' => null, 'purpose' => 'capabilities.discover'],
        'reason' => null, 'payload' => new stdClass, 'expected_revision' => null,
    ]);
}

it('discovers the skeleton capabilities: only discovery available, every product operation not_implemented', function (): void {
    learningWireKernel(testing: true);
    $first = learningDiscover();
    expect($first->status())->toBe(200, (string) $first->getContent());
    $list = collect($first->json('data.result.capabilities'));
    expect($list->firstWhere('operation', 'learning.capabilities.discover')['status'])->toBe('available')
        ->and($list->where('status', 'not_implemented')->pluck('operation')->all())->toBe(LearningCapabilities::NOT_IMPLEMENTED)
        ->and(learningDiscover()->json('data.result'))->toBe($first->json('data.result'));
});

it('denies a testing credential when the service runs as production', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    learningWireKernel(testing: true);
    expect(fn () => app(WireKernel::class))->toThrow(WireConfigurationError::class);
    $denied = learningDiscover();
    expect($denied->status())->not->toBe(200)->and($denied->json('data.result'))->toBeNull();
});
