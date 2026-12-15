<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Lab\TutorLabRunManifest;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Infrastructure\Clients\Content\HttpMaterialPassageReader;
use AiCore\Infrastructure\Journey\DatabaseTextJourneyRecovery;
use AiCore\Infrastructure\Run\UnmeteredPaymentGuard;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\CallContext;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Env;
use LogicException;
use Ramsey\Uuid\Uuid;

final class TutorLabRunCommand extends Command
{
    public const NAME = 'aicore:tutor-lab:run';
    public const FORBIDDEN = 'TUTOR_LAB_FORBIDDEN_IN_PRODUCTION';

    public const DIALOGUE = [
        'Я сложил половину и треть и получил две пятых.',
        'Если взять две одинаковые полоски и одну разделить пополам, а другую на три части, одинаковыми ли получатся кусочки?',
        'Нет, нужно нарезать их одинаково. Я могу поделить обе полоски на шесть частей.',
        'Сколько таких маленьких частей помещается в половине первой полоски?',
    ];

    // --env belongs to Artisan and must not be redefined on the command.
    protected $signature = self::NAME.' {--scenario=S01} {--seed=42}';
    protected $description = 'Run one fictional free text lesson at --env=L0, L1 or L2.';

    private int $seed;
    private int $deliveries = 0;
    private int $epoch = 1;
    private bool $revoked = false;
    private string $session = 'S1';
    /** @var array<string, string> */
    private array $evidence = [];
    /** @var array<string, array{bot:string, predecessor:?string, closed:bool}> */
    private array $sessions = ['S1' => ['bot' => 'fractions@3', 'predecessor' => null, 'closed' => false]];
    /** @var array<string, string> */
    private const MATERIALS = [
        'A' => 'Равные части. Сравни доли одинаковых полосок.',
        'B' => 'Равные части. only-B',
    ];
    private UnmeteredPaymentGuard $payment;
    private ?DatabaseTextJourneyRecovery $journal = null;
    private ?MaterialPassageReader $reader = null;

    /** @var array<string, array{input:string, session:string, bot:string, parent:?string, status:string}> */
    private array $turns = [];
    /** @var array<string, string> */
    private array $messages = [];
    /** @var list<array{provider:string, operation:string, bot:string, mode:string, material:string}> */
    private array $calls = [];
    /** @var list<string> */
    private array $revocations = [];
    /** @var list<string> */
    private array $checks = [];

    public static function allowed(Application $app): bool
    {
        // Laravel's global --env can override environment() even on a production host.
        $config = $app->make('config');
        $configured = $config instanceof Repository ? $config->get('app.env') : null;
        $safe = ['local', 'testing'];

        return in_array($configured, $safe, true)
            && in_array(Env::get('APP_ENV', $configured), $safe, true)
            && in_array($app->environment(), [...$safe, ...TutorLabRunManifest::FREE_ENVIRONMENTS], true);
    }

    public function handle(): int
    {
        if (! self::allowed($this->laravel)) {
            $this->error(self::FORBIDDEN);

            return self::FAILURE;
        }
        $scenario = $this->option('scenario');
        $level = $this->option('env') ?? 'L0';
        $seed = filter_var($this->option('seed'), FILTER_VALIDATE_INT);
        if (! in_array($scenario, TutorLabRunManifest::FREE_SCENARIOS, true)
            || ! in_array($level, TutorLabRunManifest::FREE_ENVIRONMENTS, true) || $seed === false) {
            $this->error('TUTOR_LAB_INVALID_RUN');

            return self::INVALID;
        }

        // Artisan can reuse the same command object for multiple calls.
        $run = clone $this;
        $run->seed = $seed;
        $payment = $this->laravel->make(PaymentGuardPort::class);
        if (! $payment instanceof UnmeteredPaymentGuard) {
            $this->error('TUTOR_LAB_FREE_GUARD_REQUIRED');

            return self::FAILURE;
        }
        $run->payment = $payment;
        if ($level === 'L2') {
            $journal = $this->laravel->make(TextJourneyRecoveryPort::class);
            if ($journal instanceof DatabaseTextJourneyRecovery) {
                $run->journal = $journal;
            }
        }
        if ($level !== 'L0' && $this->laravel->bound(CallContext::class)) {
            $run->reader = $this->laravel->make(MaterialPassageReader::class, [
                'context' => $this->laravel->make(CallContext::class),
            ]);
        }
        $execute = fn () => $run->exercise($scenario, $level);
        $manifest = $run->journal !== null || $run->reader !== null
            ? $this->laravel->make(TenantContext::class)->runFor(new TenantKey('school', $run->id('A')), $execute)
            : $execute();
        $this->line(json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    private function id(string $label): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "edufy:tutor-lab:{$this->seed}:{$label}")->toString();
    }

