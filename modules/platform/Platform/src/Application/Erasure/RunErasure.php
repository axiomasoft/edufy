<?php

declare(strict_types=1);

namespace Platform\Application\Erasure;

use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Application\Lifecycle\LifecycleCoordinator;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Models\ErasureRequest;

final readonly class RunErasure
{
    public function __construct(private LifecycleCoordinator $coordinator) {}

    public function execute(string $requestId, ?float $deadline = null): ErasureRequest
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Erasure provider operations require no outer transaction.');
        }
        $deadline ??= microtime(true) + 120;
        /** @var ErasureRequest $request */
        $request = ErasureRequest::query()->findOrFail($requestId);
        $connection = DB::connection();
        $lock = 'erasure:'.$request->subject_user_id;
        /** @var object{locked:bool} $lockResult */
        $lockResult = $connection->selectOne(query: 'SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS locked', bindings: [$lock]);
        if (! $lockResult->locked) {
            throw new LogicException('Subject erasure is already running.');
        }
        try {
            $request->refresh();
            if (in_array($request->status, [ErasureStatus::Completed, ErasureStatus::Rejected], true)) {
                return $request;
            }

            return $this->coordinator->dispatch(request: $request, deadline: $deadline);
        } finally {
            $connection->select(query: 'SELECT pg_advisory_unlock(hashtextextended(?, 0))', bindings: [$lock]);
        }
    }
}
