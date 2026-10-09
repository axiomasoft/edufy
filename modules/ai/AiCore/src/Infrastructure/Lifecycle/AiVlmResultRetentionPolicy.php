<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Sessions\Models\AiVlmResult;
use AiCore\Infrastructure\Lifecycle\Concerns\ReadsPlatformRetentionFloor;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use AiCore\Application\Ports\Platform\SettingsPort;

/** Пол 0 до вердикта P0.13: джоб выполняется и не удаляет строки. */
final readonly class AiVlmResultRetentionPolicy implements RetentionPolicy
{
    use ReadsPlatformRetentionFloor;

    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function model(): string
    {
        return AiVlmResult::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'privacy.ai_vlm_result_retention_days';
    }

    public function guards(): array
    {
        return ['platform_retention_floor'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.lifecycle.aivlmresultretentionpolicy.purge');
        $days = $this->floorDays(settings: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class));
        $result = new RetentionResult;
        $query = AiVlmResult::query();

        if ($days <= 0) {
            $result->candidates = $query->count();
            if ($result->candidates > 0) {
                $result->skip(reason: 'platform_retention_floor');
            }

            return $result;
        }

        $expired = $query->where(column: 'created_at', operator: '<', value: $at->subDays($days));
        $result->candidates = (clone $expired)->count();
        $deleted = $expired->delete();
        $result->purged = is_int($deleted) ? $deleted : 0;

        return $result;
    }
}
