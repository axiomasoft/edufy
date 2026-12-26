<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use PDOException;
use RuntimeException;
use Throwable;

final class RetryableTransactionException extends RuntimeException
{
    /** @var list<string> */
    public const array RETRYABLE_SQLSTATES = ['40001', '40P01', '55P03'];

    public function __construct(
        public readonly string $sqlState,
        string $message,
        ?Throwable $previous = null,
    ) {
        if (! in_array($sqlState, self::RETRYABLE_SQLSTATES, true)) {
            throw new \InvalidArgumentException('Unsupported PostgreSQL retry state.');
        }
        parent::__construct($message, 0, $previous);
    }

    public static function extractRetryableSqlState(Throwable $e): ?string
    {
        for ($cursor = $e; $cursor !== null; $cursor = $cursor->getPrevious()) {
            if ($cursor instanceof self) {
                return in_array($cursor->sqlState, self::RETRYABLE_SQLSTATES, true)
                    ? $cursor->sqlState
                    : null;
            }
            if ($cursor instanceof PDOException) {
                $sqlState = (string) ($cursor->errorInfo[0] ?? $cursor->getCode());
                if (in_array($sqlState, self::RETRYABLE_SQLSTATES, true)) {
                    return $sqlState;
                }
            }
        }

        return null;
    }

    public static function fromThrowable(Throwable $e): ?self
    {
        if ($e instanceof self) {
            return $e;
        }
        $sqlState = self::extractRetryableSqlState($e);
        if ($sqlState === null) {
            return null;
        }

        return new self($sqlState, 'Retryable PostgreSQL transaction conflict: SQLSTATE '.$sqlState, $e);
    }
}
