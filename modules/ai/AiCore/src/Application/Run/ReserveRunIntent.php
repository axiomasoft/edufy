<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\ControLLM\CommerceWireQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\RateCardAdminService;
use ControLLM\Contracts\Data\AttributionContext;
use ControLLM\Contracts\Data\Modality;
use ControLLM\Contracts\Data\ModelCapabilities;
use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\UpperBoundRequest;
use ControLLM\Contracts\Data\UsageUpperBounds;
use ControLLM\Contracts\Math\OutputClampingCalculator;
use ControLLM\Ledger\ReservationCoordinator;
use ControLLM\Ledger\ReserveCallCommand;
use ControLLM\Ledger\ReserveDeniedException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Step 2 — ask commerce to reserve with the intent's operation id, outside any local transaction, then
 * persist the answer. An unknown answer (timeout, lost reply) is persisted as reserve_unknown and retried with the SAME
 * operation id, so commerce returns the reservation it may already hold instead of reserving twice.
 */
final readonly class ReserveRunIntent
{
    public const LEASE_SECONDS = 900;

    public const MAX_ATTEMPTS = 5;

    // Stop before Commerce's 30-day command-receipt retention boundary, as Content does.
    public const REPLAY_DAYS = 29;

    public function __construct(private CommerceReservations $reservations, private ?string $coordinator = null) {}

    public static function assertTextOnly(string $sku, bool $stream = false): void
    {
        if (preg_match('/(?:^|[.:_\/-])(?:voice|loqum)(?:$|[.:_\/-])/i', $sku)) {
            throw new LogicException('PAID_VOICE_DISABLED_V1');
        }
        if ($stream) {
            throw new LogicException('PAID_TEXT_STREAMING_DISABLED_V1');
        }
    }

    public static function assertProtocol(AiRunIntent $intent, string $coordinator): void
    {
        if ($intent->protocol_version !== $coordinator || $coordinator !== ($intent->controllm_plan === null ? 'v1' : 'v2')) {
            throw new LogicException('Run coordinator protocol mismatch.');
        }
    }

    public static function priceTask(AiTask $task): void
    {
        $task->pricing_decision = 'paid';
        if ($task->reservation_id === null && $task->credit_account_id === null
            && AiAgent::query()->whereKey($task->agent_id)->where('code', $task->agent_code)
                ->where('is_active', true)->where('credit_price', '0.0000')->sharedLock()->first() !== null) {
            $task->pricing_decision = 'free';
        }
    }

    /** QueueRunExecution creates the inbox row in the same transaction as the task and intent link. */
    public static function bindExecution(AiRunExecution $execution): void
    {
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $execution->school_id)
            ->where('task_id', $execution->task_id)->lockForUpdate()->first();
        if ($intent === null) {
            return;
        }
        $hash = hash('sha256', $execution->prompt);
        $route = RunPaymentGuard::route($execution->agent_code);
        if (($intent->prompt_hash !== null && $intent->prompt_hash !== $hash)
            || ($intent->route !== null && $intent->route !== $route) || $intent->agent_code !== $execution->agent_code) {
            throw new LogicException('Run admission changed before dispatch.');
        }
        // The legacy reconciler may select capture on any READY result without running policy.
        // Leave selection to the execution worker. Release and local finalization re-enable recovery.
        $intent->update(['prompt_hash' => $hash, 'route' => $route, 'reconcile_enabled' => false]);
    }

    public function admitMetered(AgentRunRequest $request, string $prompt, ?string $studentId, ?string $consent): AiRunIntent
    {
        self::assertTextOnly($request->agentCode, ! empty($request->input['stream']));
        self::assertTextOnly((string) config('aicore.llm.driver'));
        self::assertTextOnly((string) ($request->input['sku'] ?? ''));
        $school = $request->schoolId ?? throw new LogicException('A paid run requires a school.');
        $actor = $request->initiatedBy ?? throw new LogicException('A paid run requires an authorized actor.');
        $op = $request->operationId ?? (string) Str::uuid7();
        $scoped = AiRunIntent::query()->where('ai_run_intents.school_id', $school);
        $existing = (clone $scoped)->where('operation_id', $op)->first();
        if ($existing === null) {
            $driver = config('aicore.llm.driver');
            $model = config('aicore.providers.'.$driver.'.model');
            self::assertTextOnly($model);
            $context = $request->input['service_context'] ?? 'school_lesson';
            $scope = ['account_ref' => 'school:'.$school, 'actor_ref' => 'user:'.$actor, 'feature_key' => 'ai.credits',
                'service_context' => $context, 'beneficiary_ref' => match ($context) {
                    'tutor_workspace' => 'tutor:'.$actor, 'home_homework' => 'student:'.($studentId ?? $actor),
                    'school_lesson' => $studentId === null ? 'school:'.$school : 'student:'.$studentId,
                }];
            $preview = CommerceWireQuotaDebitAdapter::body(app(EdufyTarifflerQuotaDebitAdapter::class)->budgetPreview($op, $scope));
            if (! in_array($model, $preview['allowed_models'], true)) {
                throw ValidationException::withMessages(['credits' => ['Model is outside the authorized plan.']]);
            }
            $signed = json_decode(DB::table('cllm_rate_cards')->where('slug', $preview['rate_card_slug'])
                ->where('entries_json->entry->model', $model)->where('entries_json->entry->provider', $driver)
                ->where('valid_from', '<=', now())->where('valid_until', '>', now())->soleValue('wire_envelope'), true, flags: JSON_THROW_ON_ERROR);
            $card = RateCardAdminService::snapshot($signed);
            $caps = config('aicore.model_bounds.'.$driver);
            if (! is_array($caps) || ($caps['model'] ?? null) !== $model) {
                throw new LogicException('No configured upper bounds for the selected model.');
            }
            $capabilities = new ModelCapabilities($caps['context_tokens'], $caps['output_tokens'], supportsReasoning: $driver === 'gemini',
                maxReasoningTokens: $caps['reasoning_tokens'], jointOutputAndReasoningCap: $card->entry->thinkingIncludedInOutput);
            $proven = [Modality::Text];
            if ($driver === 'gemini' || $card->entry->thinkingIncludedInOutput) {
                $proven[] = Modality::Reasoning;
            }
            // These transports send only text. Use the host-qualified context limit as the input bound.
            $overhead = $caps['prompt_overhead_tokens'] ?? null;
            if (! is_int($overhead) || $overhead < 1 || strlen($prompt) + $overhead > $capabilities->maxContextTokens) {
                throw new LogicException('Prompt exceeds the configured model input bound.');
            }
            $inputBound = strlen($prompt) + $overhead;
            $limit = (new OutputClampingCalculator)->clamp($card, $card->creditPolicy, new UpperBoundRequest(
                inputTokensUpper: $inputBound, cachedInputTokensUpper: $inputBound,
                cacheWriteTokensUpper: $driver === 'anthropic' ? $inputBound : 0,
                requestedMaxOutputTokens: min(4096, $capabilities->maxOutputTokens), requestedMaxReasoningTokens: $caps['reasoning_tokens'],
                requestedCombinedCap: $capabilities->maxOutputTokens, hardStop: $preview['hard_stop'], capabilities: $capabilities,
                provenModalities: $proven, safetyMarginBps: 9500), $preview['max_allowed_credits_minor']);
            if (! $limit->admitted || $limit->maxOutputTokens < 1 || $limit->estimatedCreditsMinor === '0'
                || bccomp($limit->estimatedCreditsMinor, '99999999999999', 0) > 0) {
                throw ValidationException::withMessages(['credits' => ['The provider upper bound exceeds the available budget.']]);
            }
            $plan = ['scope' => $scope, 'signed' => $signed, 'max_output' => $limit->maxOutputTokens, 'max_reasoning' => $limit->maxReasoningTokens,
                'bounds' => $limit->upperBoundUsage->toArray(), 'modalities' => array_column($proven, 'value'), 'physical_call_id' => (string) Str::uuid7()];
            $existing = $scoped->firstOrCreate(['school_id' => $school, 'operation_id' => $op], [
                'agent_code' => $request->agentCode, 'account_ref' => $scope['account_ref'], 'amount_minor' => $limit->estimatedCreditsMinor,
                'data_ref' => $request->requestHash(), 'consent_ref' => $consent, 'state' => AiRunIntent::PENDING,
                'pricing_decision' => 'paid', 'protocol_version' => 'v2',
                'prompt_hash' => hash('sha256', $prompt), 'route' => RunPaymentGuard::route($request->agentCode),
                'controllm_plan' => json_encode($plan, JSON_THROW_ON_ERROR),
            ]);
        }
        self::assertProtocol($existing, 'v2');
        if ($existing->prompt_hash !== hash('sha256', $prompt) || $existing->route !== RunPaymentGuard::route($request->agentCode)
            || $existing->data_ref !== $request->requestHash() || $existing->consent_ref !== $consent) {
            throw ValidationException::withMessages(['operation_id' => ['Run admission context changed.']]);
        }
        $intent = $this->execute($school, $existing->id);
        if ($intent->state !== AiRunIntent::RESERVED) {
            throw ValidationException::withMessages(['credits' => ['Commerce reservation is unavailable.']]);
        }
        return $intent;
    }

    private function reserveMetered(AiRunIntent $intent): ReservationAnswer
    {
        $plan = json_decode($intent->controllm_plan, true, flags: JSON_THROW_ON_ERROR);
        self::assertProtocol($intent, 'v2');
        $card = RateCardAdminService::snapshot($plan['signed']);
        self::assertTextOnly($card->entry->provider);
        self::assertTextOnly($card->entry->model);
        $bounds = [];
        foreach (array_diff_key($plan['bounds'], array_flip(['usage_digest', 'schema_version', 'usage_confirmed', 'unknown', 'attribution'])) as $key => $v) {
            $bounds[Str::camel($key)] = $v;
        }
        $native = app(RateCardAdminService::class)->nativeSignature($card, $plan['signed']['issued_at']);
        try {
            $record = app(ReservationCoordinator::class)->reserve(new ReserveCallCommand(
                $intent->id, $plan['physical_call_id'], $intent->operation_id, 1, $intent->operation_id, $intent->school_id, $native,
                new ModelSpec($card->entry->provider, $card->entry->model, billingMode: $card->entry->billingMode), $card->entry->providerCurrency,
                $card->creditPolicy->creditScale, new UsageUpperBounds(...$bounds, provenModalities: array_map(Modality::from(...), $plan['modalities'])),
                attribution: new AttributionContext(dimensions: $plan['scope'])));
        } catch (ReserveDeniedException) {
            return ReservationAnswer::rejected('reserve_denied');
        }
        $id = $record->externalReservationRef;
        $status = CommerceWireQuotaDebitAdapter::body(app(EdufyTarifflerQuotaDebitAdapter::class)->statusV2($id, ['reservation_id' => $id]));
        return ReservationAnswer::reserved($id, $status['lease_expires_at']);
    }

    public function execute(string $schoolId, string $intentId): AiRunIntent
    {
        DB::transactionLevel() === 0 || throw new LogicException('Reserve must not run inside a local transaction.');
        TenantKey::assertColumn(app(TenantContext::class), $schoolId);
        [$intent, $send] = DB::transaction(function () use ($schoolId, $intentId): array {
            $scoped = static fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intentId);
            $row = $scoped()->lockForUpdate()->firstOrFail();
            self::assertTextOnly($row->agent_code);
            self::assertProtocol($row, $this->coordinator ?? $row->protocol_version);
            if (! in_array($row->state, [AiRunIntent::PENDING, AiRunIntent::UNKNOWN], true)) {
                return [$row, false];
            }
            if ($row->attempts >= self::MAX_ATTEMPTS || $row->reason === 'operator_needed'
                || $row->created_at->lte(now()->subDays(self::REPLAY_DAYS))) {
                $scoped()->update(['reason' => 'operator_needed', 'updated_at' => now()]);

                return [$scoped()->firstOrFail(), false];
            }
            $scoped()->update(['attempts' => $row->attempts + 1, 'updated_at' => now()]);

            return [$scoped()->firstOrFail(), true];
        });
        if (! $send) {
            return $intent;
        }
        try {
            $answer = $intent->controllm_plan !== null ? $this->reserveMetered($intent) : $this->reservations->reserve(
                operationId: $intent->operation_id, accountRef: $intent->account_ref,
                amountMinor: $intent->amount_minor, purpose: 'ai.run:'.$intent->agent_code, leaseSeconds: self::LEASE_SECONDS,
            );
        } catch (Throwable) {
            $answer = ReservationAnswer::unknown('transport_outcome_unknown');
        }

        return DB::transaction(function () use ($intent, $answer): AiRunIntent {
            $scoped = static fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id);
            $row = $scoped()->lockForUpdate()->firstOrFail();
            if (! in_array($row->state, [AiRunIntent::PENDING, AiRunIntent::UNKNOWN], true) || $row->attempts !== $intent->attempts) {
                return $row;
            }
            $scoped()->update(['updated_at' => now()] + match ($answer->outcome) {
                'reserved' => ['state' => AiRunIntent::RESERVED, 'reservation_id' => $answer->reservationId, 'lease_expires_at' => $answer->leaseExpiresAt, 'reason' => null],
                'rejected' => ['state' => AiRunIntent::REJECTED, 'reason' => $answer->reason],
                default => ['state' => AiRunIntent::UNKNOWN, 'reason' => $row->attempts >= self::MAX_ATTEMPTS ? 'operator_needed' : $answer->reason],
            });

            return $scoped()->firstOrFail();
        });
    }
}
