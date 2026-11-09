<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Application\ChatTranscript\HumanAudience;
use ContentStudio\Application\Ports\Platform\ScopeLevelDescriptor;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolvedEntry;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\ValueObjects\KbContentEnvelope;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/** Current student read; never caches positive authority or returns an entire KB envelope. */
final readonly class ReadKbPassage
{
    public function __construct(
        private TenantContext $tenant,
        private HumanAudience $audience,
        private KbCandidateQuery $candidates,
        private KbReadAuthority $authority,
        private LegalPublicationGate $legal,
    ) {}

    /** @return array{status:string,passage:?array<string,mixed>} */
    public function read(string $actor, string $learner, string $class, string $topicId, string $entryId,
        int $sectionIndex, int $revision, #[SensitiveParameter] string $credential): array
    {
        $scope = $this->tenant->key();
        if (config('content.material.enabled') !== true || DB::transactionLevel() !== 0
            || $scope->type !== 'school' || $scope->id === null || ! Str::isUuid($entryId)
            || ! Str::isUuid($topicId) || $revision < 1 || $sectionIndex < 0
            || $sectionIndex > KbContentEnvelope::MAX_STUDENT_SECTION_INDEX) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $before = $this->audience->student($actor, $learner, $scope->id, $class, $credential);
        $entry = KbEntry::query()->find($entryId);
        if ($entry === null) {
            return $this->withoutText('missing');
        }
        if ($entry->topic_id !== $topicId || ! $this->eligible($entry, $before['context'], $before['levels'])) {
            return $this->withoutText('denied');
        }
        if (($status = $this->unavailableStatus($entry, $scope->id, $revision)) !== null) {
            return $this->withoutText($status);
        }
        $snapshot = $entry->getRawOriginal();

        // Finish external IO first; inheritance and final publication checks below are owner-local.
        $current = $this->audience->student($actor, $learner, $scope->id, $class, $credential);
        if ($current['proof'] !== $before['proof']) {
            return $this->withoutText('denied');
        }

        return DB::transaction(function () use ($current, $topicId, $entryId, $entry, $scope, $revision,
            $snapshot, $sectionIndex, $actor, $class): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $resolver = new KbResolver(new ObservedKbScopeLevels($current['levels']), $this->candidates);
            $effective = $resolver->resolve($topicId, $current['context']);
            if (! in_array($entryId, array_map(static fn (KbResolvedEntry $row): string => $row->entryId, $effective->entries), true)) {
                // A concurrent withdrawal may have removed the entry from the candidate set.
                return $this->withoutText($this->authority->withdrawn($entry, $scope->id) ? 'withdrawn' : 'denied');
            }
            $this->tenant->assertKey($scope);
            $latest = KbEntry::query()->find($entryId);
            if ($latest === null) {
                return $this->withoutText('missing');
            }
            if (($status = $this->unavailableStatus($latest, $scope->id, $revision)) !== null) {
                return $this->withoutText($status);
            }
            if ($latest->getRawOriginal() !== $snapshot) {
                return $this->withoutText('stale');
            }

            if (! is_array($latest->content['sections'] ?? null) || ! array_is_list($latest->content['sections'])) {
                return $this->withoutText('denied');
            }
            $envelope = KbContentEnvelope::fromArray($latest->content);
            $text = $envelope->studentPassage($sectionIndex);
            if ($text === null) {
                $section = $envelope->sections[$sectionIndex] ?? null;
                $empty = $envelope->schemaVersion === 1 && ($section['kind'] ?? null) === 'student_safe'
                    && is_string($section['body'] ?? null) && trim($section['body']) === '';

                return $this->withoutText($empty ? 'empty' : 'denied');
            }

            return ['status' => 'available', 'passage' => [
                'entry_id' => $latest->id, 'topic_id' => $latest->topic_id, 'version' => $latest->version,
                'material_revision' => $latest->material_revision, 'publication_basis_id' => $latest->published_basis_id,
                'source_id' => $latest->source_id, 'section_index' => $sectionIndex, 'text' => $text,
                'section_hash' => 'sha-256:'.hash('sha256', $text), 'observed_at' => now('UTC')->toIso8601String(),
                'rights' => ['decision' => 'allowed', 'actor_id' => $actor, 'school_id' => $scope->id,
                    'class_id' => $class, 'purpose' => 'lesson.read', 'audience_proof' => 'sha-256:'.$current['proof']],
            ]];
        });
    }

    /** @param list<ScopeLevelDescriptor> $levels */
    private function eligible(KbEntry $entry, KbContext $context, array $levels): bool
    {
        $age = $context->studentAge;
        if (($entry->age_min !== null || $entry->age_max !== null)
            && ($age === null || $entry->age_min === null || $entry->age_max === null
                || $age < $entry->age_min || $age > $entry->age_max)) {
            return false;
        }
        foreach ($levels as $level) {
            if ($level->carrierTable === $entry->scope_type) {
                return $entry->scope_type === null ? $entry->scope_id === null
                    : $entry->scope_id !== null && ($context->scopeIds[$level->key] ?? null) === $entry->scope_id;
            }
        }

        return false;
    }

    private function unavailableStatus(KbEntry $entry, string $school, int $revision): ?string
    {
        if ($entry->status === KbEntryStatus::Archived || $this->authority->withdrawn($entry, $school)) {
            return 'withdrawn';
        }
        if ($entry->status !== KbEntryStatus::Published) {
            return 'unpublished';
        }
        if ($entry->material_revision !== $revision) {
            return 'stale';
        }

        return $this->authority->allows($entry, $school) && $this->legal->isCleared($entry->id)->cleared
            ? null : 'denied';
    }

    /** @return array{status:string,passage:null} */
    private function withoutText(string $status): array
    {
        return ['status' => $status, 'passage' => null];
    }
}
