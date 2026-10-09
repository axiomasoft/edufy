<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Isolation;

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Support\Facades\File;
use ReflectionClass;

/** Explicit isolation perimeter for billing B2C holders and personal-data carriers (inv. 80). */
final class BillingPerimeterModelList
{
    /** @var list<class-string>|null */
    private static ?array $cached = null;

    /** @return list<class-string> */
    private static function explicitModels(): array
    {
        return [
            CreditAccount::class,
            Invoice::class,
            Payment::class,
        ];
    }

    /** @return list<string> */
    public static function b2cHolderTypes(): array
    {
        return ['users', 'Identity\\Domain\\Models\\User'];
    }

    /** @return list<class-string> */
    public static function models(): array
    {
        OwnerAdmission::require('commerce.infrastructure.isolation.billingperimetermodellist.models');
        if (self::$cached !== null) {
            return self::$cached;
        }

        $discovered = [];
        foreach (File::allFiles(base_path('modules/commerce/Billing')) as $file) {
            if (! str_contains($file->getPathname(), '/src/Domain/Models/') || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (! is_string($source) || ! preg_match('/namespace\s+([^;]+);/', $source, $namespace)) {
                continue;
            }
            $class = $namespace[1].'\\'.$file->getBasename('.php');
            if (! class_exists($class)) {
                continue;
            }
            if ((new ReflectionClass($class))->getAttributes(PersonalData::class) === []) {
                continue;
            }
            $discovered[] = $class;
        }

        self::$cached = array_values(array_unique([...self::explicitModels(), ...$discovered]));

        return self::$cached;
    }

    /** @return list<string> */
    public static function scanForViolations(string $source): array
    {
        $violations = [];
        foreach (self::models() as $model) {
            $short = class_basename($model);
            if (preg_match('/\b'.preg_quote($short, '/').'\b/', $source) === 1
                || str_contains($source, $model)) {
                $violations[] = $model;
            }
        }

        return $violations;
    }
}
