<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionClass;

final class PersonalDataCatalog
{
    /** @var list<class-string>|null */
    private static ?array $cached = null;

    /** @return list<class-string> */
    public static function models(): array
    {
        if (self::$cached !== null) {
            return self::$cached;
        }

        $declared = ServiceCatalog::models();
        $models = [];
        foreach ($declared as $class) {
            // Models of tables owned by a module of this application but declared by a third-party package
            // (e.g. AzGuard) are not this service's personal-data classes.
            if (! ServiceCatalog::ownsModule((string) strtok($class, '\\'))) {
                continue;
            }
            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                throw new LogicException("Invalid model {$class} in personal-data catalog.");
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || $reflection->getAttributes(PersonalData::class) === []) {
                continue;
            }

            $models[] = $class;
        }

        sort($models);
        self::$cached = $models;

        return self::$cached;
    }

    public static function reset(): void
    {
        self::$cached = null;
    }
}
