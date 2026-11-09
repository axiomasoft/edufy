<?php

declare(strict_types=1);

namespace Platform\Application\Erasure;

use Platform\Domain\Models\ErasureRequest;

final readonly class DetectOverdueRequests
{
    /** @return list<string> */
    public function execute(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Overdue request limit must be between 1 and 1000.');
        }

        /** @var list<string> $ids */
        $ids = ErasureRequest::query()->whereIn('status', ['received', 'in_progress', 'pending', 'blocked'])->where(column: 'sla_due_at', operator: '<', value: now())->orderBy('sla_due_at')->orderBy('id')->limit($limit)->pluck('id')->all();

        return $ids;
    }
}
