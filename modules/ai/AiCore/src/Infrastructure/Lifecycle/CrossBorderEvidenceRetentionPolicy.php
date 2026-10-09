<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Illuminate\Database\Eloquent\Model;

/** Доказательная база проверки трансграничной передачи удерживается, а не вычищается джобом. */
final readonly class CrossBorderEvidenceRetentionPolicy implements RetentionPolicy
{
    public const string BASIS = 'D150: доказательная база проверки трансграничной передачи; автоматическое удаление запрещено.';

    /** @param class-string<Model> $modelClass */
    public function __construct(private string $modelClass) {}

    public function model(): string
    {
        return $this->modelClass;
    }

    public function mechanism(): string
    {
        return 'retain';
    }

    public function settingKey(): string
    {
        return '';
    }

    public function guards(): array
    {
        return [self::BASIS];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        $result = new RetentionResult;
        $result->candidates = $this->modelClass::query()->count();
        if ($result->candidates > 0) {
            $result->skip(reason: 'cross_border_evidence_retain');
        }

        return $result;
    }
}
