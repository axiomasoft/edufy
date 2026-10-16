<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class PublishedWithoutEntitlementDetector
{
    public function __construct(private EntitlementPort|false|null $entitlements = null, private TenantContext|false|null $tenant = null) {}

    /** @return list<string> */
    public function recommendationIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.publishedwithoutentitlementdetector.recommendationIds');

        return $this->publishedIds(model: AiRecommendation::class, statusColumn: 'status', agentCode: 'recommendations');
    }

    /** @return list<string> */
    public function lessonSummaryIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.publishedwithoutentitlementdetector.lessonSummaryIds');

        return $this->publishedIds(model: AiLessonSummary::class, statusColumn: 'visibility_status', agentCode: 'lesson_summary');
    }

    /** @param class-string<AiRecommendation|AiLessonSummary> $model @return list<string> */
    private function publishedIds(string $model, string $statusColumn, string $agentCode): array
    {
        $ids = ModelSnapshot::stringList($model::query()->where($statusColumn, 'published')->orderBy('id')->pluck('id')->all());
        if ($ids === []) {
            return [];
        }
        $scope = OwnerAdmission::resolve($this->tenant, TenantContext::class)->key();
        if ($scope->type !== 'school') {
            throw new CapabilityUnavailable('ai.commerce.entitlement_port.isAgentEnabled', 'commerce', 'explicit_school_required');
        }

        // Current money authority belongs to Commerce. Missing/unanswered owner facts fail the audit;
        // a local registry default is neither a grant nor proof that a current grant was withdrawn.
        return OwnerAdmission::resolve($this->entitlements, EntitlementPort::class)->isAgentEnabled(schoolId: $scope->id, agentCode: $agentCode) ? [] : $ids;
    }
}
