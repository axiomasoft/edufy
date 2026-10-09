<?php

declare(strict_types=1);

namespace Platform\Application\Erasure;

use Illuminate\Support\Facades\DB;
use LogicException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Models\ErasureRequest;

final readonly class RunErasure
{
    public function __construct(private DataLifecycleRegistry $registry, private AuditPort $audit) {}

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
            $handlers = $this->registry->erasureHandlers();
            if ($handlers === []) {
                throw new LogicException('No erasure contours registered.');
            }
            $request->forceFill(['status' => ErasureStatus::InProgress])->save();
            // После прерывания повторяем контуры: сохранённый отчёт не исключает появление новых строк.
            $reports = [];
            foreach ($handlers as $contour => $handler) {
                if (microtime(true) >= $deadline) {
                    throw new LogicException('Erasure time budget exhausted; retry.');
                }
                $report = $handler->erase(subjectUserId: $request->subject_user_id, deadline: $deadline);
                if ($report === null) {
                    throw new LogicException("Missing erasure report: {$contour}");
                }
                $reports[$contour] = $report->toArray();
                $request->forceFill(['reports' => $reports])->save();
            }
            if (array_keys($reports) !== array_keys($this->registry->erasureHandlers())) {
                throw new LogicException('Erasure registry changed during execution.');
            }
            DB::transaction(callback: function () use ($request, $reports): void {
                $this->audit->write(new AuditRecord(action: 'privacy.erasure.completed', actorId: $request->requested_by, schoolId: $request->school_id, objectType: 'erasure_request', objectId: $request->id, payload: ['subject_user_id' => $request->subject_user_id, 'reports' => $reports]));
                $request->forceFill(['reports' => $reports, 'status' => ErasureStatus::Completed, 'completed_at' => now()])->save();
            });

            return $request;
        } finally {
            $connection->select(query: 'SELECT pg_advisory_unlock(hashtextextended(?, 0))', bindings: [$lock]);
        }
    }
}
