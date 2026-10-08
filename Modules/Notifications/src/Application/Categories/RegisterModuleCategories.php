<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Notifications\Contracts\CategoryRegistrar;
use Notifications\Contracts\CategoryRegistry;
use Platform\Contracts\ModuleCatalog;

final readonly class RegisterModuleCategories
{
    public function __construct(private ModuleCatalog $modules, private CategoryRegistry $registry) {}

    public function register(): void
    {
        foreach ($this->modules->modules() as $module) {
            $class = $module['namespace'].'Infrastructure\\Notifications\\RegisterCategories';
            if (is_subclass_of($class, CategoryRegistrar::class)) {
                $registrar = app($class);
                if (! $registrar instanceof CategoryRegistrar) {
                    throw new \LogicException('Category registrar must implement its public contract.');
                }
                $registrar->register(registry: $this->registry);
            }
        }
    }
}
