<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\SettingsPort;
use Platform\Infrastructure\Settings\SettingsCatalog;
use Throwable;

final readonly class ResolveEffectiveRetention implements RetentionDays
{
    public function __construct(private SettingsPort $settings, private SettingsCatalog $catalog) {}

    /** Owner-local callback only: a returned value or HTTP response cannot transfer these locks. */
    /** @template T
     * @param callable(int):T $operation
     * @return T */
    public function during(string $key, callable $operation): mixed
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Retention policy callback must run outside a transaction.');
        }
        // Session advisory locks must live on the writer, including with read/write splitting.
        // Keep the PDO itself: unlocking through Laravel could reconnect onto an unrelated session.
        $session = $connection->getPdo();
        $locks = [];
        $lock = function (string $name) use ($session, &$locks): void {
            $statement = $session->prepare('SELECT pg_try_advisory_lock_shared(hashtextextended(?, 0))');
            $statement->execute([$name]);
            if ($statement->fetchColumn() !== true) {
                throw new LogicException('Retention policy lock is busy.');
            }
            $locks[] = $name;
        };
        try {
            $lock('settings-catalog');
            $days = $connection->transaction(callback: function () use ($key, $lock, $connection): int {
                // Authoritative resolution also takes transaction locks (ancestry and absent overrides).
                // Bound those waits without changing the caller's session timeout after commit/rollback.
                $connection->statement("SET LOCAL lock_timeout = '1s'");
                $definition = $this->catalog->definition(key: $key);
                $lock('settings-policy:'.($definition->minimum_key ?? $key));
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
            if ($connection->getPdo() !== $session) {
                throw new LogicException('Retention policy lock session changed.');
            }
            // No automatic reconnect: fail before the callback if the lock session has been lost.
            $session->query('SELECT 1');

            return $operation($days);
        } finally {
            $releaseFailure = null;
            foreach (array_reverse($locks) as $name) {
                try {
                    $statement = $session->prepare('SELECT pg_advisory_unlock_shared(hashtextextended(?, 0))');
                    $statement->execute([$name]);
                    if ($statement->fetchColumn() !== true) {
                        throw new LogicException('Retention policy lock was lost.');
                    }
                } catch (Throwable $exception) {
                    $releaseFailure ??= $exception;
                }
            }
            if ($releaseFailure !== null) {
                throw $releaseFailure;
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
