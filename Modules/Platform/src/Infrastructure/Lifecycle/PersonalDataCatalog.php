<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use App\Runtime\RuntimeSelection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Edufy\Kernel\Lifecycle\PersonalData;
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

        $selection = app(RuntimeSelection::class);
        $declared = $selection->receipt['composition']['profiles'][$selection->runtime()]['models'] ?? null;
        if (! is_array($declared) || ! array_is_list($declared)) {
            throw new LogicException('Personal-data discovery requires an explicit owner model catalog.');
        }
        $models = [];
        foreach ($declared as $class) {
            if (! is_string($class) || ! $selection->ownsModule(strtok($class, '\\'))
                || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                throw new LogicException('Foreign or invalid model in personal-data catalog.');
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
