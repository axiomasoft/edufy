<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\RetryableTransactionException;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use LogicException;
use PDOException;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Funding\MinorUnits;
use WeakMap;

final class CommerceWireReserveHandler
{
    /** @var WeakMap<OperationRequest, PreparedReservePlan> */
    private WeakMap $preparedPlans;

    /**
     * @param  \Closure(): PostgresConnection  $activeConnection
     * @param  \Closure(OperationRequest): AccessQuery  $queryFactory
     * @param  \Closure(OperationRequest): CommandIdentity  $identityFactory
     * @param  \Closure(OperationRequest): string  $meterFactory
     * @param  \Closure(OperationRequest): string  $maximumFactory
     * @param  \Closure(ReservationReceipt): HandlerResult  $toHandlerResult
     */
    public function __construct(
        private readonly PreparedTarifflerReservePort $reservePort,
        private readonly AtomicIdempotencyRegistry $registry,
        private readonly \Closure $activeConnection,
        private readonly \Closure $queryFactory,
        private readonly \Closure $identityFactory,
        private readonly \Closure $meterFactory,
        private readonly \Closure $maximumFactory,
        private readonly \Closure $toHandlerResult,
    ) {
        $this->preparedPlans = new WeakMap;
    }

    /**
     * Bind dispatch, settlement, direct recording or correction to their upstream prepare/execute pair.
     * The prepared DTO belongs to its issuing service instance and survives whole-transaction retries.
     *
     * @template T of object
     *
     * @param  \Closure(OperationRequest): T  $prepare
     * @param  \Closure(PostgresConnection, T): HandlerResult  $execute
     * @param  \Closure(): Connection  $connection
     */
    public static function bindParticipant(HandlerRegistry $handlers, string $operation, \Closure $authorize,
        \Closure $connection, \Closure $prepare, \Closure $execute): void
    {
        $plans = new WeakMap;
        $handlers->bind(operationId: $operation, handler: static function (OperationRequest $request) use ($connection, $plans, $execute) {
            $db = $connection();
            if (! $db instanceof PostgresConnection || $db->transactionLevel() !== 1 || ! isset($plans[$request])) {
                throw new LogicException('Prepared usage requires the Wire command transaction.');
            }

            return $execute($db, $plans[$request]);
        }, authorize: $authorize, prepare: static function (OperationRequest $request) use ($connection, $plans, $prepare) {
            if ($connection()->transactionLevel() !== 0) {
                throw new LogicException('Usage preparation requires Tx0.');
            }
            $plans[$request] = $prepare($request);
        });
    }

    public function prepare(OperationRequest $request, string $hash, string $binding): void
    {
        if (($this->activeConnection)()->transactionLevel() !== 0) {
            throw new LogicException('Reserve preparation requires Tx0.');
        }

        if (WireKernel::initialOutcome($this->registry, $request) !== null) {
            return;
        }

        $identity = ($this->identityFactory)($request);
        $query = ($this->queryFactory)($request);
        $meter = ($this->meterFactory)($request);
        $maximum = MinorUnits::validate(($this->maximumFactory)($request));

        $preparedCommand = $this->reservePort->prepareReserve($identity, $query, $meter, $maximum);

        $this->preparedPlans[$request] = new PreparedReservePlan(
            inputHash: $hash,
            authorizationBinding: $binding,
            preparedCommand: $preparedCommand,
        );
    }

    public function handle(OperationRequest $request): HandlerResult
    {
        $plan = $this->preparedPlans[$request] ?? null;
        if (! $plan instanceof PreparedReservePlan) {
            throw new LogicException('Reserve execution requires a prepared request.');
        }

        $db = ($this->activeConnection)();
        if ($db->transactionLevel() !== 1) {
            throw new LogicException('Reserve execution requires the Wire command transaction.');
        }
        try {
            $receipt = $this->reservePort->executePreparedReserve(
                $db,
                $plan->preparedCommand,
            );

            return ($this->toHandlerResult)($receipt);
        } catch (PDOException $e) {
            // The command journal has rolled back its savepoint before Wire records the rejection.
            if ($e->getCode() === 'EDQ01') {
                throw new WireException(ErrorCode::Conflict, [['reason' => 'sublimit_exceeded']]);
            }
            $retryable = RetryableTransactionException::fromThrowable($e);
            if ($retryable !== null) {
                throw $retryable;
            }
            throw $e;
        }
    }
}
