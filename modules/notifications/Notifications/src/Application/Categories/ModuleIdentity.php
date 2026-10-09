<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Application\Ports\Platform\ModuleCatalog;

final readonly class ModuleIdentity
{
    public function __construct(private ModuleCatalog|false|null $modules = null) {}

    public function caller(): string
    {
        NotificationsAdmission::require('notifications.categories.producer_identity');
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            foreach (NotificationsAdmission::resolve($this->modules, \Notifications\Application\Ports\Platform\ModuleCatalog::class)->modules() as $module) {
                if ($module['name'] === 'Notifications' || ! str_starts_with($class, $module['namespace'])) {
                    continue;
                }
                // Namespace alone is insufficient: ensure the loaded producer is owned code.
                if (! class_exists($class)) {
                    continue;
                }
                $file = (new \ReflectionClass($class))->getFileName();
                // A2.2: physical root modules/<service>/<Module>/src (registry `path` is legacy until A2.3).
                $root = \Edufy\Kernel\Support\ModulePath::resolve(base_path(), $module['name'].'/src').'/';
                if (is_string($file) && str_starts_with($file, $root)) {
                    return $module['module_short'];
                }
            }
        }

        throw new \LogicException('Notification producer has no trusted module identity.');
    }

    public function shortFor(string $name): string
    {
        NotificationsAdmission::require('notifications.categories.producer_identity');
        foreach (NotificationsAdmission::resolve($this->modules, \Notifications\Application\Ports\Platform\ModuleCatalog::class)->modules() as $module) {
            if ($module['name'] === $name) {
                return $module['module_short'];
            }
        }

        throw new \LogicException('Unknown notification producer module.');
    }
}
