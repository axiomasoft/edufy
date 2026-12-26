<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Application\Reservations\AuthorizeDispatchHandler;
use Billing\Application\Reservations\ReservationRejected;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Application\Reservations\SettleReservation;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\ControLLM\Ed25519SnapshotVerifier;
use Billing\Infrastructure\ControLLM\ProviderReceiptProofVerifier;
use Billing\Infrastructure\Tariffler\CommerceWireReserveHandler;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\PreparedTarifflerReservePort;
use Billing\Infrastructure\Tariffler\Quotas\SchoolInternalSublimitService;
use ControLlm\Application\Metering\DualValuationCalculator;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Metering\CreditPolicy;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\RateCardEntry;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use DateTimeImmutable;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

/** commerce.reservations.* — platform scope; the caller service and its operation id key the reservation. */
final readonly class ReservationHandlers
{
    public function __construct(private TenantContext $tenant, private ReserveCredits $reserve, private SettleReservation $settle) {}

    public function bindV2(HandlerRegistry $handlers, AtomicIdempotencyRegistry $registry): void
    {
        $authorize = function (OperationRequest $r): string {
            if ($r->caller->service !== 'ai' || $r->scope['type'] !== 'platform') {
                throw new WireException(ErrorCode::Forbidden);
            }

            return 'service:ai';
        };
        $handlers->bind('commerce.reservations.budget_preview', function ($r) use ($authorize) {
            $authorize($r);

            return new HandlerResult(['result' => $this->preview($this->query($r->payload))]);
        });
        $handlers->bind('commerce.reservations.status_v2', function ($r) use ($authorize) {
            $authorize($r);

            return new HandlerResult(['result' => $this->statusV2($r)]);
        });
        $prepared = new \WeakMap;
        $handlers->bind('commerce.reservations.reserve_v2', function ($r) use ($prepared) {
            [$handler, $account] = $prepared[$r];
            $this->requireTarifflerWriter($account);

            return $handler->handle($r);
        }, $authorize,
            function ($r, $hash, $binding) use ($prepared, $registry) {
                $p = $r->payload;
                self::assertTextOnly($p, $p['feature_key'], $p['rate_card_snapshot_signed']['canonical_snapshot_json']);
                $query = $this->query($p);
                $preview = $this->preview($query);
                $card = app(Ed25519SnapshotVerifier::class)->verify($p['rate_card_snapshot_signed'], $preview['allowed_models']);
                if ($card['slug'] !== $preview['rate_card_slug'] || $p['credit_policy_digest'] !== CanonicalJson::hash($card['credit_policy'])
                    || bccomp($p['amount']['minor_units'], $preview['max_allowed_credits_minor'], 0) > 0) {
                    throw new WireException(ErrorCode::Conflict);
                }
                $account = $this->account($p['account_ref']);
                $meter = $this->meter();
                $maximum = $p['amount']['minor_units'];
                $key = $p['external_reserve_key'] ?? $r->operationId;
                $identity = $this->identity($query, ReserveUsage::ACTION, $key, ReserveUsage::input($query, $meter, $maximum));
                $h = new CommerceWireReserveHandler(app(PreparedTarifflerReservePort::class), $registry, self::connection(...),
                    fn () => $query, fn () => $identity, fn () => $meter, fn () => $maximum,
                    fn ($receipt) => $this->reserved($receipt, $r, $account->id, $preview, $key));
                $prepared[$r] = [$h, $account->id];
                $h->prepare($r, $hash, $binding);
            });
        foreach (['authorize_dispatch', 'renew_v2', 'release_v2', 'capture_v2', 'record_overdraft_v2', 'refund_v2'] as $op) {
            CommerceWireReserveHandler::bindParticipant($handlers, 'commerce.reservations.'.$op, $authorize, fn () => DB::connection(),
                fn ($r) => $this->prepareTransition($r, $op), fn ($db, $execute) => $execute($db));
        }
    }

    private static function connection(): PostgresConnection
    {
        $connection = DB::connection();
        if (! $connection instanceof PostgresConnection) {
            throw new WireException(ErrorCode::Unavailable);
        }

        return $connection;
    }

    private function meter(): string
    {
        return DB::table('trf_meters')->where(['space_id' => config('tariffler.space_id'), 'meter_key' => 'ai.credits',
            'version' => '1'])->soleValue('id');
    }

    private function account(string $ref): CreditAccount
    {
        return $this->tenant->runFor(TenantKey::platform(), function () use ($ref) {
            $q = CreditAccount::query();
            if (str_starts_with($ref, 'school:')) {
                $q->whereIn('holder_type', CreditAccount::SCHOOL_HOLDER_TYPES)->where('holder_id', substr($ref, 7));
            } else {
                $q->whereKey($ref);
            }

            return $q->sole();
        });
    }

    private function query(array $p): AccessQuery
    {
        if (! isset($p['actor_ref'], $p['beneficiary_ref'])) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $ref = static function (string $value): Ref {
            $parts = explode(':', $value, 2);
            if (count($parts) !== 2 || ! Str::isUuid($parts[1])) {
                throw new WireException(ErrorCode::Invalid);
            }

            return new Ref('edufy', $parts[0], $parts[1]);
        };
        $account = $this->account($p['account_ref']);
        $seller = $p['service_context'] === 'school_lesson' && str_starts_with($p['beneficiary_ref'], 'student:') && in_array($account->holder_type, CreditAccount::SCHOOL_HOLDER_TYPES, true) ? new Ref('edufy', 'school', $account->holder_id) : null;

        return new AccessQuery(new Ref('edufy', 'space', config('tariffler.space_id')), $ref($p['actor_ref']), $ref($p['beneficiary_ref']),
            $p['feature_key'], $p['service_context'], seller: $seller);
    }

    private function preview(AccessQuery $query): array
    {
        // School authorization needs network access before the read-only policy snapshot.
        $proof = app(AuthorityVerifier::class)->verify($query, DecideAccess::ACTION);
        $decision = PolicyView::snapshot(app(CatalogStore::class), fn ($db) => app(DecideAccess::class)
            ->onSnapshot($db, $query, $proof, DecideAccess::ACTION, required: true));
        if ($decision->outcome !== DecisionOutcome::Allow || $query->featureKey !== 'ai.credits') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $funding = app(ConfigureFunding::class);
        $now = new DateTimeImmutable;
        $space = $query->space->externalId;
        $db = self::connection();
        $meter = $this->meter();
        $binding = $funding->resolveBinding($space, $decision, $meter, $now)['binding'];
        $included = $topup = $overage = '0';
        $limit = $decision->limitMinor;
        if ($binding !== null) {
            foreach ($funding->bindingPools($db, $space, $binding) as $rank => $pool) {
                $available = app(GrantLedger::class)->remaining($space, $pool, $now, $binding->id)['available'] ?? $limit ?? '0';
                if ($rank === 0) {
                    $included = $available;
                } else {
                    $topup = bcadd($topup, $available, 0);
                }
            }
            $sublimit = app(SchoolInternalSublimitService::class)->remainingAt($db, $query, $decision, $meter, $now, $binding);
            if ($sublimit !== null) {
                $limit = $limit === null ? $sublimit : MinorUnits::min($limit, $sublimit);
            }
        }
        $mode = $decision->attributes['overage_ux_mode'];
        if ($mode === 'postpaid' && $decision->overageFunding !== null && $decision->payerRef !== null) {
            $consent = $funding->resolveConsent($space, $decision->overageFunding, $meter, $now, $decision->policyEpoch, $decision->payerRef);
            if ($consent?->valid && $consent->mode === 'postpaid') {
                $window = $db->table('trf_consent_windows')->where(['space_id' => $space, 'bucket_key' => $consent->bucket_key,
                    'payer_ref' => $consent->payer_ref, 'meter_id' => $meter, 'calendar_version' => $consent->calendar_version])
                    ->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->first();
                if ($window !== null) {
                    $overage = bcsub($window->cap_minor, bcadd($window->used, $window->held, 0), 0);
                }
            }
        }
        if ($limit !== null) {
            $included = MinorUnits::min($included, $limit);
            $remaining = bcsub($limit, $included, 0);
            $topup = MinorUnits::min($topup, $remaining);
            $overage = MinorUnits::min($overage, bcsub($remaining, $topup, 0));
        }

        return ['max_allowed_credits_minor' => bcadd(bcadd($included, $topup, 0), $overage, 0),
            'remaining_included_minor' => $included, 'remaining_topup_minor' => $topup, 'remaining_overage_minor' => $overage,
            'hard_stop' => $mode !== 'postpaid' || $overage === '0', 'overage_ux_mode' => $mode,
            'allowed_models' => $decision->attributes['allowed_models'], 'rate_card_slug' => $decision->attributes['rate_card_slug']];
    }

    private function identity(AccessQuery $q, string $action, string $key, array $input): CommandIdentity
    {
        return CommandIdentity::fromPayload($q->space, new Ref('edufy', 'service', 'ai'), $action, $key, $input);
    }

    private function requireTarifflerWriter(string $account): void
    {
        $db = self::connection();
        $db->table('bil_credit_accounts')->where('id', $account)->lockForUpdate()->firstOrFail();
        $writer = $db->table('trf_cutover_journal')->where(['space_id' => config('tariffler.space_id'), 'account_id' => $account])->value('writer_owner')
            ?? config('tariffler.cutover.default_mode');
        if ($writer !== 'tariffler') {
            throw new WireException(ErrorCode::Conflict);
        }
    }

    private function reserved(ReservationReceipt $receipt, OperationRequest $r, string $account, array $preview, string $key): HandlerResult
    {
        if ($receipt->command->resultCode !== CommandResultCode::Succeeded) {
            throw new WireException(ErrorCode::Conflict);
        }
        $p = $r->payload;
        $amount = $p['amount']['minor_units'];
        $hash = hash('sha256', CanonicalJson::encode($p));
        $table = DB::table('bil_reservation_routing');
        $existing = (clone $table)->where(['caller_service' => 'ai', 'external_reserve_key' => $key])->lockForUpdate()->first();
        if ($existing !== null && $existing->canonical_request_hash !== $hash) {
            throw new WireException(ErrorCode::IdempotencyConflict);
        }
        if ($existing === null) {
            $table->insert(['reservation_id' => $receipt->reservationId, 'canonical_version' => 'v2', 'financial_owner' => 'tariffler',
                'caller_service' => 'ai', 'account_id' => $account, 'external_reserve_key' => $key, 'canonical_request_hash' => $hash,
                'actor_ref' => $p['actor_ref'], 'beneficiary_ref' => $p['beneficiary_ref'], 'service_context' => $p['service_context'],
                'feature_key' => $p['feature_key'], 'rate_card_digest' => $p['rate_card_snapshot_signed']['snapshot_sha256'],
                'state_version' => $receipt->stateVersion, 'dispatch_fence' => $receipt->fence, 'state' => 'held',
                'lease_expires_at' => $receipt->leaseUntil, 'reserved_credits_minor' => $amount,
                'rate_card_json' => $p['rate_card_snapshot_signed']['canonical_snapshot_json']]);
        }
        $sources = [];
        foreach (DB::table('trf_reservation_parts')->where('reservation_id', $receipt->reservationId)->orderBy('ordinal')->get() as $part) {
            if ($part->pool_id !== null) {
                $sources[] = ['pool_id' => $part->pool_id, 'role' => $part->role ?? 'primary_included',
                    'reserved_minor' => bcadd($part->included_max, $part->billable_max, 0)];
            }
        }

        return new HandlerResult(['result' => ['reservation_id' => $receipt->reservationId, 'lease_expires_at' => $receipt->leaseUntil->format(DATE_ATOM),
            'state' => 'held', 'snapshot_id' => $receipt->snapshotId, 'state_version' => $receipt->stateVersion, 'fence' => $receipt->fence,
            'granted_credits_minor' => $amount, 'max_allowed_credits_minor' => $preview['max_allowed_credits_minor'], 'included_max_minor' => $receipt->includedMax,
            'billable_max_minor' => $receipt->billableMax, 'hard_stop' => $preview['hard_stop'], 'overage_ux_mode' => $preview['overage_ux_mode'],
            'financial_owner' => 'tariffler', 'funding_sources' => $sources]]);
    }

    private static function assertTextOnly(array $payload, string $feature, ?string $card = null): void
    {
        try {
            AuthorizeDispatchHandler::assertAllowed($feature, $card);
            AuthorizeDispatchHandler::assertAllowed((string) ($payload['sku'] ?? ''));
            AuthorizeDispatchHandler::assertAllowed((string) ($payload['purpose'] ?? ''));
        } catch (DomainException $error) {
            throw new WireException(ErrorCode::Forbidden, [['reason' => $error->getMessage()]]);
        }
    }

    /** A pre-dispatch cancellation can never serve as evidence for an issued attempt. */
    private static function policyEvidence(object $route, array $p): ?string
    {
        if ($route->state === 'held' && $route->attempt === null && $p['attempt'] === null) {
            return null;
        }
        if (! in_array($route->state, ['dispatching', 'pending_reconciliation'], true)
            || $route->attempt === null || $route->attempt !== $p['attempt']) {
            throw new WireException(ErrorCode::Conflict);
        }
        $prefix = 'edufy:policy_rejected:v1:';
        $key = base64_decode((string) config('edufy-billing-host.controllm.receipt_public_credential'), true);
        $signature = base64_decode(substr($p['no_effect_ref'], strlen($prefix)), true);
        $message = json_encode([$prefix, $route->reservation_id, $route->attempt, $route->dispatch_fence, $route->state_version], JSON_THROW_ON_ERROR);
        if (! str_starts_with($p['no_effect_ref'], $prefix) || strlen($key ?: '') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($signature ?: '') !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($signature, $message, $key)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return hash('sha256', $signature);
    }

    /** Acquire all external authority at Tx0. The returned participant only touches owner SQL. */
    private function prepareTransition(OperationRequest $r, string $op): \Closure
    {
        $p = $r->payload;
        $route = DB::table('bil_reservation_routing')->where(['caller_service' => $r->caller->service,
            'reservation_id' => $p['reservation_id'], 'financial_owner' => 'tariffler', 'canonical_version' => 'v2'])->first()
            ?? throw new WireException(ErrorCode::NotFound);
        if ($op === 'authorize_dispatch') {
            self::assertTextOnly($p, $route->feature_key, $route->rate_card_json);
        }
        if (($p['state_version'] ?? $route->state_version) !== $route->state_version
            || ($p['fence'] ?? $route->dispatch_fence) !== $route->dispatch_fence) {
            throw new WireException(ErrorCode::Conflict);
        }
        $evidence = $op === 'release_v2' ? self::policyEvidence($route, $p) : null;
        $query = $this->query(['account_ref' => $route->account_id] + (array) $route);
        $id = $route->reservation_id;
        if (in_array($op, ['authorize_dispatch', 'renew_v2', 'release_v2'], true)) {
            $service = app(DispatchReservation::class);
            $action = match ($op) {
                'authorize_dispatch' => DispatchReservation::AUTHORIZE,
                'renew_v2' => DispatchReservation::RENEW,
                default => $evidence === null ? DispatchReservation::RELEASE : DispatchReservation::NO_EFFECT,
            };
            $lease = $op === 'renew_v2' ? (new DateTimeImmutable($route->lease_expires_at))->modify('+'.$p['lease_seconds'].' seconds') : null;
            $args = [$query, $id, $p['state_version'], $p['fence'], $p['attempt'] ?? null, $lease];
            if ($evidence !== null) {
                $args[] = new Ref('edufy', 'policy_rejection', $evidence);
            }
            $identity = $this->identity($query, $action, $r->operationId, DispatchReservation::input(...$args));
            $prepared = app(EdufyAuthorityVerifier::class)->forCommand($identity,
                fn () => $service->prepareDispatch($identity, $query, $action, ...array_slice($args, 1)));

            return function ($db) use ($route, $op, $service, $prepared) {
                $this->lockRoute($route);
                $receipt = $service->executePreparedDispatch($db, $prepared);
                if ($receipt->command->resultCode !== CommandResultCode::Succeeded) {
                    throw new WireException(ErrorCode::Conflict);
                }
                $fields = ['state' => $receipt->state->value, 'state_version' => $receipt->stateVersion,
                    'dispatch_fence' => $receipt->fence, 'attempt' => $receipt->attempt, 'lease_expires_at' => $receipt->leaseUntil];
                DB::table('bil_reservation_routing')->where('reservation_id', $route->reservation_id)->update($fields);
                $out = ['reservation_id' => $route->reservation_id, 'state_version' => $receipt->stateVersion];
                if ($op !== 'renew_v2') {
                    $out['state'] = $receipt->state->value;
                }
                if ($op !== 'release_v2') {
                    $out += ['fence' => $receipt->fence, 'lease_expires_at' => $receipt->leaseUntil->format(DATE_ATOM)];
                }
                if ($op === 'authorize_dispatch') {
                    $out += ['attempt' => $receipt->attempt, 'dispatch_authorized' => (new ReservationReceipt($receipt->command, committedDispatch: true))->dispatchAuthorized];
                }

                return new HandlerResult(['result' => $out]);
            };
        }

        $kind = match ($op) {
            'capture_v2' => 'capture',
            'refund_v2' => 'refund',
            'record_overdraft_v2' => 'overdraft',
            default => throw new WireException(ErrorCode::Invalid),
        };
        $reserve = $route->reserved_credits_minor;
        $key = $p['external_capture_key'] ?? $p[$kind.'_key'] ?? $r->operationId;
        $isConservative = ($p['settlement_mode'] ?? null) === 'conservative';
        if (($p['attempt'] ?? $route->attempt) !== $route->attempt || $route->attempt === null) {
            throw new WireException(ErrorCode::Conflict);
        }
        if (! $isConservative) {
            app(ProviderReceiptProofVerifier::class)->verify($p['provider_receipt_proof'], $route->attempt, $id, $route->dispatch_fence, $p['confirmed_breakdown']);
        }
        $amount = match ($kind) {
            'capture' => $p['actual_credits_minor'], 'overdraft' => $p['overdraft_credits_minor'], 'refund' => $p['final_actual_credits_minor'],
        };
        $cmp = bccomp($amount, $reserve, 0);
        if ($kind === 'capture' && (! in_array($route->state, ['dispatching', 'pending_reconciliation'], true)
            || $cmp > 0 || (($isConservative || ($p['overdraft_follows'] ?? false)) && $cmp !== 0))) {
            throw new WireException(ErrorCode::Conflict);
        }
        if ($kind === 'refund' && ($route->state !== 'settled_conservative' || $cmp >= 0
            || $route->fact_id !== $p['fact_id'] || $route->usage_revision !== $p['predecessor_revision']
            || ! hash_equals($route->usage_revision_digest, $p['predecessor_digest']) || bcsub($reserve, $amount, 0) !== $p['refund_credits_minor'])) {
            throw new WireException(ErrorCode::Conflict);
        }
        if ($kind === 'overdraft' && (! in_array($route->state, ['captured_for_overdraft', 'settled_conservative'], true)
            || bccomp($amount, '0', 0) <= 0 || bcadd($reserve, $amount, 0) !== $p['actual_total_credits_minor'])) {
            throw new WireException(ErrorCode::Conflict);
        }
        if (! $isConservative) {
            $card = json_decode($route->rate_card_json, true, flags: JSON_THROW_ON_ERROR);
            $policy = CreditPolicy::fromArray($card['credit_policy']);
            $snapshot = new RateCardSnapshot($card['slug'], 'edufy-ai-core', $card['issuer_key_id'],
                new DateTimeImmutable($card['valid_from']), new DateTimeImmutable($card['valid_until']),
                entry: RateCardEntry::fromSnapshotArray($card['entry'], $card['currency']), creditPolicy: $policy);
            $usage = [];
            foreach ($p['confirmed_breakdown'] as $name => $count) {
                $usage[Str::camel($name)] = $count;
            }
            $actual = (new DualValuationCalculator)->evaluate($snapshot,
                new NormalizedUsage(...$usage), $policy)->billableCreditsMinor;
            $expected = $kind === 'overdraft' ? $p['actual_total_credits_minor'] : $amount;
            if ($actual === null || (($p['overdraft_follows'] ?? false) ? bccomp($actual, $reserve, 0) <= 0 : $actual !== $expected)) {
                throw new WireException(ErrorCode::Invalid);
            }
        }
        $reservation = DB::table('trf_reservations')->where('id', $id)->firstOrFail();
        $from = new DateTimeImmutable($route->created_at);
        $revision = $kind === 'refund' ? $p['predecessor_revision'] + 1 : 1;
        $factId = $kind === 'overdraft' ? 'cllm:overdraft_fact:'.$id : 'cllm:fact:'.$id;
        // A preapproved overdraft is a separate billable fact. Tariffler keys an
        // unreserved line by fact ID when it has no reservation work reference.
        $workRef = $kind === 'overdraft' ? null : $reservation->work_ref;
        $source = new Ref('edufy', 'service', 'ai');
        $fact = new UsageFact($source, $factId, $kind === 'overdraft' ? null : $route->attempt,
            $this->meter(), 'credit', $amount, $from, $from->modify('+1 microsecond'), new Ref('edufy', 'usage', $id),
            breakdown: $p['confirmed_breakdown'] ?? [], workRef: $workRef, revision: $revision,
            predecessorDigest: $p['predecessor_digest'] ?? null,
            positions: $kind === 'overdraft' ? [] : $this->sourcePositions($id, $source, $p));
        if ($kind === 'overdraft') {
            $snapshot = json_decode(DB::table('trf_decision_snapshots')->where('id', $reservation->snapshot_id)->soleValue('body'), true, flags: JSON_THROW_ON_ERROR);
            $consent = $snapshot['consent']['id'] ?? throw new WireException(ErrorCode::Forbidden);
            $basis = new PreapprovedBasis($consent, $amount, true, false);
            $args = [$query, $basis, $fact];
            $identity = $this->identity($query, SettleUsage::RECORD, $key, SettleUsage::recordInput(...$args));
            $service = app(SettleUsage::class);
            $prepare = $service->prepareRecord(...);
            $execute = $service->executePreparedRecord(...);
        } elseif ($kind === 'refund') {
            $args = [$query, $fact, new Ref('edufy', 'reason', 'verified_receipt')];
            $identity = $this->identity($query, CorrectUsage::ACTION, $key, CorrectUsage::input(...$args));
            $service = app(CorrectUsage::class);
            $prepare = $service->prepareCorrection(...);
            $execute = $service->executePreparedCorrection(...);
        } else {
            $args = [$query, $id, $fact];
            $identity = $this->identity($query, SettleUsage::SETTLE, $key, SettleUsage::settleInput(...$args));
            $service = app(SettleUsage::class);
            $prepare = $service->prepareSettle(...);
            $execute = $service->executePreparedSettle(...);
        }
        $prepared = app(EdufyAuthorityVerifier::class)->forCommand($identity, fn () => $prepare($identity, ...$args));

        return function ($db) use ($route, $execute, $prepared, $kind, $isConservative, $p, $key, $amount, $revision, $reserve) {
            $this->lockRoute($route);
            $allocation = $execute($db, $prepared);
            if ($allocation->command->resultCode !== CommandResultCode::Succeeded) {
                throw new WireException(ErrorCode::Conflict);
            }
            $state = match (true) {
                $kind === 'overdraft' => 'reconciled_overdraft', $isConservative => 'settled_conservative',
                ($p['overdraft_follows'] ?? false) => 'captured_for_overdraft', default => 'settled',
            };
            $effects = json_decode($route->effects, true, flags: JSON_THROW_ON_ERROR);
            $effects[$kind] = $p['refund_credits_minor'] ?? $amount;
            $version = $route->state_version + 1;
            $factField = $kind === 'overdraft' ? 'overdraft_fact_id' : 'fact_id';
            DB::table('bil_reservation_routing')->where('reservation_id', $route->reservation_id)->update([
                'effects' => json_encode($effects, JSON_THROW_ON_ERROR), 'external_'.$kind.'_key' => $key, 'state' => $state,
                'state_version' => $version, $factField => $allocation->factId, 'usage_revision' => $revision, 'usage_revision_digest' => $allocation->digest,
            ]);
            $out = ['reservation_id' => $route->reservation_id, 'state' => $state, 'usage_revision' => $revision,
                'usage_revision_digest' => $allocation->digest, 'settled_credits_minor' => $p['actual_total_credits_minor'] ?? $amount];
            if ($kind !== 'refund') {
                $out += ['state_version' => $version, 'allocation_id' => $db->table('trf_usage_allocations')->where('usage_revision_id', $allocation->revisionId)->orderBy('id')->value('id'), $factField => $allocation->factId,
                    'overdraft_credits_minor' => $p['overdraft_credits_minor'] ?? '0'];
            }
            $out += match ($kind) {
                'capture' => ['released_credits_minor' => bcsub($reserve, $amount, 0)],
                'overdraft' => ['actual_total_credits_minor' => $p['actual_total_credits_minor']],
                'refund' => ['refunded_credits_minor' => $p['refund_credits_minor']],
            };
            if ($kind !== 'capture') {
                $out += ['effect_key' => $key, 'replayed' => $allocation->replayed];
            }

            return new HandlerResult(['result' => $out]);
        };
    }

    /** @return list<SourcePosition> */
    private function sourcePositions(string $reservation, Ref $source, array $payload): array
    {
        // Prepare the exact input at Tx0. Tariffler checks the sequence under the window
        // lock at commit, so a concurrent writer cannot consume the same position.
        $space = config('tariffler.space_id');
        $partitions = DB::table('trf_window_sources as s')
            ->join('trf_window_work as w', function ($join) {
                $join->on('w.space_id', 's.space_id')->on('w.stream_window_id', 's.window_id');
            })->where(['w.space_id' => $space, 'w.reservation_id' => $reservation, 's.source_ref' => $source->key()])
            ->get(['s.window_id', 's.input_partition']);
        $digest = CanonicalJson::hash($payload);
        $positions = [];
        foreach ($partitions as $partition) {
            $last = DB::table('trf_source_inputs')
                ->where(['space_id' => $space, 'input_partition' => $partition->input_partition])->max('source_seq');
            $positions[] = new SourcePosition($partition->window_id, $partition->input_partition,
                bcadd((string) ($last ?? '0'), '1', 0), $digest);
        }

        return $positions;
    }

    private function lockRoute(object $basis): void
    {
        $locked = DB::table('bil_reservation_routing')->where('reservation_id', $basis->reservation_id)->lockForUpdate()->firstOrFail();
        if ($locked->state_version !== $basis->state_version || $locked->dispatch_fence !== $basis->dispatch_fence
            || $locked->state !== $basis->state || $locked->attempt !== $basis->attempt) {
            throw new WireException(ErrorCode::Conflict);
        }
    }

    private function statusV2(OperationRequest $r): array
    {
        $selector = array_key_first($r->payload);
        if (count($r->payload) !== 1 || ! in_array($selector, ['reservation_id', 'external_reserve_key', 'external_capture_key', 'external_overdraft_key', 'external_refund_key'], true)) {
            throw new WireException(ErrorCode::Invalid);
        }
        $route = DB::table('bil_reservation_routing')->where(['caller_service' => $r->caller->service, 'canonical_version' => 'v2',
            $selector => $r->payload[$selector]])->first() ?? throw new WireException(ErrorCode::NotFound);
        $effects = json_decode($route->effects, true, flags: JSON_THROW_ON_ERROR);
        $result = array_intersect_key((array) $route, array_flip(['reservation_id', 'state', 'state_version', 'attempt', 'financial_owner']));
        $result['lease_expires_at'] = (new DateTimeImmutable($route->lease_expires_at))->format(DATE_ATOM);
        $result['fence'] = $route->dispatch_fence;
        if ($route->state === 'dispatching' && new DateTimeImmutable($route->lease_expires_at) <= new DateTimeImmutable) {
            $result['state'] = 'pending_reconciliation';
        }
        foreach (['reserve', 'capture', 'overdraft', 'refund'] as $effect) {
            $field = 'external_'.$effect.'_key';
            $key = $result[$field] = $route->{$field};
            $result['effects'][$effect.'_effect'] = ['status' => $key === null ? 'not_started' : 'applied', 'effect_key' => $key,
                'credits_minor' => $effect === 'reserve' ? $route->reserved_credits_minor : ($effects[$effect] ?? null)];
        }
        if ($route->fact_id !== null) {
            $result += ['fact_id' => $route->fact_id, 'usage_revision' => $route->usage_revision, 'usage_revision_digest' => $route->usage_revision_digest];
        }

        return $result;
    }

    /** Retained reservation settlement is bound to its authenticated service, separately from holder admission. */
    public function authorizeCommand(OperationRequest $request): string
    {
        if ($request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($request->operation->id !== 'commerce.reservations.reserve') {
            $exists = $this->tenant->runFor(TenantKey::platform(), fn (): bool => Reservation::query()
                ->whereKey((string) $request->payload['reservation_id'])->where('caller', $request->caller->service)->exists());
            if (! $exists) {
                throw new WireException(ErrorCode::NotFound);
            }
        }

        return 'service:'.$request->caller->service;
    }

    public function reserve(OperationRequest $request): HandlerResult
    {
        if ($request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'commerce.platform_scope_required']]);
        }
        $p = $request->payload;
        self::assertTextOnly($p, (string) $p['purpose']);
        $hash = hash('sha256', json_encode([$p['account_ref'], $p['amount'], $p['purpose'], $p['lease_seconds']], JSON_THROW_ON_ERROR));
        try {
            $out = $this->tenant->runFor(TenantKey::platform(), fn (): array => $this->reserve->reserve(
                $request->caller->service, $request->operationId, $hash, (string) $p['account_ref'], (int) $p['amount']['minor_units'], (string) $p['purpose'], (int) $p['lease_seconds'],
            ));
        } catch (ReservationRejected $e) {
            $code = $e->notFound ? ErrorCode::NotFound : ($e->idempotency ? ErrorCode::IdempotencyConflict : ErrorCode::Conflict);
            throw new WireException($code, [['reason' => $e->reason]]);
        }

        return new HandlerResult(['result' => [
            'reservation_id' => $out['reservation']->id,
            'lease_expires_at' => $out['reservation']->lease_until->toIso8601ZuluString(),
        ]]);
    }

    public function capture(OperationRequest $request): HandlerResult
    {
        return $this->settled($request, fn (): mixed => $this->settle->capture($request->caller->service, (string) $request->payload['reservation_id'], (int) $request->payload['amount']['minor_units']));
    }

    public function release(OperationRequest $request): HandlerResult
    {
        return $this->settled($request, fn (): mixed => $this->settle->release($request->caller->service, (string) $request->payload['reservation_id']));
    }

    public function renew(OperationRequest $request): HandlerResult
    {
        return $this->settled($request, fn (): mixed => $this->settle->renew($request->caller->service, (string) $request->payload['reservation_id'], (int) $request->payload['lease_seconds']), state: false, lease: true);
    }

    public function status(OperationRequest $request): HandlerResult
    {
        return $this->settled($request, fn (): mixed => $this->settle->status($request->caller->service, (string) $request->payload['reservation_id']), state: true, lease: true);
    }

    /** @param callable(): Reservation $transition */
    private function settled(OperationRequest $request, callable $transition, bool $state = true, bool $lease = false): HandlerResult
    {
        if ($request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'commerce.platform_scope_required']]);
        }
        try {
            $row = $this->tenant->runFor(TenantKey::platform(), $transition);
        } catch (ReservationRejected $e) {
            $code = $e->notFound ? ErrorCode::NotFound : ($e->idempotency ? ErrorCode::IdempotencyConflict : ErrorCode::Conflict);
            throw new WireException($code, [['reason' => $e->reason]]);
        }

        $result = ['reservation_id' => $row->id];
        if ($state) {
            $result['state'] = $row->state;
        }
        if ($lease) {
            $result['lease_expires_at'] = $row->lease_until->toIso8601ZuluString();
        }

        return new HandlerResult(['result' => $result]);
    }
}
