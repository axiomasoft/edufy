<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use Illuminate\Support\Facades\DB;

final readonly class CatalogueLegalReport
{
    /** @return list<array{legal_status: string, source_count: int, published_entry_count: int}> */
    public function byLegalStatus(): array
    {
        $publishedCounts = DB::table('kb_entries')
            ->select('source_id', DB::raw('count(*) as published_entry_count'))
            ->where('status', KbEntryStatus::Published->value)
            ->whereNotNull('source_id')
            ->groupBy('source_id');

        return DB::table('kb_sources as s')
            ->leftJoinSub($publishedCounts, 'e', 'e.source_id', '=', 's.id')
            ->select('s.legal_status', DB::raw('count(*) as source_count'), DB::raw('coalesce(sum(e.published_entry_count), 0) as published_entry_count'))
            ->groupBy('s.legal_status')
            ->orderBy('s.legal_status')
            ->get()
            ->map(fn (object $row): array => [
                'legal_status' => (string) $row->legal_status,
                'source_count' => (int) $row->source_count,
                'published_entry_count' => (int) $row->published_entry_count,
            ])
            ->all();
    }

    public function violatingPublishedEntryCount(): int
    {
        return (int) DB::table('kb_entries as e')
            ->join('kb_sources as s', 's.id', '=', 'e.source_id')
            ->where('e.status', KbEntryStatus::Published->value)
            ->whereIn('s.source_type', ['soviet_textbook', 'modern_textbook', 'hybrid'])
            ->where('s.legal_status', '<>', KbLegalStatus::Approved->value)
            ->count();
    }
}
