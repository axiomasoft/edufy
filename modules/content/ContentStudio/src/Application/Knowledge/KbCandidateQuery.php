<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;

final class KbCandidateQuery
{
    /** @return Collection<int, KbEntry> */
    public function publishedForTopic(string $topicId, ?int $studentAge, ?string $schoolId = null): Collection
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.kbcandidatequery.publishedForTopic', 'content');

        $entries = KbEntry::query()
            ->where('topic_id', $topicId)
            ->where('status', KbEntryStatus::Published)
            ->where(function (EloquentBuilder $query) use ($studentAge): void {
                if ($studentAge === null) {
                    $query->whereNull('age_min')->whereNull('age_max');

                    return;
                }

                $query->where(function (EloquentBuilder $query): void {
                    $query->whereNull('age_min')->whereNull('age_max');
                })->orWhere(function (EloquentBuilder $query) use ($studentAge): void {
                    $query->where('age_min', '<=', $studentAge)->where('age_max', '>=', $studentAge);
                });
            });
        if ($schoolId !== null) {
            $entries->where(function (EloquentBuilder $query) use ($schoolId): void {
                $query->whereNull('scope_type')
                    ->orWhere('scope_type', '!=', 'org_schools')
                    ->orWhere(function (EloquentBuilder $query) use ($schoolId): void {
                        $query->where('scope_type', 'org_schools')->where('scope_id', $schoolId);
                    });
            });
        }

        return $entries
            ->get()
            ->filter(fn (KbEntry $entry): bool => app(KbReadAuthority::class)->allows($entry, $schoolId)
                && app(LegalPublicationGate::class)->isCleared($entry->id)->cleared)
            ->values();
    }
}