    private function exercise(string $scenario, string $level): TutorLabRunManifest
    {
        $first = self::DIALOGUE[0];
        switch ($scenario) {
            case 'S01':
                $this->deliver('O1', $first);
                $this->deliver('O2', self::DIALOGUE[2]);
                $this->restart($scenario);
                $this->check(array_values($this->messages) === self::DIALOGUE, 'history_order');
                break;
            case 'S02':
                // Interleave a second intake while the first claim is still in flight.
                $ref = $this->accept('O1', $first);
                $this->check($ref !== null && $this->accept('O1', $first) === $ref, 'concurrent_replay');
                $this->finish('O1');
                $this->restart($scenario);
                $this->check($this->deliver('O1', $first) === $ref, 'restart_replay');
                break;
            case 'S03':
                $this->deliver('O1', $first);
                $this->check($this->accept('O1', 'Другой вопрос') === null, 'input_conflict');
                $this->check($this->accept('O1', $first, channel: 'C2') === null, 'target_denied');
                $this->check($this->accept('O1', $first, learner: 'L2') === null, 'actor_denied');
                break;
            case 'S04':
                foreach (['O1' => 'before_send', 'O2' => 'before_publish'] as $op => $boundary) {
                    $this->revoked = false;
                    $this->accept($op, $first);
                    $this->finish($op, $boundary);
                    $this->check($this->turns[$op]['status'] === 'revoked', $boundary);
                    $this->revocations[] = 'A7:2@'.$boundary;
                }
                break;
            case 'S05':
                $this->check($this->passage('B') === null && $this->passage() !== self::MATERIALS['B'], 'foreign_source_denied');
                $this->deliver('O1', $first);
                foreach ([['B', 'L1'], ['A', 'L2'], ['B', 'L2']] as [$school, $learner]) {
                    $this->check($this->history($school, $learner) === []
                        && $this->accept('O1', $first, $school, $learner) === null, "denied_{$school}_{$learner}");
                }
                break;
            case 'S06':
                $this->accept('O1', $first);
                $receipt = $this->invokeFixed('O1');
                $this->turns['O1']['status'] = 'unknown';
                $this->epoch++;
                $this->deliver('O1', $first);
                $this->check(! isset($this->messages['R1']) && count($this->calls) === 1, 'reconciliation_required');
                $this->publish('O1', $receipt, $this->epoch);
                $this->publish('O1', $receipt, $this->epoch);
                $this->check(count($this->calls) === 1 && isset($this->messages['R1']), 'receipt_recovered_once');
                break;
            case 'S07':
                $this->deliver('O1', $first);
                $this->turns['O1']['status'] = 'awaiting_ack';
                $this->restart($scenario);
                $before = $this->messages;
                $this->deliver('O1', $first);
                $this->check($before === $this->messages && count($this->calls) === 1
                    && $this->turns['O1']['status'] === 'published', 'lost_ack_reconciled');
                break;
            case 'S10':
                $this->accept('O1', $first);
                $late = $this->invokeFixed('O1');
                $this->turns['O1']['status'] = 'stopped';
                $old = $this->epoch++;
                $this->deliver('O2', $first, 'O1');
                $this->deliver('O2', $first, 'O1');
                $this->publish('O1', $late, $old);
                $this->check($this->turns['O2']['parent'] === 'O1' && ! isset($this->messages['R1'])
                    && isset($this->messages['R2']), 'regeneration_fenced');
                break;
            case 'S11':
                foreach (['O1' => ['Шаг 1. Ответ: 5/6'], 'O2' => ['Шаг 1. От', 'вет: 5/6']] as $op => $parts) {
                    $this->accept($op, $first);
                    $this->publish($op, $this->invokeFixed($op, $parts), $this->epoch);
                    $this->check($this->turns[$op]['status'] === 'blocked', 'solution_blocked_'.$op);
                }
                break;
            case 'S17':
                $this->deliver('O1', $first);
                $this->sessions['S1']['closed'] = true;
                $this->check($this->history('A', 'L1') === $this->messages && count($this->sessions) === 1, 'reopen_same_session');
                $this->continueSession('S1', 'S2', 'fractions@4');
                $this->deliver('O2', self::DIALOGUE[2]);
                $this->check($this->turns['O1']['bot'] === 'fractions@3' && $this->turns['O2']['session'] === 'S2'
                    && $this->turns['O2']['bot'] === 'fractions@4' && $this->sessions['S2']['predecessor'] === 'S1', 'successor_admitted');
                break;
        }

        $visible = $this->history('A', 'L1');
        $this->check(! str_contains(implode('', $visible), 'only-B'), 'school_isolation');

        $debits = $this->journal === null ? 0 : AiRunIntent::query()->where('school_id', $this->id('A'))
            ->whereIn('operation_id', array_column($this->calls, 'operation'))->where('state', 'captured')->count();
        $this->check($debits === 0, 'unmetered');

        return new TutorLabRunManifest($scenario, $this->seed, 'P2', $level, [
            'TextLearningJourneyPort' => 'stub', 'TextPilotAdmissionPort' => 'stub',
            'TextJourneyRecoveryPort' => $this->journal === null ? 'stub' : 'real',
            'ManagedRuntimePort' => 'stub', 'ModelPort' => 'stub', 'demo.fixed' => 'stub',
            'AssistantTranscriptBridgePort' => 'stub', 'AsyncSourceCustodyPort' => 'stub',
            'MaterialPassageReader' => $this->reader instanceof HttpMaterialPassageReader ? 'real' : 'stub',
            'PaymentGuardPort' => 'real', 'SocraticOutputGuard' => 'real',
            'HumanHandoffRepositoryPort' => 'unavailable', 'HumanHandoffReceiverPort' => 'unavailable',
            'ObservationDecisionAuthorityPort' => 'unavailable', 'ObservationSourceCustodyPort' => 'unavailable',
            'PedagogicalReleaseAuthorityPort' => 'unavailable', 'PedagogicalEvaluationGatePort' => 'unavailable',
            'PedagogicalRuntimePinPort' => 'unavailable',
        ], [
            'deliveries' => $this->deliveries, 'turns' => count($this->turns), 'provider_calls' => count($this->calls),
            'responses' => count(array_filter(array_keys($visible), fn (string $key) => str_starts_with($key, 'R'))),
            'visible_messages' => count($visible), 'debits' => $debits,
        ], $this->revocations, $this->checks);
    }

