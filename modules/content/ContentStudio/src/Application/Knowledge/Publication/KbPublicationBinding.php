<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Application\Ports\School\ClassDirectory;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbRevisionWithdrawal;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Two phases: durable exact request and remote IO, then a fenced, SQL-only named transition. */
final readonly class KbPublicationBinding
{
    public function __construct(private PublicationPrescreen $prescreen, private ClassDirectory $classes, private TenantContext $tenant) {}

    public function prepare(string $entryId, bool $publishing = false): KbPrescreenOutcome
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('KB prescreen IO requires no caller transaction.');
        }
        $tenant = $this->tenant->key();
        $entry = KbEntry::query()->findOrFail($entryId);
        $expected = $publishing ? KbEntryStatus::PendingModeration : KbEntryStatus::Draft;
        if ($entry->status !== $expected) {
            throw new LogicException('Ребро недоступно из текущего состояния.');
        }
        $school = $this->school($entry);
        $this->assertScope($school);
        $body = self::body(ModelSnapshot::encode($entry));
        $revision = $entry->material_revision;
        $basis = DB::transaction(function () use ($entryId, $body, $revision, $school, $expected): KbPublicationBasis {
            $locked = KbEntry::query()->lockForUpdate()->findOrFail($entryId);
            if ($locked->status !== $expected || $locked->material_revision !== $revision || self::body(ModelSnapshot::encode($locked)) !== $body) {
                throw new LogicException('KB material changed before prescreen.');
            }
            $basis = KbPublicationBasis::query()->where('entry_id', $entryId)->where('object_revision', $revision)->first();
            if ($basis !== null) {
                if ($basis->school_id !== $school || ($basis->request['snapshot']['body'] ?? null) !== $body) {
                    throw new LogicException('KB prescreen scope or material binding changed.');
                }

                return $basis;
            }
            $min = $locked->age_min;
            $max = $locked->age_max;
            $age = $min === null || $max === null ? 'unknown' : ($min < 13 ? 'child' : ($min < 18 ? 'teen' : 'adult'));

            return KbPublicationBasis::query()->create([
                'entry_id' => $entryId, 'object_revision' => $revision, 'school_id' => $school,
                'request' => [
                    'owner' => 'content', 'object_type' => 'kb_entry', 'object_id' => $entryId,
                    'object_revision' => $revision, 'content_hash' => hash('sha256', $body), 'snapshot' => ['body' => $body],
                    'age_band' => $age, 'surface' => 'unknown', 'minor_surface' => $age !== 'adult', 'school_id' => $school,
                ],
            ])->refresh();
        });
        // Status is metadata only. It selects a confirmation intent, never authorizes exposure.
        // The original operation remains exactly replayable while its verdict revision is unchanged.
        // A human completion changes Moderation's authorization binding: confirm the identical material
        // with a separate stable operation instead of replaying the now-forbidden old command.
        $operationId = $basis->id;
        if ($basis->prescreen_id !== null) {
            $metadata = $this->prescreen->status($basis->prescreen_id, $school);
            $this->assertCurrent($metadata, $revision);
            if (array_key_exists('content_out', $metadata) || $metadata['prescreen_id'] !== $basis->prescreen_id) {
                throw $this->unavailable();
            }
            if ($metadata['revision'] !== $basis->request_verdict_revision) {
                $operationId = $this->confirmationId($basis->id, $metadata);
            }
        }
        $result = $this->prescreen->request($basis->request, $operationId);
        if ($tenant != $this->tenant->key() || $this->school($entry) !== $school) {
            throw new LogicException('KB prescreen context changed during IO.');
        }
        $this->assertScope($school);
        $this->assertCurrent($result, $revision);
        // Keep observed request identity even if the later local transition rolls back.
        // This is remote custody only; accepted verdict fields still commit with the named transition.
        $basis = DB::transaction(function () use ($basis, $result): KbPublicationBasis {
            $stored = KbPublicationBasis::query()->lockForUpdate()->findOrFail($basis->id);
            if ($stored->prescreen_id !== null && $stored->prescreen_id !== $result['prescreen_id']) {
                throw $this->unavailable();
            }
            if ($stored->prescreen_id === null) {
                $stored->forceFill(['prescreen_id' => $result['prescreen_id'], 'request_verdict_revision' => $result['revision']])->save();
            }

            return $stored;
        });
        if (($result['verdict'] ?? null) === 'held') {
            return KbPrescreenOutcome::hold(is_string($result['held_id'] ?? null) ? $result['held_id'] : null, basis: $basis);
        }
        if (($result['complete'] ?? null) !== true) {
            throw $this->unavailable();
        }
        if (($result['verdict'] ?? null) === 'rejected') {
            return KbPrescreenOutcome::reject(['prescreen_rejected'], $basis);
        }
        if (($result['verdict'] ?? null) !== 'allowed' || (isset($result['content_out']) && $result['content_out'] !== $body)) {
            throw $this->unavailable();
        }
        $status = $this->prescreen->status($result['prescreen_id'], $school);
        foreach (['prescreen_id', 'verdict', 'status', 'complete', 'current', 'object_revision', 'policy_version', 'revision'] as $key) {
            if (($status[$key] ?? null) !== $result[$key]) {
                throw $this->unavailable();
            }
        }
        if (array_key_exists('content_out', $status) || $tenant != $this->tenant->key() || $this->school($entry) !== $school) {
            throw $this->unavailable();
        }

        return KbPrescreenOutcome::pending($basis, $result);
    }

    /** @param array<string, mixed> $snapshot */
    public function matches(array $snapshot, ?KbPrescreenOutcome $outcome): bool
    {
        $basis = $outcome?->basis;
        if ($basis === null || $basis->entry_id !== ($snapshot['id'] ?? null)
            || $basis->object_revision !== ($snapshot['material_revision'] ?? null)
            || ($basis->request['snapshot']['body'] ?? null) !== self::body($snapshot)) {
            return false;
        }
        $this->assertScope($basis->school_id);

        return true;
    }

    public function accept(KbPrescreenOutcome $outcome): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('KB acceptance requires the local publication transaction.');
        }
        $basis = KbPublicationBasis::query()->lockForUpdate()->findOrFail($outcome->basis?->id);
        if (KbRevisionWithdrawal::query()->where('basis_id', $basis->id)->exists()) {
            throw new LogicException('KB revision has been authoritatively withdrawn.');
        }
        $result = $outcome->result;
        if ($basis->verdict_id !== null && ($basis->verdict_id !== $result['prescreen_id']
            || $basis->policy_version !== $result['policy_version'] || $basis->verdict_revision > $result['revision'])) {
            throw new LogicException('KB accepted verdict binding changed.');
        }
        $basis->forceFill([
            'verdict_id' => $result['prescreen_id'], 'policy_version' => $result['policy_version'],
            'verdict_revision' => $result['revision'], 'accepted_at' => $basis->getAttribute('accepted_at') ?? now('UTC'),
        ])->save();

        return $basis->id;
    }

    /** Owner-local exact lookup for the revision-withdrawal consumer; does not authorize a withdrawal itself. */
    public function accepted(string $owner, string $verdictId, int $objectRevision, ?string $schoolId): ?KbPublicationBasis
    {
        $this->assertScope($schoolId);

        return KbPublicationBasis::query()->where('owner', $owner)->where('verdict_id', $verdictId)
            ->where('object_revision', $objectRevision)->where('school_id', $schoolId)->first();
    }

    /** @param array<string, mixed> $snapshot */
    public static function body(array $snapshot): string
    {
        $material = [];
        foreach (['topic_id', 'source_id', 'scope_type', 'scope_id', 'age_min', 'age_max', 'mode', 'content'] as $key) {
            $material[$key] = $snapshot[$key] ?? null;
        }

        return json_encode(self::canonical($material), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function canonical(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }

    private function school(KbEntry $entry): ?string
    {
        return match ($entry->scope_type) {
            'org_schools' => $entry->scope_id,
            'org_classes' => $this->classes->schoolIdOfClass($entry->scope_id) ?? throw new LogicException('KB class school unavailable.'),
            default => null,
        };
    }

    private function assertScope(?string $school): void
    {
        if ($this->tenant->key()->storedId() !== $school) {
            throw new LogicException('KB prescreen school must match the current tenant.');
        }
    }

    /** @param array<string, mixed> $result */
    private function assertCurrent(array $result, int $revision): void
    {
        if (! is_string($result['prescreen_id'] ?? null) || ! Str::isUuid($result['prescreen_id'])
            || ($result['object_revision'] ?? null) !== $revision || ($result['current'] ?? null) !== true
            || ($result['status'] ?? null) !== 'active' || ! is_int($result['policy_version'] ?? null) || $result['policy_version'] < 1
            || ! is_int($result['revision'] ?? null) || $result['revision'] < 1) {
            throw $this->unavailable();
        }
    }

    /** RFC 9562 UUIDv5: one reproducible confirmation command per observed verdict revision/policy.
     * @param  array<string, mixed>  $metadata
     */
    private function confirmationId(string $basisId, array $metadata): string
    {
        $bytes = hash('sha1', hex2bin(str_replace('-', '', $basisId)).json_encode([
            'kb.prescreen.confirm', $metadata['prescreen_id'], $metadata['revision'], $metadata['policy_version'],
        ], JSON_THROW_ON_ERROR), true);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex(substr($bytes, 0, 16));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    private function unavailable(): CapabilityUnavailable
    {
        return new CapabilityUnavailable('content.moderation.prescreen', 'moderation', 'incomplete_stale_edited_or_wrong_binding');
    }
}
