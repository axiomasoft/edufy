<?php

declare(strict_types=1);

use Clubs\Contracts\ClubLeadership;
use Identity\Contracts\StudentAgeReader;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Application\Policies\ConnectionPolicyResolver;
use Messenger\Contracts\MessengerPort;
use Messenger\Database\Seeders\MessengerPolicySeeder;
use Mockery;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

function messengerSeedPolicies(): void
{
    config(['messenger.driver' => 'fake']);

    messengerRunPlatform(function (): void {
        (new MessengerPolicySeeder)->run();
    });
}

function messengerSeedChatom(): void
{
    config(['messenger.driver' => 'chatom']);

    messengerRunPlatform(function (): void {
        (new MessengerPolicySeeder)->run();
    });
}

function messengerRunPlatform(callable $operation): mixed
{
    return app(TenantContext::class)->runPlatform(operation: $operation);
}

function messengerRunForSchool(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runForSchool(schoolId: $schoolId, operation: $operation);
}

function messengerMockStudentAge(?bool $isMinor): void
{
    app()->forgetInstance(MessengerGate::class);
    $age = Mockery::mock(StudentAgeReader::class);
    $age->shouldReceive('isMinor')->andReturn($isMinor);
    app()->instance(StudentAgeReader::class, $age);
}

function messengerMockClubLeadership(bool $canLead): void
{
    app()->forgetInstance(MessengerGate::class);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->andReturn($canLead);
    app()->instance(ClubLeadership::class, $leadership);
}

afterEach(function (): void {
    foreach ([
        StudentAgeReader::class,
        ClubLeadership::class,
        SettingsPort::class,
        MessengerGate::class,
        ConnectionPolicyResolver::class,
        MessengerPort::class,
    ] as $abstract) {
        app()->forgetInstance($abstract);
    }

    app(TenantContext::class)->clear();
});
