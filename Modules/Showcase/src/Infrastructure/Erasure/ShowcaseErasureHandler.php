<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Erasure;

use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;
use Showcase\Domain\Models\EnrollmentRequest;

final readonly class ShowcaseErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = ['anonymized' => 0];

        $this->registry->forEachContext(operation: function () use ($subjectUserId, &$counts): void {
            $counts['anonymized'] += EnrollmentRequest::query()
                ->where('student_user_id', $subjectUserId)
                ->update([
                    'parent_name' => '[erased]',
                    'phone' => '',
                    'email' => null,
                    'comment' => null,
                    'student_user_id' => null,
                ]);
        });

        return new ErasureReport(action: 'anonymize', counts: $counts);
    }
}
