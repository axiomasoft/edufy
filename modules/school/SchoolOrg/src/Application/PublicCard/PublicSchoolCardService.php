<?php

declare(strict_types=1);

namespace SchoolOrg\Application\PublicCard;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Normalizer;
use SchoolOrg\Contracts\PublicCardAuthorityPort;
use SchoolOrg\Domain\Models\PublicSchoolCardCommand;
use SchoolOrg\Domain\Models\PublicSchoolCardJournal;
use SchoolOrg\Domain\Models\PublicSchoolCardRecord;
use SchoolOrg\Domain\Models\School;

final readonly class PublicSchoolCardService
{
    public const int MAX_REVISION = 9007199254740991;

    public const int MAX_TTL_SECONDS = 300;

    public const int MAX_SNAPSHOT_LIMIT = 100;

    public function __construct(
        private TenantContext $tenant,
        private PublicCardAuthorityPort $authority,
    ) {}

    /**
     * Publishes or replaces the approved public school card (O1, O2, N3, N13, M1-M3).
     *
     * @param  array<string, mixed>  $credentialEnvelope
     * @return array{card: PublicSchoolCardRecord, event: array<string, mixed>}
     */
    public function publishApprovedCard(
        string $operationId,
        string $actorId,
        string $schoolId,
        string $displayName,
        bool $humanNoPiiConfirmed,
        CarbonImmutable $now,
        array $credentialEnvelope = [],
    ): array {
        $this->assertOutsideTransaction();

        if (! $humanNoPiiConfirmed) {
            throw new InvalidArgumentException('human_no_pii_confirmation_required');
        }
        $normalizedDisplayName = $this->validateAndNormalizeDisplayName($displayName);

        // Pre-commit authority check outside SQL transaction
        $auth = $this->authority->authorizePublicCardMutation(
            actorId: $actorId,
            schoolId: $schoolId,
            action: 'publish',
            credentialEnvelope: $credentialEnvelope,
        );
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidArgumentException((string) ($auth['reason'] ?? 'public_card_publish_forbidden'));
        }
        $canonicalActor = (string) ($auth['canonical_actor_id'] ?? $actorId);
        $grantRevision = (int) ($auth['grant_revision'] ?? 1);

        // Commit-time authority revocation fence (M1-M3) right before local transaction
        $commitFence = $this->authority->verifyCommitTimeAuthority(
            actorId: $canonicalActor,
            schoolId: $schoolId,
            action: 'publish',
            expectedGrantRevision: $grantRevision,
        );
        if (! ($commitFence['allowed'] ?? false)) {
            throw new InvalidArgumentException((string) ($commitFence['reason'] ?? 'commit_time_authority_revoked'));
        }

        $inputSha = hash('sha256', json_encode([
            'action' => 'publish',
            'actor_id' => $canonicalActor,
            'school_id' => $schoolId,
            'display_name' => $normalizedDisplayName,
        ], JSON_THROW_ON_ERROR));

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $operationId,
            $canonicalActor,
            $schoolId,
            $normalizedDisplayName,
            $now,
            $inputSha,
        ): array {
            return DB::transaction(function () use (
                $operationId,
                $canonicalActor,
                $schoolId,
                $normalizedDisplayName,
                $now,
                $inputSha,
            ): array {
                $existingCmd = PublicSchoolCardCommand::query()
                    ->where('caller_service', 'school')
                    ->where('operation_id', $operationId)
                    ->lockForUpdate()
                    ->first();

                if ($existingCmd !== null) {
                    if ($existingCmd->input_sha256 !== $inputSha) {
                        throw new InvalidArgumentException('public_card_operation_idempotency_conflict');
                    }
                    /** @var PublicSchoolCardRecord $card */
                    $card = PublicSchoolCardRecord::query()->where('school_id', $schoolId)->firstOrFail();

                    return [
                        'card' => $card,
                        'event' => $existingCmd->outcome_payload['event'],
                    ];
                }

                /** @var School|null $school */
                $school = School::query()->lockForUpdate()->find($schoolId);
                if ($school === null || ! $school->is_active) {
                    throw new InvalidArgumentException('inactive_or_unknown_school_cannot_publish_public_card');
                }

                /** @var PublicSchoolCardRecord|null $card */
                $card = PublicSchoolCardRecord::query()
                    ->where('school_id', $schoolId)
                    ->lockForUpdate()
                    ->first();

                if ($card === null) {
                    $publicRef = (string) Str::uuid7();
                    $revision = 1;
                    $generation = (string) Str::uuid7();
                    $card = PublicSchoolCardRecord::query()->create([
                        'school_id' => $schoolId,
                        'public_ref' => $publicRef,
                        'state' => 'published',
                        'current_revision' => $revision,
                        'display_name' => $normalizedDisplayName,
                        'generation' => $generation,
                        'human_no_pii_confirmed' => true,
                        'approved_by' => $canonicalActor,
                        'approved_at' => $now,
                        'withdrawn_at' => null,
                    ]);
                } else {
                    $revision = $card->current_revision + 1;
                    if ($revision > self::MAX_REVISION) {
                        throw new InvalidArgumentException('public_card_revision_overflow');
                    }
                    $card->state = 'published';
                    $card->current_revision = $revision;
                    $card->display_name = $normalizedDisplayName;
                    $card->human_no_pii_confirmed = true;
                    $card->approved_by = $canonicalActor;
                    $card->approved_at = $now;
                    $card->withdrawn_at = null;
                    $card->save();
                }

                PublicSchoolCardJournal::query()->create([
                    'school_id' => $schoolId,
                    'public_ref' => $card->public_ref,
                    'revision' => $card->current_revision,
                    'state' => 'published',
                    'display_name' => $normalizedDisplayName,
                    'generation' => $card->generation,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalActor,
                    'reason' => 'admin_approved_publish',
                ]);

                $event = $this->buildReferenceOnlyEvent(
                    name: 'schoolorg.public_card.published',
                    schoolId: $schoolId,
                    publicRef: $card->public_ref,
                    revision: $card->current_revision,
                    correlationId: $operationId,
                    now: $now,
                );

                PublicSchoolCardCommand::query()->create([
                    'school_id' => $schoolId,
                    'caller_service' => 'school',
                    'operation_id' => $operationId,
                    'input_sha256' => $inputSha,
                    'revision' => $card->current_revision,
                    'outcome_payload' => ['event' => $event],
                ]);

                return ['card' => $card, 'event' => $event];
            });
        });
    }

    /**
     * Explicit human withdrawal by current school-admin or autonomous withdrawal on school deactivation (O2).
     *
     * @param  array<string, mixed>  $credentialEnvelope
     * @return array{card: PublicSchoolCardRecord, event: array<string, mixed>}
     */
    public function withdrawCard(
        string $operationId,
        ?string $actorId,
        string $schoolId,
        string $reason,
        CarbonImmutable $now,
        bool $autonomousSystemTrigger = false,
        array $credentialEnvelope = [],
    ): array {
        $this->assertOutsideTransaction();

        $canonicalActor = null;
        if (! $autonomousSystemTrigger) {
            if ($actorId === null || $actorId === '') {
                throw new InvalidArgumentException('withdraw_actor_required');
            }
            $auth = $this->authority->authorizePublicCardMutation(
                actorId: $actorId,
                schoolId: $schoolId,
                action: 'withdraw',
                credentialEnvelope: $credentialEnvelope,
            );
            if (! ($auth['allowed'] ?? false)) {
                throw new InvalidArgumentException((string) ($auth['reason'] ?? 'public_card_withdraw_forbidden'));
            }
            $canonicalActor = (string) ($auth['canonical_actor_id'] ?? $actorId);
            $commitFence = $this->authority->verifyCommitTimeAuthority(
                actorId: $canonicalActor,
                schoolId: $schoolId,
                action: 'withdraw',
                expectedGrantRevision: (int) ($auth['grant_revision'] ?? 1),
            );
            if (! ($commitFence['allowed'] ?? false)) {
                throw new InvalidArgumentException((string) ($commitFence['reason'] ?? 'commit_time_authority_revoked'));
            }
        }

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $operationId,
            $canonicalActor,
            $schoolId,
            $reason,
            $now,
        ): array {
            return DB::transaction(function () use (
                $operationId,
                $canonicalActor,
                $schoolId,
                $reason,
                $now,
            ): array {
                /** @var PublicSchoolCardRecord|null $card */
                $card = PublicSchoolCardRecord::query()
                    ->where('school_id', $schoolId)
                    ->lockForUpdate()
                    ->first();

                if ($card === null) {
                    throw new InvalidArgumentException('public_card_not_found');
                }

                $nextRevision = $card->current_revision + 1;
                $card->state = 'withdrawn';
                $card->current_revision = $nextRevision;
                $card->display_name = null;
                $card->withdrawn_at = $now;
                $card->save();

                PublicSchoolCardJournal::query()->create([
                    'school_id' => $schoolId,
                    'public_ref' => $card->public_ref,
                    'revision' => $nextRevision,
                    'state' => 'withdrawn',
                    'display_name' => null,
                    'generation' => $card->generation,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalActor,
                    'reason' => $reason,
                ]);

                $event = $this->buildReferenceOnlyEvent(
                    name: 'schoolorg.public_card.withdrawn',
                    schoolId: $schoolId,
                    publicRef: $card->public_ref,
                    revision: $nextRevision,
                    correlationId: $operationId,
                    now: $now,
                );

                return ['card' => $card, 'event' => $event];
            });
        });
    }

    /**
     * Autonomous owner withdrawal triggered when org_schools.is_active transitions to false (O2, N8).
     *
     * @return array{card: ?PublicSchoolCardRecord, event: ?array<string, mixed>}
     */
    public function deactivateSchoolAndWithdrawCard(
        string $operationId,
        string $schoolId,
        CarbonImmutable $now,
    ): array {
        $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): void {
            School::query()->whereKey($schoolId)->update(['is_active' => false]);
        });

        $exists = $this->tenant->runFor(new TenantKey('school', $schoolId), fn (): bool => PublicSchoolCardRecord::query()->where('school_id', $schoolId)->exists());
        if (! $exists) {
            return ['card' => null, 'event' => null];
        }

        return $this->withdrawCard(
            operationId: $operationId,
            actorId: null,
            schoolId: $schoolId,
            reason: 'school_deactivated',
            now: $now,
            autonomousSystemTrigger: true,
        );
    }

    /**
     * Owner Read (`school.schoolorg.public_card.read`) — Contract Section 3.1.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function read(
        string $callerService,
        string $operationId,
        array $scope,
        int $expectedRevision,
        array $payload,
        CarbonImmutable $now,
        int $ttlSeconds = 300,
    ): array {
        if ($callerService !== 'public') {
            throw new InvalidArgumentException('forbidden:invalid_caller_service');
        }
        if (
            ($scope['type'] ?? '') !== 'school'
            || ($scope['owner'] ?? '') !== 'school'
            || ($scope['purpose'] ?? '') !== 'showcase.public_card'
            || empty($scope['id'])
        ) {
            throw new InvalidArgumentException('forbidden:invalid_scope_envelope');
        }
        $schoolId = (string) $scope['id'];

        if (array_keys($payload) !== ['public_ref'] || ! is_string($payload['public_ref'] ?? null)) {
            throw new InvalidArgumentException('invalid_read_payload_whitelist');
        }
        if ($expectedRevision < 1 || $expectedRevision > self::MAX_REVISION) {
            throw new InvalidArgumentException('invalid_expected_revision');
        }
        $publicRef = $payload['public_ref'];

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $operationId,
            $schoolId,
            $publicRef,
            $expectedRevision,
            $now,
            $ttlSeconds,
        ): array {
            /** @var PublicSchoolCardRecord|null $card */
            $card = PublicSchoolCardRecord::query()->where('public_ref', $publicRef)->first();
            if ($card === null) {
                throw new InvalidArgumentException('not_found:public_ref_unknown');
            }
            if ($card->school_id !== $schoolId) {
                throw new InvalidArgumentException('forbidden:cross_school_public_ref');
            }

            /** @var School|null $school */
            $school = School::query()->find($schoolId);
            $schoolActive = $school !== null && $school->is_active;

            // If withdrawn OR school is inactive, return authoritative tombstone immediately (even before event delivery!)
            if ($card->state === 'withdrawn' || ! $schoolActive) {
                return [
                    'operation_id' => $operationId,
                    'status' => 'done',
                    'revision' => $card->current_revision,
                    'data' => [
                        'public_ref' => $card->public_ref,
                        'state' => 'withdrawn',
                    ],
                ];
            }

            if ($expectedRevision < $card->current_revision) {
                throw new InvalidArgumentException('stale_revision');
            }
            if ($expectedRevision > $card->current_revision) {
                throw new InvalidArgumentException('not_found:future_revision');
            }

            $boundedTtl = min(self::MAX_TTL_SECONDS, max(1, $ttlSeconds));
            $expiresAt = $now->utc()->addSeconds($boundedTtl)->format('Y-m-d\TH:i:s\Z');

            return [
                'operation_id' => $operationId,
                'status' => 'done',
                'revision' => $card->current_revision,
                'data' => [
                    'public_ref' => $card->public_ref,
                    'state' => 'published',
                    'expires_at' => $expiresAt,
                    'fields' => [
                        'display_name' => (string) $card->display_name,
                    ],
                ],
            ];
        });
    }

    /**
     * Bounded reference-only snapshot (`school.schoolorg.public_card.snapshot`) — Contract Section 3.3.
     *
     * @return array<string, mixed>
     */
    public function snapshot(
        string $callerService,
        string $schoolId,
        ?string $cursor,
        int $limit,
        CarbonImmutable $now,
    ): array {
        if ($callerService !== 'public') {
            throw new InvalidArgumentException('forbidden:invalid_caller_service');
        }
        $boundedLimit = min(self::MAX_SNAPSHOT_LIMIT, max(1, $limit));

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $callerService,
            $schoolId,
            $cursor,
            $boundedLimit,
            $now,
        ): array {
            $afterRevision = 0;
            $generation = (string) (PublicSchoolCardRecord::query()->where('school_id', $schoolId)->value('generation') ?? 'gen-1');
            $snapshotRevision = (int) (PublicSchoolCardJournal::query()->where('school_id', $schoolId)->max('revision') ?? 0);

            if ($cursor !== null && $cursor !== '') {
                $decoded = $this->verifyAndDecodeCursor($cursor, $callerService, $schoolId, $generation, $now);
                $afterRevision = (int) $decoded['last_revision'];
            }

            $rows = PublicSchoolCardJournal::query()
                ->where('school_id', $schoolId)
                ->where('revision', '>', $afterRevision)
                ->orderBy('revision')
                ->limit($boundedLimit)
                ->get();

            $entries = [];
            $lastRev = $afterRevision;
            foreach ($rows as $row) {
                $entries[] = [
                    'public_ref' => $row->public_ref,
                    'revision' => (int) $row->revision,
                    'state' => $row->state,
                ];
                $lastRev = (int) $row->revision;
            }

            $hasMore = PublicSchoolCardJournal::query()
                ->where('school_id', $schoolId)
                ->where('revision', '>', $lastRev)
                ->exists();

            $nextCursor = $hasMore
                ? $this->encodeCursor($callerService, $schoolId, $generation, $lastRev, $now->addMinutes(5))
                : null;

            return [
                'generation' => $generation,
                'snapshot_revision' => $snapshotRevision,
                'entries' => $entries,
                'next_cursor' => $nextCursor,
            ];
        });
    }

    /**
     * Bounded reference-only changes (`school.schoolorg.public_card.changes`) — Contract Section 3.3.
     *
     * @return array<string, mixed>
     */
    public function changes(
        string $callerService,
        string $schoolId,
        string $generation,
        int $afterRevision,
        ?string $cursor,
        int $limit,
        CarbonImmutable $now,
    ): array {
        if ($callerService !== 'public') {
            throw new InvalidArgumentException('forbidden:invalid_caller_service');
        }
        $boundedLimit = min(self::MAX_SNAPSHOT_LIMIT, max(1, $limit));

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $callerService,
            $schoolId,
            $generation,
            $afterRevision,
            $cursor,
            $boundedLimit,
            $now,
        ): array {
            $currentGen = (string) (PublicSchoolCardRecord::query()->where('school_id', $schoolId)->value('generation') ?? $generation);
            if ($currentGen !== $generation) {
                throw new InvalidArgumentException('cursor_generation_mismatch_restart_snapshot_required');
            }

            $startRevision = $afterRevision;
            if ($cursor !== null && $cursor !== '') {
                $decoded = $this->verifyAndDecodeCursor($cursor, $callerService, $schoolId, $generation, $now);
                $startRevision = (int) $decoded['last_revision'];
            }

            $rows = PublicSchoolCardJournal::query()
                ->where('school_id', $schoolId)
                ->where('revision', '>', $startRevision)
                ->orderBy('revision')
                ->limit($boundedLimit)
                ->get();

            $entries = [];
            $lastRev = $startRevision;
            foreach ($rows as $row) {
                $entries[] = [
                    'public_ref' => $row->public_ref,
                    'revision' => (int) $row->revision,
                    'state' => $row->state,
                ];
                $lastRev = (int) $row->revision;
            }

            $hasMore = PublicSchoolCardJournal::query()
                ->where('school_id', $schoolId)
                ->where('revision', '>', $lastRev)
                ->exists();

            $nextCursor = $hasMore
                ? $this->encodeCursor($callerService, $schoolId, $generation, $lastRev, $now->addMinutes(5))
                : null;

            return [
                'generation' => $generation,
                'entries' => $entries,
                'next_cursor' => $nextCursor,
            ];
        });
    }

    public function validateAndNormalizeDisplayName(string $displayName): string
    {
        $normalized = Normalizer::normalize($displayName, Normalizer::FORM_C);
        if (! is_string($normalized)) {
            throw new InvalidArgumentException('display_name_invalid_unicode');
        }
        $trimmed = trim($normalized);
        $len = mb_strlen($trimmed, 'UTF-8');
        if ($len < 1 || $len > 200) {
            throw new InvalidArgumentException('display_name_length_out_of_bounds');
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $trimmed) === 1) {
            throw new InvalidArgumentException('display_name_contains_control_characters');
        }
        if (str_contains($trimmed, '<') || str_contains($trimmed, '>')) {
            throw new InvalidArgumentException('display_name_contains_html_markup');
        }

        return $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReferenceOnlyEvent(
        string $name,
        string $schoolId,
        string $publicRef,
        int $revision,
        string $correlationId,
        CarbonImmutable $now,
    ): array {
        return [
            'event_id' => (string) Str::uuid7(),
            'name' => $name,
            'version' => 1,
            'producer' => 'school',
            'occurred_at' => $now->utc()->format('Y-m-d\TH:i:s\Z'),
            'correlation_id' => $correlationId,
            'causation_id' => $correlationId,
            'scope' => [
                'type' => 'school',
                'owner' => 'school',
                'id' => $schoolId,
                'purpose' => 'showcase.public_card',
            ],
            'aggregate_id' => $publicRef,
            'revision' => $revision,
            'payload' => [
                'kind' => 'school_card',
            ],
        ];
    }

    private function encodeCursor(
        string $callerService,
        string $schoolId,
        string $generation,
        int $lastRevision,
        CarbonImmutable $expiresAt,
    ): string {
        $data = [
            'caller' => $callerService,
            'school_id' => $schoolId,
            'generation' => $generation,
            'last_revision' => $lastRevision,
            'expires_at' => $expiresAt->utc()->format('Y-m-d\TH:i:s\Z'),
        ];

        return base64_encode(json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyAndDecodeCursor(
        string $cursor,
        string $callerService,
        string $schoolId,
        string $generation,
        CarbonImmutable $now,
    ): array {
        $raw = base64_decode($cursor, true);
        if (! is_string($raw)) {
            throw new InvalidArgumentException('invalid_cursor_encoding');
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('invalid_cursor_payload');
        }
        if (
            ($decoded['caller'] ?? '') !== $callerService
            || ($decoded['school_id'] ?? '') !== $schoolId
            || ($decoded['generation'] ?? '') !== $generation
        ) {
            throw new InvalidArgumentException('cursor_scope_or_generation_mismatch');
        }
        $expiresAt = CarbonImmutable::parse((string) ($decoded['expires_at'] ?? '1970-01-01T00:00:00Z'));
        if ($now->greaterThanOrEqualTo($expiresAt)) {
            throw new InvalidArgumentException('cursor_expired_restart_snapshot_required');
        }

        return $decoded;
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('public_card_authority_io_inside_transaction_forbidden');
        }
    }
}
