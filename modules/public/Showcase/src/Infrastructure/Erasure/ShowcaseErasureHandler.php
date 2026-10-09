<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Erasure;

use App\Runtime\CompositionManifest;
use Closure;
use Platform\Contracts\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Showcase\Domain\Models\EnrollmentRequest;

final readonly class ShowcaseErasureHandler implements ErasureHandler
{
    private Closure $registryResolver;

    public function __construct(?Closure $registryResolver = null)
    {
        $this->registryResolver = $registryResolver ?? static fn () => app()->make(DataLifecycleRegistry::class);
    }

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        app(CompositionManifest::class)->requireCapability('public.showcase.erasure_execution');

        $registry = ($this->registryResolver)();
        $counts = ['anonymized' => 0];

        $registry->forEachContext(operation: function () use ($subjectUserId, &$counts): void {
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
