<?php

declare(strict_types=1);

namespace Platform\Domain\Detectors;

use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\DataLifecycleRegistry;

final readonly class UncoveredPersonalDataDetector
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    /** @param list<class-string<Model>> $models
     * @return list<class-string<Model>> */
    public function models(array $models): array
    {
        return array_values(array_filter($models, function (string $model): bool {
            if ((new \ReflectionClass($model))->getAttributes(PersonalData::class) === []) {
                return false;
            }

            try {
                $this->registry->erasureFor(model: $model);

                return false;
            } catch (\LogicException) {
                return true;
            }
        }));
    }
}
