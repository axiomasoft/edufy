<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Notifications\Domain\Events\CrisisInboxDelivered;

function crisisReceiptSchemaPayload(mixed $parents): array
{
    return [
        'source_event_id' => '01920000-0000-7000-8000-000000000001',
        'crisis_event_id' => '01920000-0000-7000-8000-000000000002',
        'student_id' => '01920000-0000-7000-8000-000000000003',
        'parent_recipient_ids' => $parents, 'channel' => 'inapp',
        'inbox_recorded_at' => '2026-10-16T09:00:00+00:00',
    ];
}

it('retains the exact confirmed parent identities in the native receipt', function (): void {
    $tenant = app(TenantContext::class);
    $parents = ['01920000-0000-7000-8000-000000000004', '01920000-0000-7000-8000-000000000005'];
    $event = $tenant->runFor(new TenantKey('school', '01920000-0000-7000-8000-000000000006'),
        fn () => new CrisisInboxDelivered($tenant, app(EventRegistry::class), crisisReceiptSchemaPayload($parents)));
    expect($event->jsonSerialize()['payload']['parent_recipient_ids'])->toBe($parents);
});

it('refuses missing malformed duplicated or unbounded parent proof', function (mixed $parents): void {
    $tenant = app(TenantContext::class);
    expect(fn () => $tenant->runFor(TenantKey::platform(),
        fn () => new CrisisInboxDelivered($tenant, app(EventRegistry::class), crisisReceiptSchemaPayload($parents))))
        ->toThrow(LogicException::class, 'Payload');
})->with([
    'empty' => [[]], 'scalar' => ['parent'], 'malformed' => [['bad']],
    'object' => [['parent' => '01920000-0000-7000-8000-000000000004']],
    'duplicate' => [['01920000-0000-7000-8000-000000000004', '01920000-0000-7000-8000-000000000004']],
    'nested' => [[['parent']]], 'too many' => [array_fill(0, 101, '01920000-0000-7000-8000-000000000004')],
]);
