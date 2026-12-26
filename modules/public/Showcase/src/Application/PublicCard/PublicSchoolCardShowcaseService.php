<?php

declare(strict_types=1);

namespace Showcase\Application\PublicCard;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Normalizer;
use Showcase\Contracts\PublicSchoolCardOwnerPort;
use Showcase\Domain\Models\PublicSchoolCardInbox;
use Showcase\Domain\Models\PublicSchoolCardProjection;
use Showcase\Domain\Models\PublicSchoolCardRebuild;
use Throwable;

final readonly class PublicSchoolCardShowcaseService
{
    public const int MAX_REVISION = 9007199254740991;

    public const int MAX_TTL_SECONDS = 300;

    public const int MAX_PAGE_LIMIT = 100;

    private const array EVENT_TOP_KEYS = [
        'aggregate_id',
        'causation_id',
        'correlation_id',
        'event_id',
        'name',
        'occurred_at',
        'payload',
        'producer',
        'revision',
        'scope',
        'version',
    ];

    public function __construct(
        private TenantContext $tenant,
        private PublicSchoolCardOwnerPort $ownerPort,
    ) {}

    /**
     * Processes a reference-only E1 event (`schoolorg.public_card.published` | `schoolorg.public_card.withdrawn`).
     * Whole-envelope whitelist validation runs BEFORE projection or positive ACK (N4, N5, N6, N10).
     *
     * @param  array<string, mixed>  $event
     * @return array{status: string, revision: int, state: string}
     */
    public function handleEvent(array $event, CarbonImmutable $now): array
    {
        $this->assertOutsideTransaction();
        $this->assertStrictReferenceOnlyEventEnvelope($event);

        $schoolId = (string) $event['scope']['id'];
        $publicRef = (string) $event['aggregate_id'];
        $revision = (int) $event['revision'];
        $eventName = (string) $event['name'];
        $eventId = (string) $event['event_id'];
        $targetState = $eventName === 'schoolorg.public_card.withdrawn' ? 'withdrawn' : 'published';
        $payloadSha = hash('sha256', json_encode([
            'name' => $eventName,
            'public_ref' => $publicRef,
            'revision' => $revision,
            'state' => $targetState,
        ], JSON_THROW_ON_ERROR));

        // Withdrawal installs durable tombstone immediately without waiting for owner HTTP read (even across gaps N10!)
        if ($targetState === 'withdrawn') {
            return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
                $schoolId,
                $publicRef,
                $revision,
                $eventName,
                $eventId,
                $payloadSha,
            ): array {
                return DB::transaction(function () use (
                    $schoolId,
                    $publicRef,
                    $revision,
                    $eventName,
                    $eventId,
                    $payloadSha,
                ): array {
                    $conflict = $this->checkSameRevisionConflict($publicRef, $revision, $eventName, $payloadSha);
                    if ($conflict === 'duplicate') {
                        return ['status' => 'duplicate_noop', 'revision' => $revision, 'state' => 'withdrawn'];
                    }
                    if ($conflict === 'conflict') {
                        $this->quarantineCard($schoolId, $publicRef, $revision);

                        return ['status' => 'quarantined_conflict', 'revision' => $revision, 'state' => 'quarantined'];
                    }

                    $this->recordInbox($schoolId, $eventId, $publicRef, $revision, $eventName, $payloadSha, 'applied');
                    $this->applyTombstoneToAllGenerations($schoolId, $publicRef, $revision);

                    return ['status' => 'tombstoned', 'revision' => $revision, 'state' => 'withdrawn'];
                });
            });
        }

        // For published event: first check if already superseded by tombstone or conflicting at same revision
        $precheck = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $schoolId,
            $publicRef,
            $revision,
            $eventName,
            $eventId,
            $payloadSha,
        ): array {
            return DB::transaction(function () use (
                $schoolId,
                $publicRef,
                $revision,
                $eventName,
                $eventId,
                $payloadSha,
            ): array {
                $conflict = $this->checkSameRevisionConflict($publicRef, $revision, $eventName, $payloadSha);
                if ($conflict === 'duplicate') {
                    return ['action' => 'duplicate'];
                }
                if ($conflict === 'conflict') {
                    $this->quarantineCard($schoolId, $publicRef, $revision);

                    return ['action' => 'conflict'];
                }

                $active = $this->findOrCreateActiveProjection($schoolId, $publicRef);
                if ($active->conflict_quarantined && $revision <= $active->max_revision) {
                    return ['action' => 'quarantined'];
                }
                if ($active->tombstone_revision !== null && $revision <= $active->tombstone_revision) {
                    $this->recordInbox($schoolId, $eventId, $publicRef, $revision, $eventName, $payloadSha, 'applied');

                    return ['action' => 'superseded_by_tombstone', 'max_revision' => $active->max_revision];
                }
                if ($revision < $active->max_revision) {
                    $this->recordInbox($schoolId, $eventId, $publicRef, $revision, $eventName, $payloadSha, 'applied');

                    return ['action' => 'stale_ignored', 'max_revision' => $active->max_revision];
                }

                $this->recordInbox($schoolId, $eventId, $publicRef, $revision, $eventName, $payloadSha, 'deferred');

                return ['action' => 'fetch_owner'];
            });
        });

        if ($precheck['action'] === 'duplicate') {
            return ['status' => 'duplicate_noop', 'revision' => $revision, 'state' => 'published'];
        }
        if ($precheck['action'] === 'conflict' || $precheck['action'] === 'quarantined') {
            return ['status' => 'quarantined_conflict', 'revision' => $revision, 'state' => 'quarantined'];
        }
        if ($precheck['action'] === 'superseded_by_tombstone') {
            return ['status' => 'superseded_by_tombstone', 'revision' => (int) $precheck['max_revision'], 'state' => 'withdrawn'];
        }
        if ($precheck['action'] === 'stale_ignored') {
            return ['status' => 'stale_ignored', 'revision' => (int) $precheck['max_revision'], 'state' => 'published'];
        }

        // Perform owner read OUTSIDE SQL locks!
        $operationId = (string) Str::uuid7();
        $ownerReply = $this->ownerPort->read(
            schoolId: $schoolId,
            publicRef: $publicRef,
            expectedRevision: $revision,
            operationId: $operationId,
        );

        $validated = $this->validateOwnerReadResponse($ownerReply, $operationId, $publicRef, $revision, $now);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $schoolId,
            $publicRef,
            $revision,
            $eventId,
            $validated,
        ): array {
            return DB::transaction(function () use (
                $schoolId,
                $publicRef,
                $revision,
                $eventId,
                $validated,
            ): array {
                $active = $this->findOrCreateActiveProjection($schoolId, $publicRef);

                // If a higher tombstone arrived while HTTP read was in-flight, never overwrite tombstone! (N5)
                if ($active->tombstone_revision !== null && $validated['revision'] <= $active->tombstone_revision) {
                    PublicSchoolCardInbox::query()->where('event_id', $eventId)->update(['status' => 'applied']);

                    return ['status' => 'superseded_by_tombstone', 'revision' => $active->max_revision, 'state' => 'withdrawn'];
                }

                if ($validated['state'] === 'withdrawn') {
                    $this->applyTombstoneToAllGenerations($schoolId, $publicRef, $validated['revision']);
                    PublicSchoolCardInbox::query()->where('event_id', $eventId)->update(['status' => 'applied']);

                    return ['status' => 'tombstoned', 'revision' => $validated['revision'], 'state' => 'withdrawn'];
                }

                // If same revision already projected with different display_name -> conflict quarantine (N6)
                if (
                    $active->max_revision === $validated['revision']
                    && $active->state === 'published'
                    && $active->cached_display_name !== null
                    && $active->cached_display_name !== $validated['display_name']
                ) {
                    $this->quarantineCard($schoolId, $publicRef, $revision);

                    return ['status' => 'quarantined_conflict', 'revision' => $revision, 'state' => 'quarantined'];
                }

                if ($validated['revision'] >= $active->max_revision) {
                    $active->state = 'published';
                    $active->max_revision = $validated['revision'];
                    $active->cached_display_name = $validated['display_name'];
                    $active->last_expires_at = $validated['expires_at'];
                    // A fresh higher revision r3 > max_revision clears prior conflict quarantine (N6)
                    $active->conflict_quarantined = false;
                    $active->save();
                }

                PublicSchoolCardInbox::query()->where('event_id', $eventId)->update(['status' => 'applied']);

                return ['status' => 'projected', 'revision' => $active->max_revision, 'state' => $active->state];
            });
        });
    }

    /**
     * Anonymous public card render (`O4`, `N1`, `N8`, `N12`).
     * Performs fresh owner read on every render and returns ONLY `{public_ref, display_name}` or `null` (404/hidden).
     *
     * @return array{public_ref: string, display_name: string}|null
     */
    public function renderAnonymousCard(string $schoolId, string $publicRef, CarbonImmutable $now): ?array
    {
        $this->assertOutsideTransaction();

        /** @var PublicSchoolCardProjection|null $projection */
        $projection = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($publicRef): ?PublicSchoolCardProjection {
            return PublicSchoolCardProjection::query()
                ->where('public_ref', $publicRef)
                ->where('active_generation', true)
                ->first();
        });

        if ($projection === null) {
            return null;
        }
        if ($projection->conflict_quarantined || $projection->state !== 'published') {
            return null;
        }
        if ($projection->tombstone_revision !== null && $projection->tombstone_revision >= $projection->max_revision) {
            return null;
        }

        $operationId = (string) Str::uuid7();
        try {
            $ownerReply = $this->ownerPort->read(
                schoolId: $schoolId,
                publicRef: $publicRef,
                expectedRevision: $projection->max_revision,
                operationId: $operationId,
            );
            $validated = $this->validateOwnerReadResponse(
                response: $ownerReply,
                expectedOperationId: $operationId,
                expectedPublicRef: $publicRef,
                expectedMinRevision: $projection->max_revision,
                now: $now,
            );
        } catch (Throwable) {
            // Fail-closed: never serve cached text when owner is unavailable, times out, denies, or returns invalid payload
            return null;
        }

        if ($validated['state'] === 'withdrawn') {
            $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $publicRef, $validated): void {
                DB::transaction(fn () => $this->applyTombstoneToAllGenerations($schoolId, $publicRef, $validated['revision']));
            });

            return null;
        }

        // Strict public output whitelist: ONLY public_ref and display_name (never school_id, scope, expires_at, etc.)
        return [
            'public_ref' => $publicRef,
            'display_name' => (string) $validated['display_name'],
        ];
    }

    /**
     * Bounded reference-only rebuild with snapshot + changes catch-up and atomic generation switch (N11).
     *
     * @return array{status: string, active_generation: int, entries_processed: int}
     */
    public function runBoundedRebuild(
        string $schoolId,
        int $pageLimit,
        CarbonImmutable $now,
        ?int $stopAfterPages = null,
    ): array {
        $this->assertOutsideTransaction();
        $boundedLimit = min(self::MAX_PAGE_LIMIT, max(1, $pageLimit));

        /** @var PublicSchoolCardRebuild $rebuild */
        $rebuild = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): PublicSchoolCardRebuild {
            return DB::transaction(function () use ($schoolId): PublicSchoolCardRebuild {
                $existing = PublicSchoolCardRebuild::query()
                    ->where('status', 'in_progress')
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    return $existing;
                }
                $currentMaxGen = (int) PublicSchoolCardProjection::query()->max('generation');
                $targetGen = max(1, $currentMaxGen) + 1;

                return PublicSchoolCardRebuild::query()->create([
                    'school_id' => $schoolId,
                    'target_generation' => $targetGen,
                    'status' => 'in_progress',
                    'entries_processed' => 0,
                ]);
            });
        });

        $pagesRun = 0;
        while (true) {
            if ($stopAfterPages !== null && $pagesRun >= $stopAfterPages) {
                return [
                    'status' => 'checkpointed',
                    'active_generation' => $rebuild->target_generation - 1,
                    'entries_processed' => $rebuild->entries_processed,
                ];
            }

            try {
                $page = $this->ownerPort->snapshot(
                    schoolId: $schoolId,
                    cursor: $rebuild->last_cursor,
                    limit: $boundedLimit,
                );
            } catch (InvalidArgumentException $e) {
                if (str_contains($e->getMessage(), 'cursor_expired') || str_contains($e->getMessage(), 'cursor_generation_mismatch')) {
                    // Restart snapshot cleanly in a fresh target generation
                    $rebuild = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $rebuild): PublicSchoolCardRebuild {
                        return DB::transaction(function () use ($schoolId, $rebuild): PublicSchoolCardRebuild {
                            PublicSchoolCardProjection::query()->where('generation', $rebuild->target_generation)->delete();
                            $rebuild->status = 'aborted';
                            $rebuild->save();

                            return PublicSchoolCardRebuild::query()->create([
                                'school_id' => $schoolId,
                                'target_generation' => $rebuild->target_generation + 1,
                                'status' => 'in_progress',
                                'entries_processed' => 0,
                            ]);
                        });
                    });

                    continue;
                }
                throw $e;
            }

            $this->assertValidSnapshotOrChangesPage($page);
            $entries = $page['entries'];
            $pagesRun++;

            foreach ($entries as $entry) {
                $this->applyRebuildReferenceEntry($schoolId, $rebuild->target_generation, $entry, $now);
            }

            $nextCursor = $page['next_cursor'] ?? null;
            $ownerGen = (string) ($page['generation'] ?? 'gen-1');
            $snapRev = (int) ($page['snapshot_revision'] ?? 0);

            $rebuild = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($rebuild, $entries, $nextCursor, $ownerGen, $snapRev): PublicSchoolCardRebuild {
                $rebuild->owner_generation = $ownerGen;
                if ($rebuild->snapshot_fence_revision === 0 && $snapRev > 0) {
                    $rebuild->snapshot_fence_revision = $snapRev;
                    $rebuild->changes_cursor_revision = $snapRev;
                }
                $rebuild->last_cursor = is_string($nextCursor) ? $nextCursor : null;
                $rebuild->entries_processed = $rebuild->entries_processed + count($entries);
                $rebuild->save();

                return $rebuild;
            });

            if ($nextCursor === null) {
                break;
            }
        }

        // Catch up changes after snapshot_fence_revision before atomic generation switch
        $changesCursor = null;
        while (true) {
            $changesPage = $this->ownerPort->changes(
                schoolId: $schoolId,
                generation: (string) $rebuild->owner_generation,
                afterRevision: (int) ($rebuild->snapshot_fence_revision ?? 0),
                cursor: $changesCursor,
                limit: $boundedLimit,
            );
            $this->assertValidSnapshotOrChangesPage($changesPage);
            foreach ($changesPage['entries'] as $entry) {
                $this->applyRebuildReferenceEntry($schoolId, $rebuild->target_generation, $entry, $now);
            }
            $changesCursor = $changesPage['next_cursor'] ?? null;
            if ($changesCursor === null) {
                break;
            }
        }

        // Atomic generation switch
        $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($rebuild): void {
            DB::transaction(function () use ($rebuild): void {
                PublicSchoolCardProjection::query()
                    ->where('generation', '!=', $rebuild->target_generation)
                    ->update(['active_generation' => false]);
                PublicSchoolCardProjection::query()
                    ->where('generation', $rebuild->target_generation)
                    ->update(['active_generation' => true]);

                $rebuild->status = 'completed';
                $rebuild->save();
            });
        });

        return [
            'status' => 'completed',
            'active_generation' => $rebuild->target_generation,
            'entries_processed' => $rebuild->entries_processed,
        ];
    }

    /**
     * @param  array{public_ref: string, revision: int, state: string}  $entry
     */
    private function applyRebuildReferenceEntry(
        string $schoolId,
        int $targetGeneration,
        array $entry,
        CarbonImmutable $now,
    ): void {
        $publicRef = (string) $entry['public_ref'];
        $revision = (int) $entry['revision'];
        $state = (string) $entry['state'];

        if ($state === 'withdrawn') {
            $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $publicRef, $revision, $targetGeneration): void {
                DB::transaction(function () use ($schoolId, $publicRef, $revision, $targetGeneration): void {
                    $proj = PublicSchoolCardProjection::query()
                        ->where('public_ref', $publicRef)
                        ->where('generation', $targetGeneration)
                        ->lockForUpdate()
                        ->first();
                    if ($proj === null) {
                        PublicSchoolCardProjection::query()->create([
                            'school_id' => $schoolId,
                            'public_ref' => $publicRef,
                            'generation' => $targetGeneration,
                            'state' => 'withdrawn',
                            'max_revision' => $revision,
                            'tombstone_revision' => $revision,
                            'cached_display_name' => null,
                            'active_generation' => false,
                        ]);
                    } else {
                        $proj->state = 'withdrawn';
                        $proj->max_revision = max($proj->max_revision, $revision);
                        $proj->tombstone_revision = max((int) $proj->tombstone_revision, $revision);
                        $proj->cached_display_name = null;
                        $proj->save();
                    }
                });
            });

            return;
        }

        // For published entry: check if already tombstoned at higher revision in target generation
        $alreadyTombstoned = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($publicRef, $revision, $targetGeneration): bool {
            $proj = PublicSchoolCardProjection::query()
                ->where('public_ref', $publicRef)
                ->where('generation', $targetGeneration)
                ->first();

            return $proj !== null && $proj->tombstone_revision !== null && $proj->tombstone_revision >= $revision;
        });
        if ($alreadyTombstoned) {
            return;
        }

        $operationId = (string) Str::uuid7();
        try {
            $reply = $this->ownerPort->read($schoolId, $publicRef, $revision, $operationId);
            $validated = $this->validateOwnerReadResponse($reply, $operationId, $publicRef, $revision, $now);
        } catch (InvalidArgumentException $e) {
            if (str_contains($e->getMessage(), 'stale_revision')) {
                return;
            }
            throw $e;
        }

        $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $publicRef, $targetGeneration, $validated): void {
            DB::transaction(function () use ($schoolId, $publicRef, $targetGeneration, $validated): void {
                $proj = PublicSchoolCardProjection::query()
                    ->where('public_ref', $publicRef)
                    ->where('generation', $targetGeneration)
                    ->lockForUpdate()
                    ->first();

                if ($validated['state'] === 'withdrawn') {
                    if ($proj === null) {
                        PublicSchoolCardProjection::query()->create([
                            'school_id' => $schoolId,
                            'public_ref' => $publicRef,
                            'generation' => $targetGeneration,
                            'state' => 'withdrawn',
                            'max_revision' => $validated['revision'],
                            'tombstone_revision' => $validated['revision'],
                            'cached_display_name' => null,
                            'active_generation' => false,
                        ]);
                    } else {
                        $proj->state = 'withdrawn';
                        $proj->max_revision = max($proj->max_revision, $validated['revision']);
                        $proj->tombstone_revision = max((int) $proj->tombstone_revision, $validated['revision']);
                        $proj->cached_display_name = null;
                        $proj->save();
                    }

                    return;
                }

                if ($proj !== null && $proj->tombstone_revision !== null && $proj->tombstone_revision >= $validated['revision']) {
                    return;
                }

                if ($proj === null) {
                    PublicSchoolCardProjection::query()->create([
                        'school_id' => $schoolId,
                        'public_ref' => $publicRef,
                        'generation' => $targetGeneration,
                        'state' => 'published',
                        'max_revision' => $validated['revision'],
                        'cached_display_name' => $validated['display_name'],
                        'last_expires_at' => $validated['expires_at'],
                        'active_generation' => false,
                    ]);
                } elseif ($validated['revision'] >= $proj->max_revision) {
                    $proj->state = 'published';
                    $proj->max_revision = $validated['revision'];
                    $proj->cached_display_name = $validated['display_name'];
                    $proj->last_expires_at = $validated['expires_at'];
                    $proj->save();
                }
            });
        });
    }

    /**
     * Strict whole-envelope whitelist validation for E1 reference-only events (Contract Section 2.1, N4).
     *
     * @param  array<string, mixed>  $event
     */
    public function assertStrictReferenceOnlyEventEnvelope(array $event): void
    {
        $keys = array_keys($event);
        sort($keys);
        if ($keys !== self::EVENT_TOP_KEYS) {
            throw new InvalidArgumentException('malformed_event_envelope_keys');
        }
        if (! in_array($event['name'], ['schoolorg.public_card.published', 'schoolorg.public_card.withdrawn'], true)) {
            throw new InvalidArgumentException('invalid_event_name');
        }
        if ($event['version'] !== 1 || $event['producer'] !== 'school') {
            throw new InvalidArgumentException('invalid_event_version_or_producer');
        }
        if (! is_int($event['revision']) || $event['revision'] < 1 || $event['revision'] > self::MAX_REVISION) {
            throw new InvalidArgumentException('invalid_event_revision');
        }
        if (! is_string($event['aggregate_id']) || $event['aggregate_id'] === '') {
            throw new InvalidArgumentException('invalid_event_aggregate_id');
        }

        $scope = $event['scope'];
        if (! is_array($scope)) {
            throw new InvalidArgumentException('invalid_event_scope');
        }
        $scopeKeys = array_keys($scope);
        sort($scopeKeys);
        if (
            $scopeKeys !== ['id', 'owner', 'purpose', 'type']
            || $scope['type'] !== 'school'
            || $scope['owner'] !== 'school'
            || $scope['purpose'] !== 'showcase.public_card'
            || ! is_string($scope['id'])
            || $scope['id'] === ''
        ) {
            throw new InvalidArgumentException('invalid_event_scope_binding');
        }

        $payload = $event['payload'];
        if (! is_array($payload) || array_keys($payload) !== ['kind'] || $payload['kind'] !== 'school_card') {
            // Whole-envelope rejection: any display_name or private field inside event payload is rejected!
            throw new InvalidArgumentException('reference_only_event_payload_whitelist_violation');
        }
    }

    /**
     * Strict whole-envelope whitelist validation for Owner Read responses (Contract Section 3.2, N4, N8).
     *
     * @param  array<string, mixed>  $response
     * @return array{revision: int, state: string, display_name: ?string, expires_at: ?CarbonImmutable}
     */
    public function validateOwnerReadResponse(
        array $response,
        string $expectedOperationId,
        string $expectedPublicRef,
        int $expectedMinRevision,
        CarbonImmutable $now,
    ): array {
        $topKeys = array_keys($response);
        sort($topKeys);
        if ($topKeys !== ['data', 'operation_id', 'revision', 'status']) {
            throw new InvalidArgumentException('owner_read_envelope_whitelist_violation');
        }
        if ($response['operation_id'] !== $expectedOperationId || $response['status'] !== 'done') {
            throw new InvalidArgumentException('owner_read_operation_id_or_status_mismatch');
        }
        if (! is_int($response['revision']) || $response['revision'] < $expectedMinRevision || $response['revision'] > self::MAX_REVISION) {
            throw new InvalidArgumentException('owner_read_revision_invalid_or_stale');
        }

        $data = $response['data'];
        if (! is_array($data) || ($data['public_ref'] ?? '') !== $expectedPublicRef) {
            throw new InvalidArgumentException('owner_read_public_ref_mismatch');
        }

        $state = $data['state'] ?? '';
        if ($state === 'withdrawn') {
            $dataKeys = array_keys($data);
            sort($dataKeys);
            if ($dataKeys !== ['public_ref', 'state']) {
                throw new InvalidArgumentException('withdrawn_owner_response_must_not_contain_fields_or_expires_at');
            }

            return [
                'revision' => $response['revision'],
                'state' => 'withdrawn',
                'display_name' => null,
                'expires_at' => null,
            ];
        }

        if ($state !== 'published') {
            throw new InvalidArgumentException('owner_read_unknown_state');
        }

        $dataKeys = array_keys($data);
        sort($dataKeys);
        if ($dataKeys !== ['expires_at', 'fields', 'public_ref', 'state']) {
            throw new InvalidArgumentException('published_owner_response_data_whitelist_violation');
        }

        $fields = $data['fields'];
        if (! is_array($fields) || array_keys($fields) !== ['display_name'] || ! is_string($fields['display_name'])) {
            // Whole-message rejection: any extra field in fields is rejected before projection!
            throw new InvalidArgumentException('published_owner_response_fields_whitelist_violation');
        }

        $displayName = $fields['display_name'];
        $normalized = Normalizer::normalize($displayName, Normalizer::FORM_C);
        if ($normalized !== $displayName) {
            throw new InvalidArgumentException('owner_display_name_not_nfc');
        }
        $len = mb_strlen($displayName, 'UTF-8');
        if ($len < 1 || $len > 200 || preg_match('/[\x00-\x1F\x7F]/u', $displayName) === 1 || str_contains($displayName, '<') || str_contains($displayName, '>')) {
            throw new InvalidArgumentException('owner_display_name_invalid_text');
        }

        if (! is_string($data['expires_at'])) {
            throw new InvalidArgumentException('owner_expires_at_missing');
        }
        $expiresAt = CarbonImmutable::parse($data['expires_at']);
        if ($now->greaterThanOrEqualTo($expiresAt) || $expiresAt->greaterThan($now->addSeconds(self::MAX_TTL_SECONDS))) {
            throw new InvalidArgumentException('owner_expires_at_expired_or_exceeds_max_ttl');
        }

        return [
            'revision' => $response['revision'],
            'state' => 'published',
            'display_name' => $displayName,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $page
     */
    private function assertValidSnapshotOrChangesPage(array $page): void
    {
        if (! isset($page['entries']) || ! is_array($page['entries']) || count($page['entries']) > self::MAX_PAGE_LIMIT) {
            throw new InvalidArgumentException('invalid_or_oversized_snapshot_page');
        }
        foreach ($page['entries'] as $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException('invalid_snapshot_entry');
            }
            $keys = array_keys($entry);
            sort($keys);
            if ($keys !== ['public_ref', 'revision', 'state']) {
                throw new InvalidArgumentException('snapshot_entry_whitelist_violation');
            }
        }
    }

    private function checkSameRevisionConflict(
        string $publicRef,
        int $revision,
        string $eventName,
        string $payloadSha,
    ): string {
        $existing = PublicSchoolCardInbox::query()
            ->where('public_ref', $publicRef)
            ->where('revision', $revision)
            ->first();

        if ($existing === null) {
            return 'none';
        }
        if ($existing->payload_sha256 === $payloadSha && $existing->event_name === $eventName) {
            return 'duplicate';
        }

        return 'conflict';
    }

    private function recordInbox(
        string $schoolId,
        string $eventId,
        string $publicRef,
        int $revision,
        string $eventName,
        string $payloadSha,
        string $status,
    ): void {
        $existingById = PublicSchoolCardInbox::query()->where('event_id', $eventId)->first();
        if ($existingById !== null) {
            $existingById->status = $status;
            $existingById->save();

            return;
        }
        PublicSchoolCardInbox::query()->create([
            'school_id' => $schoolId,
            'event_id' => $eventId,
            'public_ref' => $publicRef,
            'revision' => $revision,
            'event_name' => $eventName,
            'payload_sha256' => $payloadSha,
            'status' => $status,
        ]);
    }

    private function findOrCreateActiveProjection(string $schoolId, string $publicRef): PublicSchoolCardProjection
    {
        /** @var PublicSchoolCardProjection|null $proj */
        $proj = PublicSchoolCardProjection::query()
            ->where('public_ref', $publicRef)
            ->where('active_generation', true)
            ->lockForUpdate()
            ->first();

        if ($proj !== null) {
            return $proj;
        }

        return PublicSchoolCardProjection::query()->create([
            'school_id' => $schoolId,
            'public_ref' => $publicRef,
            'generation' => 1,
            'state' => 'pending',
            'max_revision' => 0,
            'active_generation' => true,
        ]);
    }

    private function applyTombstoneToAllGenerations(string $schoolId, string $publicRef, int $revision): void
    {
        $projections = PublicSchoolCardProjection::query()
            ->where('public_ref', $publicRef)
            ->lockForUpdate()
            ->get();

        if ($projections->isEmpty()) {
            PublicSchoolCardProjection::query()->create([
                'school_id' => $schoolId,
                'public_ref' => $publicRef,
                'generation' => 1,
                'state' => 'withdrawn',
                'max_revision' => $revision,
                'tombstone_revision' => $revision,
                'cached_display_name' => null,
                'active_generation' => true,
            ]);

            return;
        }

        foreach ($projections as $proj) {
            $proj->state = 'withdrawn';
            $proj->max_revision = max($proj->max_revision, $revision);
            $proj->tombstone_revision = max((int) $proj->tombstone_revision, $revision);
            $proj->cached_display_name = null;
            $proj->save();
        }
    }

    private function quarantineCard(string $schoolId, string $publicRef, int $revision): void
    {
        $proj = $this->findOrCreateActiveProjection($schoolId, $publicRef);
        $proj->state = 'quarantined';
        $proj->conflict_quarantined = true;
        $proj->max_revision = max($proj->max_revision, $revision);
        $proj->cached_display_name = null;
        $proj->save();
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('showcase_public_card_external_io_inside_transaction_forbidden');
        }
    }
}
