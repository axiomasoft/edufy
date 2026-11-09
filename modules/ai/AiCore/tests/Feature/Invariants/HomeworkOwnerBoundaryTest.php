<?php

declare(strict_types=1);

use AiCore\Contracts\HomeworkIntegrityScan;
use AiCore\Infrastructure\Detectors\AtomicHomeworkMarkDetector;
use AiCore\Infrastructure\Detectors\WithdrawnSubjectActiveRunDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\QueryException;

it('exposes the missing withdrawal owner contract and refuses the unbound Journal scans', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $capability = 'ai.infrastructure.detectors.withdrawnsubjectactiverundetector.taskIds';
        // This is negative boundary evidence, not a native replacement for the historical withdrawal predicates.
        expect(ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['available'])->toBeTrue();
        try {
            app(WithdrawnSubjectActiveRunDetector::class)->taskIds();
            test()->fail('Legacy foreign scan unexpectedly had access to Journal storage.');
        } catch (QueryException $error) {
            expect($error->getCode())->toBe('42P01')
                ->and($error->getMessage())->toContain('relation "jrn_submissions" does not exist')
                ->and($error->getSql())->toContain('from "jrn_submissions" as "submission"');
        }
        expect(fn () => app(AtomicHomeworkMarkDetector::class)->submissionIds())
            ->toThrow(BindingResolutionException::class, HomeworkIntegrityScan::class)
            ->and(fn () => app(AtomicHomeworkMarkDetector::class)->markIds())
            ->toThrow(BindingResolutionException::class, HomeworkIntegrityScan::class);
    });
});
