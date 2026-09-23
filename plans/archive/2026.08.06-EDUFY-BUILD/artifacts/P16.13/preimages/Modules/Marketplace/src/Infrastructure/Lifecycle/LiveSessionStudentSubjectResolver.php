<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Lifecycle;

use Illuminate\Database\Eloquent\Model;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Domain\Market\Models\MktPurchase;
use Platform\Contracts\PersonalDataSubjectResolver;

/** Resolves paid students for a live session via listing purchases (inv. 101 / erasure contour). */
final readonly class LiveSessionStudentSubjectResolver implements PersonalDataSubjectResolver
{
    public function key(): string
    {
        return 'mkt_live_session_students';
    }

    /** @return list<string> user ids */
    public function subjectUserIds(Model $model): array
    {
        if (! $model instanceof MktLiveSession) {
            return [];
        }

        return MktPurchase::query()
            ->where('listing_id', $model->listing_id)
            ->whereNotNull('paid_at')
            ->pluck('student_id')
            ->unique()
            ->values()
            ->all();
    }
}
