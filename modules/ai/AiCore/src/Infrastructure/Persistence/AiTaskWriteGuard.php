<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Persistence;

use AiCore\Application\Reconciliation\ReconcileCreditBijection;
use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use AiCore\Infrastructure\Erasure\AiErasureHandler;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

final class AiTaskWriteGuard
{
    public function check(string $sql): void
    {
        if (preg_match('/\b(insert\s+into|update(?:\s+only)?|delete\s+from)\s+\(?\s*(?:"?public"?\.)?"?(ai_tasks|ai_task_payloads)"?\b/i', $sql, $match)) {
            $this->assertAllowed(insert: str_starts_with(strtolower($match[1]), 'insert'));
        }
    }

    public function assertAllowed(bool $insert, ?string $operation = null): void
    {
        OwnerAdmission::require('ai.infrastructure.persistence.aitaskwriteguard.assertAllowed');
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            $method = $frame['function'];

            if ($class === AiTaskRunWriter::class) {
                if ($method === 'create' && $insert && ($operation === null || $operation === 'create')) {
                    return;
                }
                if ($method === 'writePayload' && $insert && ($operation === null || $operation === 'payload')) {
                    return;
                }
                if ($method === 'writeOutput' && ! $insert && ($operation === null || $operation === 'payload')) {
                    return;
                }
                if ($method === 'transitionAction' && ! $insert && ($operation === null || $operation === 'transition')) {
                    return;
                }
                if ($method === 'recordMetering' && ! $insert && ($operation === null || $operation === 'meter')) {
                    return;
                }
            }

            if (is_a($class, StateMachinePort::class, true) && $method === 'writeStatus') {
                return;
            }

            if ($class === AiErasureHandler::class && ! $insert) {
                return;
            }

            if ($class === ReconcileCreditBijection::class && ! $insert) {
                return;
            }

            if ($insert && getenv('APP_ENV') === 'testing' && is_a($class, Factory::class, true)) {
                return;
            }
        }

        throw new LogicException('ai-task-write-outside-named-edge');
    }
}
