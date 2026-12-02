<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Enrollment;

use Contingent\Application\Enrollment\ActivateEnrollment;
use Contingent\Application\Enrollment\EnrollmentWriter;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use LogicException;

final class EnrollmentWriteGuard
{
    /** Canonical consumers from FSM-02/04/05/08/09/10; no wildcard edge grants. */
    private const EDGES = [
        'closeSchoolEpisode' => ['transfer.cancel', 'transfer.complete', 'expulsion.finalize', 'promotion.graduate'],
        'openSchoolEpisode' => ['transfer.accept'],
        'markSchoolStatus' => ['leave.grant', 'leave.return'],
        'closeClassEnrollment' => ['transfer.cancel', 'promotion.promote_conditionally', 'promotion.retain_after_debt', 'transfer.complete', 'expulsion.finalize', 'class_transfer.execute', 'leave.grant', 'promotion.promote', 'promotion.retain', 'promotion.graduate', 'form.switch_to_alternative', 'form.attestation_close'],
        'openClassEnrollment' => ['promotion.promote_conditionally', 'promotion.retain_after_debt', 'class_transfer.assign', 'class_transfer.execute', 'leave.return', 'promotion.promote', 'promotion.retain', 'form.return_to_regular', 'form.attestation_open'],
        'openLeaveEpisode' => ['leave.open_episode'],
        'extendLeaveEpisode' => ['leave.extend'],
        'closeLeaveEpisode' => ['transfer.cancel', 'leave.close_episode', 'transfer.complete', 'expulsion.finalize'],
        'changeEducationForm' => ['form.change', 'form.switch_to_alternative', 'form.return_to_regular'],
    ];

    public function check(string $sql): void
    {
        if (DB::connection()->pretending()) {
            return;
        }
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        // This exact owning migration installs trigger definitions containing TRUNCATE/DML tokens.
        // It performs no source DML. Do not interpret its function bodies as application writes.
        if (str_starts_with(ltrim($sql), 'LOCK TABLE school.idt_school_enrollments, school.idt_student_enrollments IN SHARE ROW EXCLUSIVE MODE;')) {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                $class = $frame['class'] ?? '';
                if (is_subclass_of($class, Migration::class) && $frame['function'] === 'up'
                    && str_ends_with((string) (new \ReflectionClass($class))->getFileName(), '/database/migrations/2026_11_07_040000_create_enrollment_capture.php')) {
                    return;
                }
            }
        }
        if ($sql === 'UPDATE idt_enrollment_leaves AS l SET school_id = e.school_id FROM idt_school_enrollments AS e WHERE e.id = l.enrollment_id') {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                $class = $frame['class'] ?? '';
                if (is_subclass_of($class, Migration::class)
                    && ($frame['function']) === 'up'
                    // the module is installed under the app's vendor/ (path package), so match the module-relative path.
                    && str_ends_with((string) (new \ReflectionClass($class))->getFileName(), '/database/migrations/2026_09_14_060103_add_school_id_and_open_episode_unique_to_idt_enrollment_leaves.php')) {
                    return;
                }
            }
        }

        $table = 'idt_(?:(?:school|student)_enrollments|enrollment_leaves)';
        if (preg_match('/\btruncate\b/i', $sql) && preg_match('/\b'.$table.'\b/i', $sql)) {
            $this->assertAllowed(insert: false);
        }
        if (preg_match('/\b(insert\s+into|update(?:\s+only)?|delete\s+from(?:\s+only)?|merge\s+into(?:\s+only)?|copy)\s+\(?\s*(?:"?[a-z_][a-z0-9_]*"?\.)?"?'.$table.'"?\b/i', $sql, $match)) {
            $this->assertAllowed(insert: str_starts_with(strtolower($match[1]), 'insert'));
        }
    }

    public function assertOperation(string $operation): void
    {
        $this->assertAllowed(insert: false, operation: $operation, fixtures: false);
    }

    public function assertAllowed(bool $insert, ?string $operation = null, bool $fixtures = true): void
    {
        $writer = null;
        $action = false;
        foreach (debug_backtrace() as $frame) {
            $class = $frame['class'] ?? '';
            $method = $frame['function'];
            // Historical/intentionally broken rows exist only in an isolated *_test database: factory inserts, and the
            // module test fixture runner (matched by its test namespace suffix; production never references it).
            if ($fixtures && getenv('APP_ENV') === 'testing' && str_ends_with(DB::connection()->getDatabaseName(), '_test')
                && (($insert && is_a($class, Factory::class, true)) || (str_ends_with($class, '\\Tests\\Support\\EnrollmentFixture') && $method === 'run'))) {
                return;
            }
            if ($class === EnrollmentWriter::class && isset(self::EDGES[$method])) {
                $writer ??= $method;
            }
            if ($class === ActivateEnrollment::class && $method === 'persistEnrollment' && $insert) {
                $writer ??= 'activate';
            }
            if (is_a($class, StateMachinePort::class, true) && $method === 'runAction') {
                $action = true;
            }
            if (is_a($class, StateMachinePort::class, true) && $method === 'writeStatus') {
                $edge = $this->edgeFromMachineFrame();
                if ($edge !== null && in_array($edge, ['leave.grant', 'leave.return'], true)) {
                    return;
                }
            }
            // Stop at the nearest engine invocation: an inner Guard cannot inherit the outer Action.
            if (is_a($class, StateMachinePort::class, true) && in_array($method, ['fire', 'create'], true)) {
                $edge = $frame['args'][0] ?? null;
                $allowed = $writer === 'activate' ? ['enrollment.activate'] : (self::EDGES[$writer ?? ''] ?? []);
                if ($action && $writer !== null && ($operation === null || $writer === $operation) && in_array($edge, $allowed, true)) {
                    return;
                }
                break;
            }
        }
        throw new LogicException('enrollment-write-outside-named-edge');
    }

    private function edgeFromMachineFrame(): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
            if (! array_key_exists('class', $frame) || ! is_a($frame['class'], StateMachinePort::class, true)) {
                continue;
            }
            if ($frame['function'] !== 'fire') {
                continue;
            }

            return is_string($frame['args'][0] ?? null) ? $frame['args'][0] : null;
        }

        return null;
    }
}
