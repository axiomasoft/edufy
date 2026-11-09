<?php

declare(strict_types=1);

use AiCore\Infrastructure\Unavailable\Domain\UnavailableAsyncSourceCustody;
use AiCore\Tests\Support\SyntheticP08RuntimeWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on the default UnavailableAsyncSourceCustody binding', function (): void {
    $stub = new UnavailableAsyncSourceCustody;

    foreach ([
        fn () => $stub->registerLineageBeforeEncryption('s-1', 'sess-1', 'pay-1', 'src-1', 1, 'tutor_turn', 'restricted'),
        fn () => $stub->verifyDereferenceCustody('s-1', 'sess-1', 'pay-1', 'viewer-1', 'read_turn'),
        fn () => $stub->invalidateSource('s-1', 'sess-1', 'src-1', 2, 'source_withdrawn'),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected CapabilityUnavailable from UnavailableAsyncSourceCustody.');
        } catch (CapabilityUnavailable $e) {
            expect($e->owner)->toBe('ai')
                ->and($e->reason)->toBe('async_source_custody_protocol_not_configured');
        }
    }
});

it('commits source lineage before encryption and enforces watermark fencing and tombstone closure on dereference', function (): void {
    $witness = new SyntheticP08RuntimeWitnesses;
    $schoolId = '0195f3c0-0000-7000-8000-000000000101';
    $sessionId = '0195f3c0-0000-7000-8000-000000000202';

    // Dereferencing an un-registered payload fails closed.
    $unregistered = $witness->verifyDereferenceCustody($schoolId, $sessionId, 'pay-missing', 'student-1', 'read_turn');
    expect($unregistered->allowed)->toBeFalse()
        ->and($unregistered->closed)->toBeTrue()
        ->and($unregistered->redacted)->toBeTrue();

    // Registering lineage before encryption succeeds and records committed_before_encrypt.
    $registered = $witness->registerLineageBeforeEncryption($schoolId, $sessionId, 'pay-1', 'kb:passage:1', 3, 'tutor_turn', 'confidential');
    expect($registered->allowed)->toBeTrue()
        ->and($registered->watermark)->toBe(3)
        ->and($registered->metadata['committed_before_encrypt'])->toBeTrue();

    // Active dereference before invalidation is allowed.
    $derefOk = $witness->verifyDereferenceCustody($schoolId, $sessionId, 'pay-1', 'student-1', 'read_turn');
    expect($derefOk->allowed)->toBeTrue()
        ->and($derefOk->redacted)->toBeFalse();

    // Invalidate source at watermark 3; subsequent dereference and late stale-revision encryption fail closed.
    $invalidated = $witness->invalidateSource($schoolId, $sessionId, 'kb:passage:1', 3, 'source_withdrawn');
    expect($invalidated->closed)->toBeTrue()
        ->and($invalidated->metadata['tombstoned_payloads'])->toBe(1);

    $derefAfter = $witness->verifyDereferenceCustody($schoolId, $sessionId, 'pay-1', 'student-1', 'read_turn');
    expect($derefAfter->allowed)->toBeFalse()
        ->and($derefAfter->closed)->toBeTrue()
        ->and($derefAfter->redacted)->toBeTrue()
        ->and($derefAfter->reason)->toBe('custody.source_invalidated_or_tombstoned');

    $lateStaleEncrypt = $witness->registerLineageBeforeEncryption($schoolId, $sessionId, 'pay-2', 'kb:passage:1', 3, 'tutor_turn', 'confidential');
    expect($lateStaleEncrypt->allowed)->toBeFalse()
        ->and($lateStaleEncrypt->redacted)->toBeTrue()
        ->and($lateStaleEncrypt->reason)->toBe('custody.stale_source_revision_before_encrypt');
});
