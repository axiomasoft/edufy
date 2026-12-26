<?php

declare(strict_types=1);

namespace Moderation\Application\Prescreen;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\Cache;

final readonly class PrescreenVerdictExtractor
{
    private const CACHE_PREFIX = 'moderation.prescreen.task.';

    /**
     * @param  array<string, mixed>  $input
     * @return array{verdict?: string, content_out?: string, case_id?: string, reasons?: list<string>, request_id?: string, labels?: list<string>, risk_tag?: string}
     */
    public function extract(string $taskId, array $input): array
    {
        $cached = Cache::store('central')->get(self::CACHE_PREFIX.$taskId);
        if (is_array($cached)) {
            $result = [];
            foreach (['verdict', 'content_out', 'case_id', 'request_id', 'risk_tag'] as $key) {
                if (is_string($cached[$key] ?? null)) {
                    $result[$key] = $cached[$key];
                }
            }
            if (is_array($cached['reasons'] ?? null)) {
                $result['reasons'] = ModelSnapshot::stringList($cached['reasons']);
            }
            if (is_array($cached['labels'] ?? null)) {
                $result['labels'] = ModelSnapshot::stringList($cached['labels']);
            }

            return $result;
        }

        return ['verdict' => 'hold'];
    }

    /** @param array<string, mixed> $payload */
    public function remember(string $taskId, array $payload): void
    {
        Cache::store('central')->put(self::CACHE_PREFIX.$taskId, $payload, now()->addHour());
    }
}