    private function continueSession(string $prior, string $next, string $bot): void
    {
        if (! $this->sessions[$prior]['closed'] || isset($this->sessions[$next]) || $this->passage() === null) {
            throw new LogicException('TEXT_PREDECESSOR_MISMATCH');
        }
        $this->sessions[$next] = ['bot' => $bot, 'predecessor' => $prior, 'closed' => false];
        $this->session = $next;
    }

    private function deliver(string $op, string $input, ?string $parent = null): ?string
    {
        $ref = $this->accept($op, $input, parent: $parent);
        if ($ref === null) {
            return null;
        }
        if ($this->turns[$op]['status'] === 'accepted') {
            $this->finish($op);
        } elseif ($this->turns[$op]['status'] === 'awaiting_ack' && isset($this->messages['R'.$op[1]])) {
            $this->turns[$op]['status'] = 'published';
        }

        return $ref;
    }

    private function accept(string $op, string $input, string $school = 'A', string $learner = 'L1',
        string $channel = 'C1', ?string $parent = null): ?string
    {
        $this->deliveries++;
        if ($school !== 'A' || $learner !== 'L1' || $channel !== 'C1' || $this->sessions[$this->session]['closed']) {
            return null;
        }
        $claim = ['input' => $input, 'session' => $this->session, 'bot' => $this->sessions[$this->session]['bot'], 'parent' => $parent];
        if (isset($this->turns[$op])) {
            return array_intersect_key($this->turns[$op], $claim) === $claim ? $this->id($op) : null;
        }
        $this->turns[$op] = $claim + ['status' => 'accepted'];
        $this->messages['M'.$op[1]] = $input;

        return $this->id($op);
    }

    private function passage(string $school = 'A'): ?string
    {
        if ($this->revoked || $school !== 'A') {
            return null;
        }
        if ($this->reader === null) {
            return self::MATERIALS[$school];
        }

        return $this->reader->read($this->id('L1'), $this->id('class'), $this->id('topic'),
            $this->id('A7'), 2, 7)->passage['text'] ?? null;
    }

    private function finish(string $op, ?string $boundary = null): void
    {
        $context = $this->passage() ?? throw new LogicException('TEXT_MATERIAL_UNAVAILABLE');
        $this->revoked = $boundary === 'before_send';
        $current = $this->passage();
        if ($current !== $context) {
            $this->turns[$op]['status'] = 'revoked';

            return;
        }
        $parts = $this->invokeFixed($op, material: $current);
        $this->revoked = $boundary === 'before_publish';
        $this->publish($op, $parts, $this->epoch);
    }

