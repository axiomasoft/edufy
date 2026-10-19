<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Lifecycle;

use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolver;
use Illuminate\Database\Eloquent\Model;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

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

        OwnerAdmission::require('commerce.infrastructure.lifecycle.livesessionstudentsubjectresolver.subjectUserIds');

        return $this->stringIds(MktPurchase::query()
            ->where('listing_id', $model->listing_id)
            ->whereNotNull('paid_at')
            ->pluck('student_id')
            ->unique()
            ->values());
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    private function stringIds(iterable $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new \LogicException('Student id must be a string.');
            }
            $ids[] = $value;
        }

        return $ids;
    }
}
