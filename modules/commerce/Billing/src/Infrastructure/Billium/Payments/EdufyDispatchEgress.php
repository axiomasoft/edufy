<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Payments;

use Billium\Execution\Contracts\DispatchEgress;
use Billium\Execution\Contracts\WriterAdmission;
use Billium\Execution\Data\DispatchTicket;
use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use Closure;
use DateTimeImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use PDO;

final class EdufyDispatchEgress implements DispatchEgress
{
    private ?DispatchTicket $activeTicket = null;

    /** @var ?Closure(): void */
    private ?Closure $beforeRequestHook = null;

    public function __construct(private readonly WriterAdmission $writer) {}

    /**
     * Run an operation with a scoped pre-request guard executed before every outbound HTTP call (M5).
     *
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

    public static function assertTx0(): void
    {
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0 || ($connection->getRawPdo() instanceof PDO && $connection->getRawPdo()->inTransaction())) {
                throw new LogicException('Provider egress requires Tx0');
            }
        }
    }

    public function invoke(DispatchTicket $ticket, DriverRequest $request, Closure $send): ProviderLookupResult
    {
        self::assertTx0();
        $claims = $ticket->claims;
        $permit = $request->permit;
        $this->writer->verify($ticket, $claims);
        if ($permit->ticketRef !== $ticket->ticketRef || $permit->egressFenceRef !== $ticket->egressFenceRef
            || $permit->leaseFence !== $claims->leaseFence || $permit->sessionEpoch !== $claims->localSessionEpoch
            || $permit->operationRef !== $claims->operationRef || $permit->attemptRef !== $claims->attemptRef
            || $request->providerReference !== $claims->providerReference || $request->amount != $claims->amount
            || AuthorityClaims::bindingDigest($request->binding) !== $claims->bindingDigest
            || ($permit->requestDeadlineAt !== null && $permit->requestDeadlineAt <= new DateTimeImmutable)) {
            throw new LogicException('Dispatch fence does not cover the request');
        }
        if ($this->activeTicket !== null) {
            throw new LogicException('Nested PSP dispatch');
        }
        $this->activeTicket = $ticket;
        try {
            return $send();
        } finally {
            $this->activeTicket = null;
        }
    }

    public function requireDispatch(DriverRequest $request, EffectKind $kind): void
    {
        $ticket = $this->activeTicket;
        if ($ticket === null || $ticket->ticketRef !== $request->permit->ticketRef || $ticket->claims->kind !== $kind
            || $ticket->claims->operationRef !== $request->permit->operationRef || $ticket->claims->amount != $request->amount
            || $ticket->claims->capabilityDigest !== $request->capabilities->digest
            || $ticket->claims->providerReference !== $request->providerReference
            || $ticket->claims->bindingDigest !== AuthorityClaims::bindingDigest($request->binding)) {
            throw new LogicException('Payment send requires the active operation dispatch ticket');
        }
    }

    public function request(string $method, string $url, array $options = [], array $headers = []): Response
    {
        self::assertTx0();
        $hosts = ['api.yookassa.ru', 'online.atol.ru'];
        if (! app()->environment('production') && config('edufy-billing-host.environment') !== 'live') {
            $hosts[] = 'testonline.atol.ru';
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || ! in_array($parts['host'] ?? null, $hosts, true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || isset($parts['port']) && $parts['port'] !== 443 || str_contains($url, '\\')
            || array_diff(array_keys($options), ['auth', 'json', 'query', 'body']) !== []) {
            throw new LogicException('Invalid provider endpoint or transport options');
        }

        if ($this->activeTicket !== null) {
            $this->writer->verify($this->activeTicket, $this->activeTicket->claims);
        }
        if ($this->beforeRequestHook !== null) {
            ($this->beforeRequestHook)();
        }

        return Http::acceptJson()->withHeaders($headers)->connectTimeout(5)->timeout(15)
            ->withoutRedirecting()->withOptions(['verify' => true])->send($method, $url, $options);
    }
}
