<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Erasure;

use Carbon\CarbonImmutable;
use Platform\Contracts\ErasureReviewSource;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Models\ErasureRequest;

final readonly class ErasureReviewReader implements ErasureReviewSource
{
    public function requests(string $studentId): array
    {
        $rows = [];
        foreach (ErasureRequest::query()->where('subject_user_id', $studentId)->where('status', '!=', ErasureStatus::Rejected)->get() as $request) {
            $at = $request->getAttribute('requested_at');
            if ($at instanceof CarbonImmutable) {
                $rows[] = ['id' => $request->id, 'requested_at' => $at->toAtomString()];
            }
        }

        return $rows;
    }
}
