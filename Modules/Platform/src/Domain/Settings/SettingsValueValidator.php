<?php

declare(strict_types=1);

namespace Platform\Domain\Settings;

use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use Opis\JsonSchema\Validator;
use Platform\Domain\Models\SetDefinition;

final readonly class SettingsValueValidator
{
    public function __construct(private Validator $schemas) {}

    public function validate(SetDefinition $definition, mixed $value): void
    {
        if (($definition->resolution === 'maximum' || $definition->minimum_key !== null) && ! is_int($value)) {
            $this->reject($definition->key);
        }
        $constraints = $definition->constraints ?? [];
        $valid = ($value === null && $definition->value_schema !== null) || match ($definition->value_type) {
            'bool' => is_bool($value),
            'int' => is_int($value),
            'string', 'enum' => is_string($value),
            'decimal' => is_string($value) && preg_match('/^-?\d+(?:\.\d+)?$/D', $value) === 1,
            'json' => true,
            default => false,
        };

        if (! $valid || (isset($constraints['enum']) && (! is_array($constraints['enum']) || ! in_array($value, $constraints['enum'], true)))) {
            $this->reject($definition->key);
        }

        if ($definition->value_schema !== null) {
            $data = json_decode(json_encode($value, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
            $schema = json_decode(json_encode($definition->value_schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
            if (! $schema instanceof \stdClass) {
                $this->reject($definition->key);
            }
            if (! $this->schemas->validate(data: $data, schema: $schema)->isValid()) {
                $this->reject($definition->key);
            }
        }
        if ($value === null) {
            return;
        }
        if (($constraints['override'] ?? null) === 'tighten_only') {
            $this->assertTightening(baseline: $definition->default_value, value: $value, key: $definition->key);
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
                if ($definition->value_type === 'decimal' && (! is_string($value) || (! is_string($limit) && ! is_int($limit)))) {
                    $this->reject($definition->key);
                }
                $comparison = $definition->value_type === 'decimal'
                    ? BigDecimal::of($value)->compareTo($limit)
                    : ($value <=> $limit);
                $invalid = $bound === 'max' ? $comparison > 0 : $comparison < 0;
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

    public function assertTightening(mixed $baseline, mixed $value, string $key): void
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($baseline)) {
            if (! is_array($value) || array_diff_key($baseline, $value) !== [] || array_diff_key($value, $baseline) !== []) {
                $this->reject($key);
            }
            foreach ($baseline as $field => $limit) {
                $this->assertTightening(baseline: $limit, value: $value[$field], key: $key);
            }

            return;
        }
        if (is_string($baseline) && preg_match('/^-?\d+(?:\.\d+)?$/D', $baseline) === 1) {
            if (! is_string($value) || preg_match('/^-?\d+(?:\.\d+)?$/D', $value) !== 1
                || BigDecimal::of($value)->compareTo('0') < 0 || BigDecimal::of($value)->compareTo($baseline) > 0) {
                $this->reject($key);
            }

            return;
        }
        if ($value !== $baseline) {
            $this->reject($key);
        }
    }
}
