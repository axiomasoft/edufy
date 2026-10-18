<?php

declare(strict_types=1);

namespace Identity\Application\Ports\Government;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireResult;
use SensitiveParameter;

/** @internal Fixed Government reviewer admission with an independently issued Files credential. */
interface ReviewerAdmission
{
    public function call(string $operation, array $payload, #[SensitiveParameter] CallContext $context,
        #[SensitiveParameter] string $filesCredential): WireResult;
}
