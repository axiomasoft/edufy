<?php

declare(strict_types=1);

namespace Edufy\Runtime\Http\Middleware;

use Closure;
use Edufy\Wire\Deadline;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class WireDeadline
{
    private ?Deadline $deadline = null;

    private string $timeoutClass = 'default';

    public function handle(Request $request, Closure $next, string $timeoutClass = 'default'): Response
    {
        $localMaxMs = $timeoutClass === 'sensitive' ? 8000 : 2000;
        $this->deadline = Deadline::fromIncomingHeader($request->headers->get(Deadline::HEADER), $localMaxMs);
        $this->timeoutClass = $timeoutClass;
        $request->attributes->set('edufy.deadline', $this->deadline);
        try {
            return $next($request);
        } finally {
            $request->attributes->remove('edufy.deadline');
            $this->deadline = null;
            $this->timeoutClass = 'default';
        }
    }

    public function current(): ?Deadline
    {
        return $this->deadline;
    }

    public function applySqlTimeout(Connection $conn, ?string $timeoutClass = null): void
    {
        if ($this->deadline !== null && $conn->transactionLevel() > 0 && $conn->getDriverName() === 'pgsql') {
            $timeout = $this->deadline->sqlStatementTimeoutMs($timeoutClass ?? $this->timeoutClass);
            // A SELECT here takes a snapshot before the owner can choose its transaction isolation.
            $conn->statement("SET LOCAL statement_timeout = '{$timeout}ms'");
        }
    }
}
