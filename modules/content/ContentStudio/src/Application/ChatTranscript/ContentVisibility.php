<?php

declare(strict_types=1);

namespace ContentStudio\Application\ChatTranscript;

use ContentStudio\Application\Knowledge\KbCandidateQuery;
use ContentStudio\Application\Knowledge\KbReadAuthority;
use ContentStudio\Application\Knowledge\KbResolver;
use ContentStudio\Application\Knowledge\ObservedKbScopeLevels;
use ContentStudio\Contracts\KbResolvedEntry;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\ValueObjects\KbContentEnvelope;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Owner policy for a human section ref. No teacher-only section or model/client node is exported. */
final readonly class ContentVisibility
{
    public function __construct(private TenantContext $tenant, private HumanAudience $audience,
        private KbCandidateQuery $candidates, private KbReadAuthority $authority) {}

    /** @return array{visible:bool,revision:int,section_hash:?string,passage:?string} */
    public function read(string $actor, string $learner, string $class, string $entryId, int $section,
        ?int $requestedRevision, string $purpose, string $credential): array
    {
        $denied = ['visible' => false, 'revision' => 0, 'section_hash' => null, 'passage' => null];
        $scope = $this->tenant->key();

        if (config('content.transcript.enabled') !== true || DB::transactionLevel() !== 0
            || $scope->type !== 'school' || $scope->id === null
            || $section < 0 || $section > KbContentEnvelope::MAX_STUDENT_SECTION_INDEX
            || ! Str::isUuid($entryId)
            || ! in_array($purpose, ['transcript.export', 'transcript.display'], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $before = $this->audience->current($actor, $learner, $scope->id, $class, $credential);
        $entry = KbEntry::query()->find($entryId);

        if ($entry === null || $entry->status !== KbEntryStatus::Published || $entry->material_revision < 1
            || ($requestedRevision !== null && $entry->material_revision !== $requestedRevision)) {
            return $denied;
        }
        $snapshot = $entry->getRawOriginal();
        $envelope = KbContentEnvelope::fromArray($entry->content);
        $body = $envelope->studentPassage($section);

        if ($body === null) {
            return $denied;
        }
        // Complete external owner IO, then perform only local current selection/publication reads.
        $current = $this->audience->current($actor, $learner, $scope->id, $class, $credential);

        if ($current['proof'] !== $before['proof']) {
            return $denied;
        }
        $levels = new ObservedKbScopeLevels($current['levels']);
        $visibilityResolver = new KbResolver($levels, $this->candidates);
        $effective = $visibilityResolver->resolve($entry->topic_id, $current['context']);

        if (! in_array($entryId, array_map(static fn (KbResolvedEntry $row): string => $row->entryId, $effective->entries), true)) {
            return $denied;
        }
        $this->tenant->assertKey($scope);
        $latest = KbEntry::query()->find($entryId);

        if ($latest === null || $latest->getRawOriginal() !== $snapshot || ! $this->authority->allows($latest, $scope->id)) {
            return $denied;
        }

        return ['visible' => true, 'revision' => $latest->material_revision,
            'section_hash' => 'sha-256:'.hash('sha256', $body), 'passage' => $purpose === 'transcript.export' ? $body : null];
    }
}
