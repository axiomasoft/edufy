<?php

declare(strict_types=1);

use AiCore\Application\ChatTranscript\BridgeAssistantTranscript;
use AiCore\Contracts\ChatTranscript\AssistantTranscriptBridgePort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP08RuntimeWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('bridges private transcript receipt to delivery outside SQL transactions and deduplicates replays', function (): void {
    $school = aiLifecycleSchool();
    $channelRef = (string) Str::uuid7();
    $messageRef = (string) Str::uuid7();
    $actorId = (string) Str::uuid7();
    $witness = new SyntheticP08RuntimeWitnesses;
    app()->instance(AssistantTranscriptBridgePort::class, $witness);

    aiInSchool($school->id, function () use ($school, $channelRef, $messageRef, $actorId): void {
        $bridge = app(BridgeAssistantTranscript::class);

        DB::transaction(function () use ($bridge, $school, $channelRef, $messageRef, $actorId): void {
            expect(fn () => $bridge->acceptReceipt(
                schoolId: $school->id,
                channelRef: $channelRef,
                messageRef: $messageRef,
                actorId: $actorId,
                assistantRef: 'assistant.tutor',
                sourceWatermark: 1,
                idempotencyKey: 'idem-tx',
                requestHash: 'hash-tx',
                promptText: 'Hello tutor',
            ))->toThrow(DomainException::class, 'TRANSCRIPT_BRIDGE_INTAKE_REQUIRES_NO_TRANSACTION');
        });

        $accepted = $bridge->acceptReceipt(
            schoolId: $school->id,
            channelRef: $channelRef,
            messageRef: $messageRef,
            actorId: $actorId,
            assistantRef: 'assistant.tutor',
            sourceWatermark: 1,
            idempotencyKey: 'idem-100',
            requestHash: 'hash-100',
            promptText: 'Solve quadratic equation',
        );
        $replayed = $bridge->acceptReceipt(
            schoolId: $school->id,
            channelRef: $channelRef,
            messageRef: $messageRef,
            actorId: $actorId,
            assistantRef: 'assistant.tutor',
            sourceWatermark: 1,
            idempotencyKey: 'idem-100',
            requestHash: 'hash-100',
            promptText: 'Solve quadratic equation',
        );

        expect($accepted->stage)->toBe('queued')
            ->and($replayed->replayed)->toBeTrue()
            ->and($replayed->turnRef)->toBe($accepted->turnRef);

        $ready = $bridge->advanceToDelivery($school->id, $channelRef, $messageRef, $actorId, 'idem-100');
        expect($ready->stage)->toBe('ready_for_delivery')
            ->and($ready->replyText)->toContain('Solve quadratic equation');

        $delivered = $bridge->acknowledgeDelivery($school->id, $channelRef, $messageRef, 'idem-100', 'fence:idem-100');
        expect($delivered->stage)->toBe('delivered')
            ->and($delivered->metadata['delivery_fence'])->toBe('fence:idem-100');
    });
});
