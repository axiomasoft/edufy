<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Infrastructure\Lifecycle\Concerns\ReadsPlatformRetentionFloor;
use Carbon\CarbonImmutable;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use AiCore\Application\Ports\Platform\SettingsPort;

/** Пол 0 до вердикта P0.13: джоб выполняется и не удаляет строки. */
final readonly class AiSessionRetentionPolicy implements RetentionPolicy
{
    use ReadsPlatformRetentionFloor;

    public function __construct(
        private SettingsPort|false|null $settings = null,
        private DataLifecycleRegistry|false|null $registry = null,
    ) {}

    public function model(): string
    {
        return AiSession::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'privacy.ai_session_retention_days';
    }

    public function guards(): array
    {
        return ['platform_retention_floor'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.lifecycle.aisessionretentionpolicy.purge');
        $days = $this->floorDays(settings: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class));
        $result = new RetentionResult;

        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \AiCore\Application\Ports\Platform\DataLifecycleRegistry::class)->forEachContext(function () use ($at, $days, $result): void {
            $query = AiSession::query();
            if ($days <= 0) {
                $count = (clone $query)->count();
                $result->candidates += $count;
                if ($count > 0) {
                    $result->skip(reason: 'platform_retention_floor');
                }

                return;
            }

            $expired = $query->where(column: 'created_at', operator: '<', value: $at->subDays($days));
            $result->candidates += (clone $expired)->count();
            $deleted = $expired->delete();
            $result->purged += is_int($deleted) ? $deleted : 0;
        });

        return $result;
    }
}
