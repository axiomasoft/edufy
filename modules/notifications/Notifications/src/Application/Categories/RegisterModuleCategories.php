<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Contracts\CategoryRegistrar;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Application\Ports\Platform\ModuleCatalog;

final readonly class RegisterModuleCategories
{
    public function __construct(private ModuleCatalog|false|null $modules = null, private CategoryRegistry|false|null $registry = null) {}

    public function register(): void
    {
        NotificationsAdmission::require('notifications.categories.synchronize');
        foreach (NotificationsAdmission::resolve($this->modules, \Notifications\Application\Ports\Platform\ModuleCatalog::class)->modules() as $module) {
            $class = $module['namespace'].'Infrastructure\\Notifications\\RegisterCategories';
            if (is_subclass_of($class, CategoryRegistrar::class)) {
                $registrar = app($class);
                if (! $registrar instanceof CategoryRegistrar) {
                    throw new \LogicException('Category registrar must implement its public contract.');
                }
                $registrar->register(registry: NotificationsAdmission::resolve($this->registry, \Notifications\Contracts\CategoryRegistry::class));
            }
        }
    }
}
