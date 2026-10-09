<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Platform\Contracts\ModuleCatalog;

final readonly class ModuleIdentity
{
    public function __construct(private ModuleCatalog|false|null $modules = null) {}

    public function caller(): string
    {
        NotificationsAdmission::require('notifications.categories.producer_identity');
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            foreach (NotificationsAdmission::resolve($this->modules, \Platform\Contracts\ModuleCatalog::class)->modules() as $module) {
                if ($module['name'] === 'Notifications' || ! str_starts_with($class, $module['namespace'])) {
                    continue;
                }
                // Namespace alone is insufficient: ensure the loaded producer is owned code.
                if (! class_exists($class)) {
                    continue;
                }
                $file = (new \ReflectionClass($class))->getFileName();
                if (is_string($file) && str_starts_with($file, base_path($module['path']))) {
                    return $module['module_short'];
                }
            }
        }

        throw new \LogicException('Notification producer has no trusted module identity.');
    }

    public function shortFor(string $name): string
    {
        NotificationsAdmission::require('notifications.categories.producer_identity');
        foreach (NotificationsAdmission::resolve($this->modules, \Platform\Contracts\ModuleCatalog::class)->modules() as $module) {
            if ($module['name'] === $name) {
                return $module['module_short'];
            }
        }

        throw new \LogicException('Unknown notification producer module.');
    }
}
