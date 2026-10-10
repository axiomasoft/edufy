<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use LogicException;

/**
 * Relay tuning of one service (config `outbox.*`, env OUTBOX_*). Defaults are the former Platform canon
 * (platform.outbox_* set definitions): the transport is chassis, so it no longer resolves Platform settings — a
 * cross-service settings call on every sweep would couple every owner's delivery to Platform (wave-B proposal P-B1.1-3).
 */
final readonly class OutboxSettings
{
    public function __construct(
        public int $batchSize = 100,
        public int $maxAttempts = 8,
        public int $backoffBaseSeconds = 5,
        public int $deadLetterAlertAfterMinutes = 15,
        public int $claimTimeoutSeconds = 300,
    ) {
        foreach (['batchSize' => [$batchSize, 1000], 'maxAttempts' => [$maxAttempts, 20], 'backoffBaseSeconds' => [$backoffBaseSeconds, 300],
            'deadLetterAlertAfterMinutes' => [$deadLetterAlertAfterMinutes, 1440], 'claimTimeoutSeconds' => [$claimTimeoutSeconds, 3600]] as $name => [$value, $max]) {
            if ($value < 1 || $value > $max) {
                throw new LogicException("Некорректная настройка relay {$name}.");
            }
        }
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config): self
    {
        $int = static fn (string $key, int $default): int => isset($config[$key]) && is_numeric($config[$key]) ? (int) $config[$key] : $default;

        return new self(batchSize: $int('batch_size', 100), maxAttempts: $int('max_attempts', 8), backoffBaseSeconds: $int('backoff_base_seconds', 5),
            deadLetterAlertAfterMinutes: $int('dead_letter_alert_after_minutes', 15), claimTimeoutSeconds: $int('claim_timeout_seconds', 300));
    }
}
