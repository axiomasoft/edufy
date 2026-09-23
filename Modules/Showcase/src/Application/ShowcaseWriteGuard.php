<?php

declare(strict_types=1);

namespace Showcase\Application;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;
use Platform\Infrastructure\StateMachine\NamedStateMachine;
use Showcase\Infrastructure\Erasure\ShowcaseErasureHandler;

final class ShowcaseWriteGuard
{
    public function check(string $sql, Connection $connection): void
    {
        if ($connection->pretending()) {
            return;
        }

        if (preg_match('/\b(insert\s+into|update|delete\s+from)\s+"?pub_enrollment_requests"?\b/i', $sql)) {
            $this->assertEnrollmentRequestAllowed(insert: str_starts_with(strtolower(ltrim($sql)), 'insert'));
        }
    }

    public function assertEnrollmentRequestAllowed(bool $insert): void
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';

            if ($class === ShowcaseWriter::class && in_array($frame['function'], [
                'requestAction', 'registerAction', 'transitionAction', 'finalizeActivation',
            ], true)) {
                return;
            }

            if ($class === NamedStateMachine::class && $frame['function'] === 'writeStatus' && ! $insert) {
                return;
            }

            if ($class === ShowcaseErasureHandler::class && ! $insert) {
                return;
            }

            if ($insert && getenv('APP_ENV') === 'testing' && is_a($class, Factory::class, true)) {
                return;
            }
        }

        throw new LogicException('showcase-enrollment-request-write-outside-service');
    }
}
