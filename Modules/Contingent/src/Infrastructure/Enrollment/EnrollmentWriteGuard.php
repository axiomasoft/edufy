<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Enrollment;

use Contingent\Application\Enrollment\ActivateEnrollment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Infrastructure\StateMachine\NamedStateMachine;

final class EnrollmentWriteGuard
{
    public function check(string $sql): void
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql);
        if (preg_match('/\btruncate\b/i', $sql) && preg_match('/\bidt_(?:school|student)_enrollments\b/i', $sql)) {
            $this->assertAllowed(insert: false);
        }
        if (preg_match('/\b(insert\s+into|update(?:\s+only)?|delete\s+from(?:\s+only)?|merge\s+into(?:\s+only)?|copy)\s+\(?\s*(?:"?[a-z_][a-z0-9_]*"?\.)?"?idt_(?:school|student)_enrollments"?\b/i', $sql, $match)) {
            $this->assertAllowed(insert: str_starts_with(strtolower($match[1]), 'insert'));
        }
    }

    public function assertAllowed(bool $insert): void
    {
        $action = false;
        $machine = null;
        // Arguments are inspected only in memory to identify the actual edge; never logged.
        foreach (debug_backtrace() as $frame) {
            $class = $frame['class'] ?? '';
            $method = $frame['function'] ?? '';
            $action = $action || ($class === ActivateEnrollment::class && $method === 'persist');
            if ($machine === null && $class === NamedStateMachine::class && $method === 'create') {
                $machine = ($frame['args'][0] ?? null) === 'enrollment.activate' && ($frame['args'][1] ?? null) === 'enrollment';
            }
            // Test-only fixtures находятся вне production autoload; нет неявного grant всему tests/.
            if (getenv('APP_ENV') === 'testing' && str_ends_with(DB::connection()->getDatabaseName(), '_test') && ($class === 'Tests\Support\EnrollmentFixture' && $method === 'run'
                || ($insert && is_a($class, Factory::class, true)))) {
                return;
            }
        }
        if ($insert && $action && $machine) {
            return;
        }

        throw new LogicException('enrollment-write-outside-named-edge');
    }
}
