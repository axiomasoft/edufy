<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Platform\Contracts\ModuleCatalog;

final readonly class ModuleIdentity
{
    public function __construct(private ModuleCatalog $modules) {}

    public function caller(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            foreach ($this->modules->modules() as $module) {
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
        foreach ($this->modules->modules() as $module) {
            if ($module['name'] === $name) {
                return $module['module_short'];
            }
        }

        throw new \LogicException('Unknown notification producer module.');
    }
}
