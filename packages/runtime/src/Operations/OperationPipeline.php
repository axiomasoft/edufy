<?php

declare(strict_types=1);

namespace Edufy\Runtime\Operations;

use Edufy\Kernel\Database\IsolationLevel;
use Edufy\Kernel\Problem\DomainProblem;
use Edufy\Kernel\Problem\ProblemCategory;
use Throwable;

/**
 * Universal 3-phase operation pipeline (Tx0 -> Tx1 -> Tx0-post) ensuring monotonic deadlines,
 * strict admission, transaction scoping, and post-commit projection uniformly across channels.
 */
final readonly class OperationPipeline
{
    /**
     * @template T
     *
     * @param  callable(): void  $admitTx0
     * @param  callable(IsolationLevel): T  $runInTx1
     * @param  callable(T): T  $projectPostTx0
     * @return T
     */
    #[\NoDiscard]
    public function execute(
        int $deadlineRemainingMs,
        callable $admitTx0,
        callable $runInTx1,
        callable $projectPostTx0,
        IsolationLevel $isolation = IsolationLevel::ReadCommitted,
    ): mixed {
        if ($deadlineRemainingMs < 151) {
            throw new DomainProblem(ProblemCategory::Timeout, 'runtime.deadline_exhausted', 'Remaining deadline budget below 151ms floor.');
        }

        // Phase 0: non-transactional admission
        $admitTx0();

        // Phase 1: single scoped transaction
        try {
            $result = $runInTx1($isolation);
        } catch (DomainProblem $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DomainProblem(ProblemCategory::Internal, 'runtime.operation_failed', 'Operation execution failed.', previous: $e);
        }

        // Phase 2: post-commit projection & after-commit hooks
        return $projectPostTx0($result);
    }
}
