<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\SettingsPort;
use Platform\Infrastructure\Settings\SettingsCatalog;

final readonly class ResolveEffectiveRetention implements RetentionDays
{
    public function __construct(private SettingsPort $settings, private SettingsCatalog $catalog) {}

    /** Retain policy and absent override locks across provider I/O without an open transaction. */
    /** @template T
     * @param callable(int):T $operation
     * @return T */
    public function during(string $key, callable $operation): mixed
    {
        $connection = DB::connection();
        $locks = [];
        $lock = function (string $name) use ($connection, &$locks): void {
            $connection->select(query: 'SELECT pg_advisory_lock_shared(hashtextextended(?, 0))', bindings: [$name]);
            $locks[] = $name;
        };
        try {
            $lock('settings-catalog');
            $definition = $this->catalog->definition(key: $key);
            $lock('settings-policy:'.($definition->minimum_key ?? $key));
            $days = DB::transaction(callback: function () use ($key, $definition, $lock): int {
                /** @var array{value:int, scope_ids:array<string,string>} $explanation */
                $explanation = $this->settings->explain(key: $key, authoritative: true);
                foreach (['school', 'region'] as $level) {
                    if (isset($explanation['scope_ids'][$level])) {
                        $lock('settings-ancestry:'.$level.':'.$explanation['scope_ids'][$level]);
                    }
                }
                $targets = ['settings-target:'.$key.':platform:platform'];
                foreach ($explanation['scope_ids'] as $level => $id) {
                    if (in_array($level, $definition->scope_levels, true)) {
                        $targets[] = "settings-target:{$key}:{$level}:{$id}";
                    }
                }
                sort($targets);
                foreach ($targets as $target) {
                    $lock($target);
                }

                return $this->days(key: $key);
            });

            return $operation($days);
        } finally {
            foreach (array_reverse($locks) as $name) {
                $connection->select(query: 'SELECT pg_advisory_unlock_shared(hashtextextended(?, 0))', bindings: [$name]);
            }
        }
    }

    /** Caller owns the transaction until the irreversible decision commits. */
    public function days(string $key): int
    {
        $value = $this->settings->explain(key: $key, authoritative: true)['value'];
        if (! is_int($value) || $value <= 0) {
            throw new LogicException("Retention requires a finite positive number: {$key}");
        }

        return $value;
    }
}
