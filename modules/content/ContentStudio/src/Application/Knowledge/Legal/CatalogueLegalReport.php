<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class CatalogueLegalReport
{
    /** @return list<array{legal_status: string, source_count: int, published_entry_count: int}> */
    public function byLegalStatus(): array
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.legal.cataloguelegalreport.byLegalStatus', 'content');
        $publishedCounts = DB::table('kb_entries')
            ->select('source_id', DB::raw('count(*) as published_entry_count'))
            ->where('status', KbEntryStatus::Published->value)
            ->whereNotNull('source_id')
            ->groupBy('source_id');

        return array_values(DB::table('kb_sources as s')
            ->leftJoinSub($publishedCounts, 'e', 'e.source_id', '=', 's.id')
            ->select('s.legal_status', DB::raw('count(*) as source_count'), DB::raw('coalesce(sum(e.published_entry_count), 0) as published_entry_count'))
            ->groupBy('s.legal_status')
            ->orderBy('s.legal_status')
            ->get()
            ->map(function (object $row): array {
                if (! isset($row->legal_status) || ! is_string($row->legal_status)) {
                    throw new \LogicException('Legal catalogue aggregate returned an invalid status.');
                }

                return [
                    'legal_status' => $row->legal_status,
                    'source_count' => $this->aggregateInt($row->source_count ?? null),
                    'published_entry_count' => $this->aggregateInt($row->published_entry_count ?? null),
                ];
            })
            ->all());
    }

    public function violatingPublishedEntryCount(): int
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.legal.cataloguelegalreport.violatingPublishedEntryCount', 'content');

        return (int) DB::table('kb_entries as e')
            ->join('kb_sources as s', 's.id', '=', 'e.source_id')
            ->where('e.status', KbEntryStatus::Published->value)
            ->whereIn('s.source_type', ['soviet_textbook', 'modern_textbook', 'hybrid'])
            ->where('s.legal_status', '<>', KbLegalStatus::Approved->value)
            ->count();
    }

    private function aggregateInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new \LogicException('Legal catalogue aggregate returned a non-integer count.');
    }
}
