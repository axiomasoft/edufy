<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Interactive\Consent\ApplyBiometricConsentRevocations;
use Illuminate\Console\Command;
use RuntimeException;

final class ApplyConsentRevocationsCommand extends Command
{
    protected $signature = 'ai:consents:apply';

    protected $description = 'Applies up to 20 committed biometric revocation intents; reports unresolved operator work.';

    public function handle(ApplyBiometricConsentRevocations $worker): int
    {
        try {
            $result = $worker->execute(ownerLabel: 'apply:console');
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info("Applied {$result['applied']}; unresolved {$result['unresolved']}.");

        return $result['unresolved'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
