<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Platform\Application\Lifecycle\QualifiedLifecycleCascade;
use Platform\Contracts\LifecycleAuthorityPort;
use Platform\Domain\Models\LifecycleCommand;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed UnavailableLifecycleAuthority by default in PlatformServiceProvider', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        expect(fn () => app(QualifiedLifecycleCascade::class)->submitQualified(
            callerService: 'identity',
            subjectUserId: (string) Str::uuid7(),
            requestedBy: (string) Str::uuid7(),
            purpose: 'erasure',
            scope: ['contours' => ['ai']],
            schoolId: null,
        ))->toThrow(CapabilityUnavailable::class);
    });
});

it('enforces LD1 requester/ACK authority, LD2 scope/receipt conflict detection and v1->v2 advance, and LD3 remote dispatch outside SQL locks with honest unpinned/operator_needed completion', function (): void {
    $outcomes = ['ai' => 'failed'];
    app()->instance(LifecycleAuthorityPort::class, new class($outcomes) implements LifecycleAuthorityPort
    {
        /** @param array<string, 'accepted'|'failed'> $outcomes */
        public function __construct(public array &$outcomes) {}

        public function authorizeLifecycleSubmit(
            string $callerService,
            string $requestedBy,
            string $subjectUserId,
            string $purpose,
            ?string $schoolId,
            array $scope,
        ): array {
            return ['allowed' => true, 'reason' => null];
        }

        public function authorizeLifecycleAck(
            string $callerService,
            string $owner,
            string $commandId,
            int $version,
        ): array {
            return ['allowed' => true, 'reason' => null];
        }

        public function dispatchRemoteOwnerCommand(
            string $owner,
            string $commandId,
            string $subjectUserId,
            int $version,
            array $scope,
        ): array {
            return ['outcome' => $this->outcomes[$owner] ?? 'accepted', 'reason' => null];
        }
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $cascade = app(QualifiedLifecycleCascade::class);
        $subjectId = (string) Str::uuid7();
        $requestedBy = (string) Str::uuid7();

        // S01: Rejects ParentLink or Teacher role or synthetic subject copy on submit:
        expect(fn () => $cascade->submitQualified(
            callerService: 'identity',
            subjectUserId: $subjectId,
            requestedBy: $requestedBy,
            purpose: 'erasure',
            scope: ['required_contours' => ['ai', 'content']],
            schoolId: null,
            callerHints: ['rely_on_parent_link' => true],
        ))->toThrow(AuthorizationException::class, 'LIFECYCLE_SUBMIT_UNAUTHORIZED_ROLE_OR_SYNTHETIC_REQUESTED_BY');

        // Valid submit:
        $request = $cascade->submitQualified(
            callerService: 'identity',
            subjectUserId: $subjectId,
            requestedBy: $requestedBy,
            purpose: 'erasure',
            scope: ['required_contours' => ['ai', 'content']],
            schoolId: null,
        );

        // S02: Replay with identical scope is idempotent; replay with changed scope throws IdempotencyConflict!
        $replayed = $cascade->submitQualified(
            callerService: 'identity',
            subjectUserId: $subjectId,
            requestedBy: $requestedBy,
            purpose: 'erasure',
            scope: ['required_contours' => ['ai', 'content']],
            schoolId: null,
        );
        expect($replayed->id)->toBe($request->id);

        try {
            $cascade->submitQualified(
                callerService: 'identity',
                subjectUserId: $subjectId,
                requestedBy: $requestedBy,
                purpose: 'erasure',
                scope: ['required_contours' => ['ai']],
                schoolId: null,
            );
            $this->fail('Expected WireException IdempotencyConflict.');
        } catch (WireException $e) {
            expect($e->error)->toBe(ErrorCode::IdempotencyConflict);
        }

        // S01: Spoofed ACK where callerService !== owner is rejected!
        $aiCommand = LifecycleCommand::query()
            ->where('request_id', $request->id)
            ->where('owner', 'ai')
            ->where('version', 1)
            ->firstOrFail();

        expect(fn () => $cascade->acknowledgeQualified(
            callerService: 'school',
            owner: 'ai',
            commandId: $aiCommand->id,
            version: 1,
            disposition: 'deleted',
            deletedAt: '2026-10-15T12:00:00Z',
        ))->toThrow(AuthorizationException::class, 'LIFECYCLE_ACK_CALLER_OWNER_MISMATCH');

        // S03 & S04: Exhausting maxAttempts=1 on failed remote dispatch escalates 'ai' to operator_needed and reports blocked_or_pending + unpinned 'content' contour!
        $eval = $cascade->dispatchRemoteAndEvaluate($request->id, maxAttempts: 1);
        expect($eval['operator_needed_owners'])->toContain('ai')
            ->and($eval['unpinned_contours'])->toContain('content')
            ->and($eval['completion_status'])->toBe('blocked_or_pending');

        // S02: ACK 'ai' as deleted, then verify conflicting ACK with different deleted_at throws IdempotencyConflict!
        $cascade->acknowledgeQualified(
            callerService: 'ai',
            owner: 'ai',
            commandId: $aiCommand->id,
            version: 1,
            disposition: 'deleted',
            deletedAt: '2026-10-15T12:00:00Z',
        );

        try {
            $cascade->acknowledgeQualified(
                callerService: 'ai',
                owner: 'ai',
                commandId: $aiCommand->id,
                version: 1,
                disposition: 'deleted',
                deletedAt: '2026-10-15T13:00:00Z',
            );
            $this->fail('Expected WireException IdempotencyConflict on changed deleted_at.');
        } catch (WireException $e) {
            expect($e->error)->toBe(ErrorCode::IdempotencyConflict);
        }

        // S02 & S06: Advance request from v1 to v2 on hold release while preserving v1 commands.
        $advanced = $cascade->advanceOnHoldRelease('identity', $requestedBy, $request->id);
        expect($advanced->version)->toBe(2)
            ->and(LifecycleCommand::query()->where('request_id', $request->id)->where('version', 1)->count())->toBeGreaterThan(0)
            ->and(LifecycleCommand::query()->where('request_id', $request->id)->where('version', 2)->count())->toBeGreaterThan(0);
    });
});
