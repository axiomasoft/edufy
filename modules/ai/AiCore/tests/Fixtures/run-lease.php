<?php

declare(strict_types=1);

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Application\Run\ReconcileRunIntents;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\SettleRunExecution;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Tests\Support\AiPolicy;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 5).'/apps/ai/vendor/autoload.php';
ServiceWorker::boot();
if (getenv('APP_ENV') !== 'testing' || DB::selectOne('SELECT session_user AS login')->login !== getenv('EDUFY_TEST_OWNER_RUNTIME')) {
    throw new RuntimeException('AI lease fixture requires its canonical owning runtime LOGIN.');
}
require dirname(__DIR__).'/Support/AiPolicy.php';
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (isset($input['now'])) {
    CarbonImmutable::setTestNow($input['now']);
    Carbon::setTestNow($input['now']);
}
AiPolicy::forPlatform();
putenv('AI_COMMERCE_URL='.$input['url']);
putenv('AI_COMMERCE_CREDENTIAL='.$input['secret']);
$trace = static function (array $entry) use ($input): void {
    file_put_contents($input['trace'], json_encode($entry + ['pid' => getmypid(), 'login' => DB::selectOne('SELECT session_user AS login')->login,
        'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
};
$wait = static function (string $path): void {
    $deadline = microtime(true) + 20;
    while (! is_file($path)) {
        microtime(true) < $deadline || throw new RuntimeException('Named provider/transport barrier timed out.');
        usleep(10_000);
    }
};
$actual = app(CommerceReservations::class);
$port = new class($actual, $input, $trace, $wait) implements CommerceReservations
{
    public function __construct(private CommerceReservations $actual, private array $input, private Closure $trace, private Closure $wait) {}

    public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
    {
        in_array($this->input['action'], ['reserve', 'intents'], true)
            || throw new LogicException('Lease/settlement fixture cannot admit a new obligation.');
        ($this->trace)(['call' => 'reserve', 'operation_id' => $operationId, 'amount_minor' => $amountMinor]);
        $answer = $this->actual->reserve($operationId, $accountRef, $amountMinor, $purpose, $leaseSeconds);

        return ($this->input['lose_reserve_reply'] ?? false) ? ReservationAnswer::unknown('named_lost_reserve_reply') : $answer;
    }

    public function status(string $reservationId): ReservationAnswer
    {
        ($this->trace)(['call' => 'status']);
        if ($this->input['unknown_status'] ?? false) {
            return ReservationAnswer::unknown('named_unavailable_status');
        }
        $answer = $this->actual->status($reservationId);
        if (isset($this->input['status_barrier'])) {
            touch($this->input['status_barrier'].'.entered');
            ($this->wait)($this->input['status_barrier']);
        }

        return $answer;
    }

    public function renew(string $operationId, string $reservationId, int $leaseSeconds): ReservationAnswer
    {
        ($this->trace)(['call' => 'renew', 'operation_id' => $operationId]);
        $answer = $this->actual->renew($operationId, $reservationId, $leaseSeconds);
        if ($this->input['kill_after_renew'] ?? false) {
            posix_kill(getmypid(), SIGKILL);
        }

        return ($this->input['lose_renew_reply'] ?? false) ? ReservationAnswer::unknown('named_lost_renew_reply') : $answer;
    }

    public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer
    {
        ($this->trace)(['call' => 'capture', 'operation_id' => $operationId]);
        if ($this->input['skip_capture'] ?? false) {
            return ReservationAnswer::unknown('named_not_delivered_capture');
        }
        $answer = $this->actual->capture($operationId, $reservationId, $amountMinor);

        return ($this->input['lose_capture_reply'] ?? false) ? ReservationAnswer::unknown('named_lost_capture_reply') : $answer;
    }

    public function release(string $operationId, string $reservationId): ReservationAnswer
    {
        ($this->trace)(['call' => 'release', 'operation_id' => $operationId]);

        $answer = $this->actual->release($operationId, $reservationId);

        return ($this->input['lose_release_reply'] ?? false) ? ReservationAnswer::unknown('named_lost_release_reply') : $answer;
    }
};
app()->instance(CommerceReservations::class, $port);
if ($input['kill_after_confirmation_commit'] ?? false) {
    Event::listen(TransactionCommitted::class, function () use ($input, $trace): void {
        if (DB::transactionLevel() === 0 && AiRunIntent::query()->where('ai_run_intents.school_id', $input['school'])
            ->where('settlement_outcome', 'confirmed')->exists()) {
            $trace(['call' => 'confirmation_committed']);
            posix_kill(getmypid(), SIGKILL);
        }
    });
}
if ($input['kill_after_result_commit'] ?? false) {
    Event::listen(TransactionCommitted::class, function () use ($input, $trace): void {
        if (DB::transactionLevel() === 0 && AiRunExecution::query()->where('ai_run_executions.school_id', $input['school'])
            ->whereKey($input['execution'])->where('state', AiRunExecution::READY)->exists()) {
            $trace(['call' => 'result_committed']);
            posix_kill(getmypid(), SIGKILL);
        }
    });
}
app()->instance(LlmPort::class, new class($input, $trace, $wait) implements LlmPort
{
    public function __construct(private array $input, private Closure $trace, private Closure $wait) {}

    public function complete(string $prompt, array $options = []): LlmResult
    {
        ($this->trace)(['call' => 'provider', 'attempt' => $options['idempotency_key']]);
        touch($this->input['provider'].'.entered');
        ($this->wait)($this->input['provider']);
        if (trim(file_get_contents($this->input['provider'])) === 'unknown') {
            throw new RuntimeException('Named unknown provider outcome.');
        }

        return new LlmResult('{"preview":"controlled completion"}', 'named-blocking-provider-fixture', 2, 3, 4);
    }
});
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    if ($input['action'] === 'reserve') {
        $intent = app(ReserveRunIntent::class)->execute($input['school'], $input['intent']);

        return ['state' => $intent->state, 'reason' => $intent->reason];
    } elseif ($input['action'] === 'intents') {
        return ['report' => app(ReconcileRunIntents::class)->execute($input['school'])];
    } elseif ($input['action'] === 'work') {
        try {
            app(ExecuteRunExecution::class)->execute($input['school'], $input['execution']);
        } catch (ValidationException $error) {
            if (! ($input['expect_dispatch_denied'] ?? false)) {
                throw $error;
            }

            return ['dispatch' => 'denied', 'fields' => array_keys($error->errors())];
        }
    } elseif ($input['action'] === 'sweep') {
        return ['swept' => app(SweepStaleRunsJob::class)->sweep($input['school'])];
    } elseif ($input['action'] === 'settle') {
        app(SettleRunExecution::class)->execute($input['school'], $input['execution'], $input['settlement'] ?? 'capture');
    } else {
        $command = $input['action'] === 'lease' ? 'ai:runs:leases' : 'ai:runs:reconcile';
        $exit = Artisan::call($command, ($input['all_schools'] ?? false) ? [] : ['schoolId' => $input['school']]);

        return ['exit' => $exit, 'report' => json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)];
    }

    return ['state' => AiRunExecution::query()->where('ai_run_executions.school_id', $input['school'])->whereKey($input['execution'])->sole()->state];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
