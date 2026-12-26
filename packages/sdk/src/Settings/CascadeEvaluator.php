<?php

declare(strict_types=1);

namespace Edufy\Sdk\Settings;

/**
 * Pure zero-I/O hierarchical settings cascade evaluator.
 */
final class CascadeEvaluator
{
    /**
     * @param  list<SettingOverrideLayer>  $layers
     */
    #[\NoDiscard]
    public static function evaluate(SettingDefinition $definition, array $layers): mixed
    {
        usort($layers, static fn (SettingOverrideLayer $a, SettingOverrideLayer $b): int => $a->level->value <=> $b->level->value);

        $resolved = $definition->defaultValue;
        $locked = false;

        foreach ($layers as $layer) {
            if ($locked) {
                break;
            }
            if ($layer->level->value > $definition->maxOverrideLevel->value) {
                break;
            }
            $resolved = $layer->value;
            if ($layer->lockedByParent) {
                $locked = true;
            }
        }

        return $resolved;
    }
}
