<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Contracts;

use Billing\Contracts\CommerceFulfillmentPort;
use Billing\Contracts\Fulfillment\CreditPackFulfillmentRequest;
use Billing\Contracts\Fulfillment\FulfillmentReceipt;
use Billing\Contracts\Fulfillment\PlanFulfillmentRequest;
use Billing\Contracts\Fulfillment\RefundFinalizeRequest;
use Billing\Contracts\Fulfillment\TutorSecondsFulfillmentRequest;
use Billing\Infrastructure\Tariffler\TarifflerGrantReceiptRepository;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use Billium\Collection\Contracts\CollectionConsentGuard;
use Billium\Collection\Data\CollectionScope;
use Billium\Core\Contracts\Runtime\CallerContext;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;

final readonly class BillingCommerceFulfillmentAdapter implements CommerceFulfillmentPort
{
    public function __construct(
        private TarifflerPoolRefRepository $pools,
        private TarifflerGrantReceiptRepository $grants,
        private GrantLedger $ledger,
        private BillingRefundAuthorizationAdapter $authorization,
        private BilliumPaymentAdapter $payments,
    ) {}

    public function fulfillTariffPlanLine(PlanFulfillmentRequest $request): FulfillmentReceipt
    {
        return BillingRefundAuthorizationAdapter::atomic(function () use ($request) {
            $space = config('tariffler.space_id');
            $family = DB::table('trf_plan_versions as v')->join('trf_plans as p', 'p.id', '=', 'v.plan_id')
                ->where(['v.space_id' => $space, 'v.id' => $request->planVersionId, 'v.state' => 'published'])->soleValue('p.family_key');
            [$type, $context] = match ($family) {
                'b2c_parent' => ['parent', 'home_homework'], 'b2c_tutor' => ['tutor', 'tutor_workspace'],
                'b2b_private_school', 'b2b_public_school' => ['school', 'school_lesson'],
                'b2g_ministry' => ['ministry', 'school_lesson'],
                default => throw new DomainException('Unknown purchased plan family.'),
            };
            $ownerId = match ($type) {
                'school' => $request->schoolId ?? throw new DomainException('Missing school for purchased plan.'),
                'ministry' => $request->ministryId ?? throw new DomainException('A ministry assignment requires a verified ministry owner.'),
                default => $request->customerRef,
            };
            $owner = new Ref('edufy', $type, $ownerId);
            $evidence = new Ref('edufy', 'order_line', $request->effectKey);
            $mode = match ($family) {
                'b2b_public_school' => FundingMode::None, 'b2g_ministry' => FundingMode::Direct, default => FundingMode::SelfPay,
            };
            $basis = $mode === FundingMode::None ? null : $owner;
            $input = AssignPlan::input($request->planVersionId, $owner, $request->paidAt, null, $evidence, $context,
                fundingMode: $mode, includedBasis: $basis);
            $key = $owner->type.':'.$owner->externalId.':'.$context;
            $assignmentId = DB::table('trf_assignments')->where(['space_id' => $space, 'assignment_key' => $key])->value('id');
            $revision = (int) DB::table('trf_assignment_revisions')->where(['space_id' => $space, 'assignment_id' => $assignmentId])->max('revision');
            $proof = BillingRefundAuthorizationAdapter::proof($request->effectKey, AssignPlan::ACTION, $key, $input, $revision);
            $result = app(AssignPlan::class)->assign($space, $key, $request->planVersionId, $owner, $request->paidAt, null,
                $revision, $proof->operationKey, $proof, $evidence, $context, fundingMode: $mode, includedBasis: $basis);

            return new FulfillmentReceipt($result->resultRef ?? throw new DomainException($result->rejection ?? 'Plan assignment failed.'));
        });
    }

    public function fulfillAiCreditPackLine(CreditPackFulfillmentRequest $request): FulfillmentReceipt
    {
        $owner = new Ref('edufy', $request->ownerType, $request->ownerId);
        $until = ($request->expiresAfterDays ?? 0) <= 0 ? null : $request->paidAt->modify('+'.$request->expiresAfterDays.' days');

        return $this->grant($request->effectKey, $owner, $owner->type === 'school' ? 'ai_topup' : 'ai_credits',
            'ai.credits', $request->creditsMinor, $request->paidAt, $until);
    }

    public function fulfillTutorPackLine(TutorSecondsFulfillmentRequest $request): FulfillmentReceipt
    {
        return $this->grant($request->effectKey, new Ref('edufy', 'tutor', $request->ownerId), 'tutor_seconds',
            'tutor.seconds', $request->seconds, $request->paidAt, null);
    }

    private function grant(string $key, Ref $owner, string $suffix, string $meter, string $quantity,
        DateTimeImmutable $from, ?DateTimeImmutable $until): FulfillmentReceipt
    {
        return BillingRefundAuthorizationAdapter::atomic(function () use ($key, $owner, $suffix, $meter, $quantity, $from, $until) {
            $space = config('tariffler.space_id');
            $businessRef = TarifflerPoolRefRepository::businessRef($owner, $suffix);
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 73))', [$businessRef]);
            if (! DB::table('bil_tariffler_pool_refs')->where('business_ref', $businessRef)->exists()) {
                $meterId = DB::table('trf_meters')->where(['space_id' => $space, 'meter_key' => $meter,
                    'version' => $meter === 'tutor.seconds' ? 'v1' : '1'])->soleValue('id');
                $args = [$owner, $meterId, PoolMode::FiniteGrants, new FundingCalendar(new Ref('edufy', 'calendar', 'monthly'), '1', 'Europe/Moscow')];
                $proof = BillingRefundAuthorizationAdapter::proof($businessRef, ConfigureFunding::REGISTER_POOL, $businessRef, ConfigureFunding::poolInput(...$args));
                $poolId = TarifflerPoolRefRepository::result(app(ConfigureFunding::class)->registerPool($proof, ...$args));
                DB::table('bil_tariffler_pool_refs')->insert(['space_id' => $space, 'pool_uuid' => $poolId, 'business_ref' => $businessRef,
                    'owner_type' => $owner->type, 'owner_id' => $owner->externalId, 'meter_id' => $meterId]);
            }
            $pool = $this->pools->get($space, $owner, $suffix);
            if (! DB::table('trf_meters')->where(['id' => $pool->meter_id, 'space_id' => $space,
                'meter_key' => $meter, 'version' => $meter === 'tutor.seconds' ? 'v1' : '1'])->exists()) {
                throw new DomainException('Grant pool meter mismatch.');
            }
            $id = $this->grants->issue($pool->pool_uuid, $key, $owner, $quantity, $from, $until,
                new Ref('edufy', 'order_line', $key), null, 200,
                fn ($action, $resource, $revision, $input) => BillingRefundAuthorizationAdapter::proof($key, $action, $resource, $input, $revision));

            return new FulfillmentReceipt($id);
        });
    }

    public function finalizeFrozenRefund(RefundFinalizeRequest $request): void
    {
        $this->payments->creditNote($request);
        BillingRefundAuthorizationAdapter::atomic(function () use ($request): void {
            $space = config('tariffler.space_id');
            $freeze = DB::table('trf_grant_freezes')->where(['id' => $request->freezeToken, 'space_id' => $space])->sole();
            $grant = DB::table('trf_grants')->where(['id' => $freeze->grant_id, 'space_id' => $space])->sole();
            $ref = new Ref('edufy', 'refund', $request->refundReference);
            // The grant was active when frozen. Delayed PSP confirmation may arrive after expiry.
            $at = new DateTimeImmutable($freeze->created_at);
            $this->authorization->releaseFreeze($freeze->id, 'refund_settled');
            $void = [$grant->pool_id, $at, 'checkout_refund', $ref];
            $proof = BillingRefundAuthorizationAdapter::proof($request->refundReference, GrantLedger::VOID_GRANT, $grant->id,
                GrantLedger::voidInput(...$void));
            TarifflerPoolRefRepository::result($this->ledger->voidGrant($proof, ...$void));

            // Round refunded units up. A one-minor-unit refund must never return money for zero units.
            $remaining = bcdiv(bcmul($freeze->amount_minor, (string) ($request->maxRefundableMinor - $request->refundAmountMinor), 0),
                (string) $request->maxRefundableMinor, 0);
            if ($remaining !== '0') {
                $args = ['occurrence' => $request->refundReference, 'beneficiary' => Ref::fromKey($grant->beneficiary_ref),
                    'agreementRevision' => $grant->agreement_revision, 'quantity' => $remaining, 'startsAt' => $at,
                    'expiresAt' => $grant->expires_at === null ? null : new DateTimeImmutable($grant->expires_at),
                    'evidence' => $ref, 'schedule' => Ref::fromKey($grant->schedule_ref), 'priority' => (int) $grant->priority,
                    'replacedGrantId' => $grant->id, 'amendmentRef' => $request->refundReference];
                $proof = BillingRefundAuthorizationAdapter::proof($request->refundReference, GrantLedger::ISSUE_GRANT, $grant->pool_id,
                    GrantLedger::issueInput(...$args));
                TarifflerPoolRefRepository::result($this->ledger->issueGrant($proof, ...$args));
            }
        });
    }

    public function checkRenewalConsent(string $customerRef, string $paymentMethodRef): bool
    {
        $account = BilliumPaymentAdapter::billingProfile($customerRef)->billium_account_ref;

        return BilliumPaymentAdapter::forCheckout(function () use ($account, $paymentMethodRef) {
            $caller = app(CallerContext::class)->current();

            return app(CollectionConsentGuard::class)->currentAuthority(new CollectionScope($caller->sellerRef, $caller->environment),
                $account, $paymentMethodRef)->active;
        });
    }
}
