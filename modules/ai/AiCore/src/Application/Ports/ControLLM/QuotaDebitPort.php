<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

interface QuotaDebitPort
{
    /** @param array<string, mixed> $request */
    public function reserve(string $key, array $request): QuotaEffectResult;

    /** @param array<string, mixed> $request */
    public function capture(string $key, array $request): QuotaEffectResult;

    /** @param array<string, mixed> $request */
    public function reconcileOverdraft(string $key, array $request): QuotaEffectResult;

    /** @param array<string, mixed> $request */
    public function refund(string $key, array $request): QuotaEffectResult;

    /** @param array<string, mixed> $request */
    public function release(string $key, array $request): QuotaEffectResult;

    /** @param array<string, mixed> $selector */
    public function lookupStatus(array $selector): ?QuotaEffectResult;
}