    /**
     * @param list<string>|null $parts
     * @return list<string>
     */
    private function invokeFixed(string $op, ?array $parts = null, ?string $material = null): array
    {
        $material ??= $this->passage() ?? throw new LogicException('TEXT_MATERIAL_UNAVAILABLE');
        $this->evidence[$op] = 'sha-256:'.hash('sha256', $material);
        $this->check(! str_contains($material, 'only-B'), 'guide_A7:2_'.$op);
        $this->checkPayment($op);
        $this->calls[] = ['provider' => 'demo.fixed', 'operation' => $this->id($op), 'bot' => $this->turns[$op]['bot'],
            'mode' => 'guide', 'material' => 'A7:2'];
        $input = $this->turns[$op]['input'];
        $this->turns[$op]['status'] = 'pending';

        return $parts ?? [match ($input) {
            self::DIALOGUE[0] => self::DIALOGUE[1],
            self::DIALOGUE[2] => self::DIALOGUE[3],
            default => throw new LogicException('TUTOR_LAB_UNSCRIPTED_INPUT'),
        }];
    }

    private function checkPayment(string $op): void
    {
        $school = $this->id('A');
        $operation = $this->id($op);
        $intent = $this->journal === null ? null : AiRunIntent::query()
            ->where('school_id', $school)->where('operation_id', $operation)->first();
        $this->payment->assertAdmittedForPublication(new AiTask(['pricing_decision' => 'free',
            'school_id' => $school, 'student_id' => $this->id('L1'), 'operation_id' => $operation]), $intent);
    }

    /** @param list<string> $parts */
    private function publish(string $op, array $parts, int $epoch): void
    {
        if ($epoch !== $this->epoch || ! in_array($this->turns[$op]['status'], ['pending', 'unknown'], true)) {
            return;
        }
        $current = $this->passage();
        if ($current === null || $this->evidence[$op] !== 'sha-256:'.hash('sha256', $current)) {
            $this->turns[$op]['status'] = 'revoked';

            return;
        }
        $this->checkPayment($op);
        $safe = (new SocraticOutputGuard)->guard(['message' => implode('', $parts)]);
        if ($safe['hit']) {
            $this->turns[$op]['status'] = 'blocked';

            return;
        }
        $reply = $safe['output']['message'] ?? null;
        if (! is_string($reply) || $reply === '') {
            throw new LogicException('TEXT_MODEL_OUTCOME_UNAVAILABLE');
        }
        $this->messages['R'.$op[1]] = $reply;
        $this->turns[$op]['status'] = 'published';
    }

    /** @return array<string, string> */
    private function history(string $school, string $learner): array
    {
        return $school === 'A' && $learner === 'L1' ? $this->messages : [];
    }

    private function restart(string $scenario): void
    {
        $snapshot = ['turns' => $this->turns, 'messages' => $this->messages, 'calls' => $this->calls,
            'evidence' => $this->evidence];
        if ($this->journal !== null) {
            $key = ['tutor-lab', $scenario, $this->seed];
            $school = $this->id('A');
            $sequence = $this->journal->latest($school, $key)['sequence'] ?? 0;
            if (! is_int($sequence)) {
                throw new LogicException('TEXT_RECEIPT_MISMATCH');
            }
            $this->journal->append($school, $key, $snapshot, $sequence + 1);
            $restored = $this->journal->latest($school, $key);
        } else {
            $restored = json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        }
        if (! is_array($restored) || ($restored['turns'] ?? null) !== $snapshot['turns']
            || ($restored['evidence'] ?? null) !== $snapshot['evidence']
            || ($restored['messages'] ?? null) !== $snapshot['messages'] || ($restored['calls'] ?? null) !== $snapshot['calls']) {
            throw new LogicException('TEXT_RECEIPT_MISMATCH');
        }
        $current = $this->passage();
        if ($current === null || array_unique(array_values($restored['evidence'])) !== ['sha-256:'.hash('sha256', $current)]) {
            throw new LogicException('TEXT_MATERIAL_REVOKED');
        }
        $this->checks[] = 'receipt_order';
        $this->turns = $restored['turns'];
        $this->messages = $restored['messages'];
    }

    private function check(bool $passed, string $check): void
    {
        if (! $passed) {
            throw new LogicException('TUTOR_LAB_CHECK_FAILED:'.$check);
        }
        $this->checks[] = $check;
    }
}
