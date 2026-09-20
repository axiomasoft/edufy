<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Erasure;

use Analytics\Domain\Models\ParentDigest;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ParentDigestErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = ['anonymized' => 0];

        $this->registry->forEachContext(operation: function () use ($subjectUserId, &$counts): void {
            $counts['anonymized'] += ModelSnapshot::intFromScalar(
                ParentDigest::query()
                    ->where('parent_id', $subjectUserId)
                    ->delete(),
            );
        });

        return new ErasureReport(action: 'anonymize', counts: $counts);
    }
}
