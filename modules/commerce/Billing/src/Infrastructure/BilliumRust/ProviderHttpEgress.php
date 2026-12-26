<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LogicException;

/** Outbound HTTPS transport allowlist for PSP and fiscal providers (strictly Tx0). */
final class ProviderHttpEgress
{
    /** @var ?Closure(): void */
    private ?Closure $beforeRequestHook = null;

    /**
     * @template T
     *
     * @param  Closure(): void  $beforeRequest
     * @param  Closure(): T  $operation
     * @return T
     */
    public function withBeforeRequestHook(Closure $beforeRequest, Closure $operation): mixed
    {
        $previous = $this->beforeRequestHook;
        $this->beforeRequestHook = $beforeRequest;
        try {
            return $operation();
        } finally {
            $this->beforeRequestHook = $previous;
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, string>  $headers
     */
    public function request(string $method, string $url, array $options = [], array $headers = []): Response
    {
        TransactionGuard::assertTx0();
        $hosts = ['api.yookassa.ru', 'online.atol.ru'];
        if (! app()->environment('production') && config('billium_rust.environment', config('edufy-billing-host.environment')) !== 'live') {
            $hosts[] = 'testonline.atol.ru';
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || ! in_array($parts['host'] ?? null, $hosts, true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443) || str_contains($url, '\\')
            || array_diff(array_keys($options), ['auth', 'json', 'query', 'body']) !== []) {
            throw new LogicException('Invalid provider endpoint or transport options');
        }
        if ($this->beforeRequestHook !== null) {
            ($this->beforeRequestHook)();
        }

        return Http::acceptJson()->withHeaders($headers)->connectTimeout(5)->timeout(15)
            ->withoutRedirecting()->withOptions(['verify' => true])->send($method, $url, $options);
    }
}
