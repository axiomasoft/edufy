<?php

declare(strict_types=1);

namespace Platform\Domain\Settings;

use Illuminate\Validation\ValidationException;
use Platform\Domain\Models\SetDefinition;

final readonly class SettingsValueValidator
{
    public function validate(SetDefinition $definition, mixed $value): void
    {
        $constraints = $definition->constraints ?? [];
        $valid = match ($definition->value_type) {
            'bool' => is_bool($value),
            'int' => is_int($value),
            'string', 'enum' => is_string($value),
            'decimal' => is_string($value) && preg_match('/^-?\d+(?:\.\d+)?$/D', $value) === 1,
            'json' => true,
            default => false,
        };

        if (! $valid || (isset($constraints['enum']) && ! in_array($value, $constraints['enum'], true))) {
            $this->reject($definition->key);
        }

        foreach (['min', 'max', 'platform_minimum'] as $bound) {
            if (! array_key_exists($bound, $constraints)) {
                continue;
            }

            $limit = $constraints[$bound];

            if ($bound === 'platform_minimum' && isset($constraints['enum'])) {
                // Порядок enum — от строгого к мягкому; мягче пола запрещено.
                $invalid = array_search($value, $constraints['enum'], true) > array_search($limit, $constraints['enum'], true);
            } elseif (is_bool($limit)) {
                $invalid = $value !== $limit && $value !== false;
            } else {
                $invalid = $bound === 'max' ? $value > $limit : $value < $limit;
            }

            if ($invalid) {
                $this->reject($definition->key);
            }
        }
    }

    private function reject(string $key): never
    {
        throw ValidationException::withMessages([$key => 'Значение нарушает тип, ограничения или платформенный минимум настройки.']);
    }
}
