<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Platform\Contracts\PersonalData;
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

        $models = [];
        foreach (File::allFiles(base_path('Modules')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $pathname = $file->getPathname();
            if (! str_contains($pathname, '/src/') || str_contains($pathname, '/tests/')) {
                continue;
            }

            $source = file_get_contents($pathname);
            if (! is_string($source) || ! str_contains($source, 'PersonalData')) {
                continue;
            }

            if (! preg_match('/namespace\s+([^;]+);/', $source, $namespace)) {
                continue;
            }

            $class = $namespace[1].'\\'.$file->getBasename('.php');
            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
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
