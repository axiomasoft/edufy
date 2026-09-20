<?php

declare(strict_types=1);

namespace Clubs\Application\Membership;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;
use Platform\Infrastructure\StateMachine\NamedStateMachine;

final class ClubMembershipWriteGuard
{
    public function check(string $sql, Connection $connection): void
    {
        if ($connection->pretending() || ! preg_match('/\b(insert\s+into|update|delete\s+from)\s+"?org_club_members"?\b/i', $sql)) {
            return;
        }

        $this->assertAllowed(insert: str_starts_with(strtolower(ltrim($sql)), 'insert'));
    }

    public function assertAllowed(bool $insert): void
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';

            if ($class === ClubMembershipWriter::class && $frame['function'] === 'request' && $insert) {
                return;
            }

            if ($class === ClubMembershipWriter::class && in_array($frame['function'], ['requestAction', 'transitionAction', 'recordParentApproval'], true)) {
                return;
            }
            if ($class === NamedStateMachine::class && $frame['function'] === 'writeStatus' && ! $insert) {
                return;
            }

            if ($insert && getenv('APP_ENV') === 'testing' && is_a($class, Factory::class, true)) {
                return;
            }
        }

        throw new LogicException('club-membership-write-outside-service');
    }
}
