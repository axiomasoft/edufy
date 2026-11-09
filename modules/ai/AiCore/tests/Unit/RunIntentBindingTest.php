<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Run\RunIntentBinding;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Pure binding arithmetic/identity checks; real custody/effects are covered by scoped PG/Commerce cases. */
final class RunIntentBindingTest extends ServiceTestCase
{
    public static function quotes(): array
    {
        return [['0.0001', 1, true], ['10.0000', 100000, true], ['900719925474.0993', 9007199254740993, true],
            ['922337203685477.5807', PHP_INT_MAX, true], ['922337203685477.5808', PHP_INT_MAX, false]];
    }

    #[DataProvider('quotes')]
    public function test_quotes_compare_exactly_without_float_or_integer_saturation(string $quote, int $minor, bool $matches): void
    {
        [$execution, $task, $intent] = $this->binding();
        $task->credits_cost = $quote;
        $intent->amount_minor = $minor;
        self::assertSame($matches, RunIntentBinding::matchesTask($task, $intent));
        self::assertSame($matches, RunIntentBinding::matchesExecution($execution, $task, $intent));
    }

    public static function drifts(): array
    {
        return [['intent', 'task_id'], ['intent', 'school_id'], ['intent', 'reservation_id'],
            ['intent', 'agent_code'], ['intent', 'account_ref'], ['intent', 'operation_id'], ['intent', 'data_ref'],
            ['task', 'credit_account_id'], ['execution', 'task_id'], ['execution', 'school_id'], ['execution', 'agent_code']];
    }

    #[DataProvider('drifts')]
    public function test_each_existing_custody_binding_must_match(string $record, string $field): void
    {
        [$execution, $task, $intent] = $this->binding();
        self::assertTrue(RunIntentBinding::matchesExecution($execution, $task, $intent));
        match ($record) {
            'intent' => $intent->{$field} = 'changed',
            'task' => $task->{$field} = 'changed',
            'execution' => $execution->{$field} = 'changed',
        };
        self::assertFalse(RunIntentBinding::matchesExecution($execution, $task, $intent));
    }

    public function test_legacy_null_operation_identity_is_preserved_and_missing_task_is_not_adopted(): void
    {
        [$execution, $task, $intent] = $this->binding();
        $task->operation_id = null;
        $task->request_hash = null;
        self::assertTrue(RunIntentBinding::matchesExecution($execution, $task, $intent));
        self::assertFalse(RunIntentBinding::matchesExecution($execution, null, $intent));
    }

    private function binding(): array
    {
        $task = (new AiTask)->forceFill(['id' => 'fixture-task', 'school_id' => 'fixture-school',
            'reservation_id' => 'fixture-reservation', 'credit_account_id' => null, 'agent_code' => 'lesson_summary',
            'credits_cost' => '10.0000', 'operation_id' => 'fixture-operation', 'request_hash' => str_repeat('a', 64)]);
        $intent = (new AiRunIntent)->forceFill(['school_id' => 'fixture-school', 'task_id' => $task->id,
            'reservation_id' => $task->reservation_id, 'agent_code' => $task->agent_code, 'account_ref' => 'school:fixture-school',
            'amount_minor' => 100000, 'operation_id' => $task->operation_id, 'data_ref' => $task->request_hash]);
        $execution = (new AiRunExecution)->forceFill(['school_id' => $task->school_id, 'task_id' => $task->id, 'agent_code' => $task->agent_code]);

        return [$execution, $task, $intent];
    }
}
