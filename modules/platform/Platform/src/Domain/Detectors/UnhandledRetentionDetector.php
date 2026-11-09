<?php

declare(strict_types=1);

namespace Platform\Domain\Detectors;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\DataLifecycleRegistry;

final readonly class UnhandledRetentionDetector
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    public function idsOlderThan(string $modelClass, CarbonImmutable $before): array
    {
        try {
            $this->registry->policyFor(model: $modelClass);

            return [];
        } catch (\LogicException) {
            $ids = [];
            foreach ($modelClass::query()
                ->where('created_at', '<', $before)
                ->orderBy('created_at')
                ->orderBy('id')
                ->pluck('id')
                ->all() as $id) {
                if (is_string($id)) {
                    $ids[] = $id;
                }
            }

            return $ids;
        }
    }
}
