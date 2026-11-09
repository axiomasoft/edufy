<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;

/** Reads the literal table declared on an Eloquent model. */
final class ModelTableNames
{
    public function nameOf(string $class): ?string
    {
        if (! class_exists($class)) {
            return null;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isSubclassOf(Model::class)) {
            return null;
        }

        foreach ($reflection->getAttributes(Table::class) as $attribute) {
            $arguments = $attribute->getArguments();
            $name = $arguments['name'] ?? $arguments[0] ?? null;

            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        $table = $reflection->getDefaultProperties()['table'] ?? null;

        return is_string($table) && $table !== '' ? $table : null;
    }
}
