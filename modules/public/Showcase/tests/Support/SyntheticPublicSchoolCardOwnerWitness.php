<?php

declare(strict_types=1);

namespace Showcase\Tests\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;
use Showcase\Contracts\PublicSchoolCardOwnerPort;

/**
 * Synthetic witness for P03 (I25) Showcase -> SchoolOrg public card owner port.
 */
final class SyntheticPublicSchoolCardOwnerWitness implements PublicSchoolCardOwnerPort
{
    /** @var array<string, array{school_id: string, state: string, revision: int, display_name: ?string, expires_at: string, extra_fields?: array<string, mixed>, raw_override?: array<string, mixed>}> */
    public array $cards = [];

    /** @var list<array{public_ref: string, revision: int, state: string}> */
    public array $snapshotEntries = [];

    /** @var list<array{public_ref: string, revision: int, state: string}> */
    public array $changeEntries = [];

    public string $generation = 'gen-1';

    public int $snapshotRevision = 1;

    public bool $failWithTimeout = false;

    public bool $expireCursorOnPage2 = false;

    public int $snapshotCalls = 0;

    public function putPublishedCard(
        string $schoolId,
        string $publicRef,
        int $revision,
        string $displayName,
        CarbonImmutable $expiresAt,
        array $extraFields = [],
    ): void {
        $this->cards[$publicRef] = [
            'school_id' => $schoolId,
            'state' => 'published',
            'revision' => $revision,
            'display_name' => $displayName,
            'expires_at' => $expiresAt->utc()->format('Y-m-d\TH:i:s\Z'),
            'extra_fields' => $extraFields,
        ];
    }

    public function putWithdrawnCard(string $schoolId, string $publicRef, int $revision, bool $injectForbiddenFields = false): void
    {
        $raw = null;
        if ($injectForbiddenFields) {
            $raw = [
                'status' => 'done',
                'revision' => $revision,
                'data' => [
                    'public_ref' => $publicRef,
                    'state' => 'withdrawn',
                    'fields' => ['display_name' => 'Should Not Be Here'],
                ],
            ];
        }
        $this->cards[$publicRef] = [
            'school_id' => $schoolId,
            'state' => 'withdrawn',
            'revision' => $revision,
            'display_name' => null,
            'expires_at' => '',
            'raw_override' => $raw,
        ];
    }

    public function read(
        string $schoolId,
        string $publicRef,
        int $expectedRevision,
        string $operationId,
        string $caller = 'public',
        array $extraPayload = [],
    ): array {
        if ($this->failWithTimeout) {
            throw new RuntimeException('owner_read_timeout');
        }
        if ($caller !== 'public' || $extraPayload !== []) {
            throw new InvalidArgumentException('forbidden_caller_or_extra_payload');
        }
        $card = $this->cards[$publicRef] ?? null;
        if ($card === null) {
            throw new InvalidArgumentException('not_found');
        }
        if ($card['school_id'] !== $schoolId) {
            throw new InvalidArgumentException('forbidden_cross_school');
        }

        if (isset($card['raw_override']) && is_array($card['raw_override'])) {
            return ['operation_id' => $operationId, ...$card['raw_override']];
        }

        if ($card['state'] === 'withdrawn') {
            return [
                'operation_id' => $operationId,
                'status' => 'done',
                'revision' => $card['revision'],
                'data' => [
                    'public_ref' => $publicRef,
                    'state' => 'withdrawn',
                ],
            ];
        }

        if ($expectedRevision < $card['revision']) {
            throw new InvalidArgumentException('stale_revision');
        }

        $fields = ['display_name' => (string) $card['display_name'], ...($card['extra_fields'] ?? [])];

        return [
            'operation_id' => $operationId,
            'status' => 'done',
            'revision' => $card['revision'],
            'data' => [
                'public_ref' => $publicRef,
                'state' => 'published',
                'expires_at' => $card['expires_at'],
                'fields' => $fields,
            ],
        ];
    }

    public function snapshot(
        string $schoolId,
        ?string $cursor = null,
        int $limit = 100,
        string $caller = 'public',
    ): array {
        $this->snapshotCalls++;
        if ($cursor !== null && $this->expireCursorOnPage2 && $this->snapshotCalls === 2) {
            throw new InvalidArgumentException('cursor_expired_restart_snapshot_required');
        }
        $offset = $cursor !== null ? (int) $cursor : 0;
        $slice = array_slice($this->snapshotEntries, $offset, $limit);
        $nextOffset = $offset + count($slice);
        $nextCursor = $nextOffset < count($this->snapshotEntries) ? (string) $nextOffset : null;

        return [
            'generation' => $this->generation,
            'snapshot_revision' => $this->snapshotRevision,
            'entries' => $slice,
            'next_cursor' => $nextCursor,
        ];
    }

    public function changes(
        string $schoolId,
        string $generation,
        int $afterRevision,
        ?string $cursor = null,
        int $limit = 100,
        string $caller = 'public',
    ): array {
        return [
            'generation' => $this->generation,
            'entries' => $this->changeEntries,
            'next_cursor' => null,
        ];
    }
}
