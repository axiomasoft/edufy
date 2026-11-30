<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Runtime;

use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runtime\FinancialAdmissionToken;

final readonly class EdufyFinancialSessionAdmission implements FinancialSessionAdmission
{
    public function __construct(private EdufyFinancialAuthorityEvidence $authority) {}

    public function currentToken(string $installationRef): ?FinancialAdmissionToken
    {
        return $this->authority->token($installationRef);
    }
}
