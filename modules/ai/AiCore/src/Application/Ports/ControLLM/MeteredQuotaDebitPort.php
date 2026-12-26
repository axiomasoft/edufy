<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use Edufy\Wire\Client\WireResult;

/** Application port for v2 metered quota debit wire calls. */
interface MeteredQuotaDebitPort
{
    public function budgetPreview(string $key, array $payload): WireResult;

    public function reserveV2(string $key, array $payload): WireResult;

    public function authorizeDispatch(string $key, array $payload): WireResult;

    public function captureV2(string $key, array $payload): WireResult;

    public function recordOverdraftV2(string $key, array $payload): WireResult;

    public function refundV2(string $key, array $payload): WireResult;

    public function releaseV2(string $key, array $payload): WireResult;

    public function renewV2(string $key, array $payload): WireResult;

    public function statusV2(string $key, array $payload): WireResult;
}
