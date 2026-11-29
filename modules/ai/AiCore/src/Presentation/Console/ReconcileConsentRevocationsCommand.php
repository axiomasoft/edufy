<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Interactive\Consent\ApplyBiometricConsentRevocations;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

final class ReconcileConsentRevocationsCommand extends Command
{
    protected $signature = 'ai:consents:reconcile {--id=* : Carrier intent UUID(s) in submitting/uncertain state} {--reason= : Required operator reason for audit} {--operator= : Optional operator identifier}';

    protected $description = 'Reconciles explicit submitting/uncertain biometric consent revocation intents with durable audit.';

    public function handle(ApplyBiometricConsentRevocations $worker): int
    {
        $ids = $this->option('id');
        $reason = $this->option('reason');
        $operator = $this->option('operator');

        if (! is_array($ids) || $ids === [] || ! is_string($reason) || trim($reason) === '') {
            $this->error('Requires at least one --id and a non-empty --reason.');

            return self::FAILURE;
        }

        $operatorId = is_string($operator) && trim($operator) !== '' ? trim($operator) : null;

        try {
            $result = $worker->reconcile(
                intentIds: $ids,
                reason: $reason,
                operatorId: $operatorId,
                ownerLabel: 'reconcile:'.($operatorId ?? 'console'),
            );
        } catch (InvalidArgumentException|RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info("Reconciled {$result['reconciled']}; failed {$result['failed']}; unresolved {$result['unresolved']}; failed_rows {$result['failed_rows']}.");

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
