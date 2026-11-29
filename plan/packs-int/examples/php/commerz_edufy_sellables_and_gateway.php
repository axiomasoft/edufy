<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz;

use Billing\Contracts\CommerceFulfillmentPort;
use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\RefundAuthorizationPort;
use Commerz\Context\CommerceContext;
use Commerz\Identity\SellableRef;
use Commerz\Identity\SellerRef;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Outbox\Contracts\OutboxConsumer;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Sales\Gateways\Contracts\PaymentGateway;
use Commerz\Sales\Gateways\Data\GatewayPaymentRequest;
use Commerz\Sales\Gateways\Data\GatewayPaymentResult;
use Commerz\Sales\Gateways\Data\GatewayRefundRequest;
use Commerz\Sales\Gateways\Data\GatewayRefundResult;
use Commerz\Sales\Gateways\Enums\GatewayPaymentStatus;
use Commerz\Sales\Gateways\Enums\GatewayRefundStatus;
use Commerz\Sales\Gateways\Exceptions\PaymentDeclined;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionRequest;
use RuntimeException;

/**
 * Эталон P7.2 (v4.0; Audit B #12, #35, #36; Audit B2 #25, #50; Audit B3 #16):
 * - Импортирует Deptrac-безопасный контракт `Marketplace\Contracts\Purchase\PurchaseAdmissionPort`
 *   и вызывает точный метод `$this->purchaseAdmission->admit(new PurchaseAdmissionRequest(...))->allowed` (1:1 с P7.2:61).
 * - Читает таблицу `mkt_ai_credit_packs`, используя единую каноническую колонку `title` (B2 #50).
 * - Использует реальные `Commerz\Identity\{SellableRef, SellerRef::of(...)}`, `(string) $ref`,
 *   `Money::ofMinor(..., Currency::of('RUB'))` и точный конструктор `SellableSnapshot(ref:, sku:, name:, ...)`.
 */
final class AiCreditPackSellableProvider implements SellableProvider
{
    public function __construct(
        private readonly PurchaseAdmissionPort $purchaseAdmission,
    ) {}

    public function key(): string
    {
        return 'edufy.ai_pack';
    }

    /**
     * @param  list<SellableRef>  $refs
     * @return array<string, SellableSnapshot>
     */
    public function resolve(array $refs, CommerceContext $context): array
    {
        $ids = array_map(static fn (SellableRef $ref): string => $ref->id, $refs);
        if ($ids === []) {
            return [];
        }

        $rows = DB::connection('commerce')
            ->table('mkt_ai_credit_packs')
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $ref = SellableRef::of('edufy.ai_pack', (string) $row->id);
            $decision = $this->purchaseAdmission->admit(new PurchaseAdmissionRequest(
                sellableKind: 'ai_pack',
                sellableId: (string) $row->id,
                targetSegment: (string) $row->target_segment,
                customerRef: $context->customer !== null ? (string) $context->customer : null,
            ));

            $out[(string) $ref] = new SellableSnapshot(
                ref: $ref,
                sku: (string) $row->sku,
                name: (string) $row->title, // Единая каноническая колонка `mkt_ai_credit_packs.title` (B2 #50).
                kind: SellableKind::Digital,
                requiresShipping: false,
                purchasable: $decision->allowed,
                unavailableReason: $decision->allowed ? null : $decision->reason,
                basePrice: Money::ofMinor((int) $row->price_minor, Currency::of('RUB')),
                taxClass: (string) $row->tax_class,
                attributes: [
                    'credits_minor' => (int) $row->credits_minor,
                    'expires_after_days' => $row->expires_after_days !== null ? (int) $row->expires_after_days : 0,
                    'target_segment' => (string) $row->target_segment, // school_topup | parent_family | tutor
                ],
                categories: ['ai_credits'],
                sellerRef: SellerRef::of('seller', 'edufy_platform'),
            );
        }

        return $out;
    }
}

/**
 * Персистентная привязка возврата в `mkt_payment_refund_bindings` (Audit B3 #4; Audit B4 #5; Audit B5 #4, #17):
 * создаётся ВНУТРИ `BilliumPaymentGateway::refund(GatewayRefundRequest $request)` (ПОСЛЕ того, как Commerz
 * `RefundJournal::open()` сгенерировал реальный `$request->reference = 'refund:{id}'`, но ДО вызова PSP!)
 * в состоянии **`'frozen_pending_submit'`** (НИКОГДА `'submitted'` до ответа PSP!), переводится в `'submitted'`
 * ТОЛЬКО после ответа `BillingPaymentPort::initiateRefund()`, и переводится в `'failed_released'` с освобождением
 * заморозки Tariffler как при терминальном `Failed`, так и при подтверждённом отсутствии возврата (`null`) в `findRefund()`!
 */
final readonly class PaymentRefundBinding
{
    public function __construct(
        public string $refundReference,      // PK: `refund:{id}`
        public string $paymentReference,     // `payment:{id}`
        public string $orderId,              // UUID заказа
        public string $orderLineId,          // UUID конкретной строки заказа (Audit B5 #17)
        public string $sellerRef,
        public string $freezeToken,          // UUID UNIQUE
        public int $frozenCreditsMinor,
        public int $maxRefundableMinor,
        public string $state,                // frozen_pending_submit | submitted | settled | failed_released
        public ?string $returnId = null,
        public ?string $downstreamGrantRef = null,
    ) {}
}

/**
 * Результат точного разрешения строки заказа и целевого гранта для возврата по `($refundReference, $paymentReference)`
 * (`cmz_refunds.return_id` -> `cmz_return_lines.order_line_id` -> `mkt_order_line_fulfillments`, Audit B5 #17).
 */
final readonly class RefundOrderTarget
{
    public function __construct(
        public string $orderId,
        public string $orderLineId,
        public string $sellerRef,
        public ?string $returnId = null,
        public ?string $downstreamGrantRef = null,
    ) {}
}

final class RefundTargetNotFoundException extends RuntimeException {}

final class AmbiguousRefundTargetException extends RuntimeException {}

interface PaymentOrderTargetResolver
{
    /**
     * Разрешает конкретную строку заказа и грант для возврата (Audit B5 #17):
     * 1. Находит `cmz_refunds` по `reference = $refundReference` (проверяя соответствие `paymentReference`).
     * 2. Если `return_id IS NOT NULL` — читает `cmz_return_lines` (`return_id -> order_line_id`) +
     *    `mkt_order_line_fulfillments` и однозначно определяет возвращаемую строку и её грант.
     * 3. Если `return_id IS NULL` — допускает fallback ТОЛЬКО для однострочного заказа (1 строка);
     *    для многострочного заказа без `return_id` бросает `AmbiguousRefundTargetException` (fail-closed!).
     *
     * @throws RefundTargetNotFoundException
     * @throws AmbiguousRefundTargetException
     */
    public function resolveForRefund(string $refundReference, string $paymentReference): RefundOrderTarget;
}

/**
 * Эталонная реализация `PaymentOrderTargetResolver` поверх реальных таблиц Commerz (`cmz_refunds`, `cmz_payments`,
 * `cmz_return_lines`, `cmz_order_lines`) и `mkt_order_line_fulfillments` (Audit B5 #17).
 */
final class DatabasePaymentOrderTargetResolver implements PaymentOrderTargetResolver
{
    /** @var \Closure(): \Illuminate\Database\ConnectionInterface */
    private readonly \Closure $dbResolver;

    /**
     * @param  (\Closure(): \Illuminate\Database\ConnectionInterface)|null  $dbResolver
     */
    public function __construct(?\Closure $dbResolver = null)
    {
        $this->dbResolver = $dbResolver ?? static fn () => DB::connection('commerce');
    }

    public function resolveForRefund(string $refundReference, string $paymentReference): RefundOrderTarget
    {
        $db = ($this->dbResolver)();

        $refund = $db->table('cmz_refunds')
            ->where('reference', $refundReference)
            ->first();
        if ($refund === null) {
            throw new RefundTargetNotFoundException('Refund record not found for reference='.$refundReference);
        }

        $payment = $db->table('cmz_payments')
            ->where('id', (string) $refund->payment_id)
            ->first();
        if ($payment === null || (string) $payment->reference !== $paymentReference) {
            throw new RefundTargetNotFoundException(sprintf(
                'Payment reference mismatch for refund=%s (expected %s).',
                $refundReference,
                $paymentReference,
            ));
        }

        $orderId = (string) $refund->order_id;
        $returnId = isset($refund->return_id) && is_string($refund->return_id) && $refund->return_id !== ''
            ? $refund->return_id
            : null;

        if ($returnId !== null) {
            $returnLineIds = array_values(array_unique(array_map(
                static fn (object $row): string => (string) $row->order_line_id,
                $db->table('cmz_return_lines')
                    ->where('return_id', $returnId)
                    ->orderBy('order_line_id')
                    ->get()
                    ->all(),
            )));

            if ($returnLineIds === []) {
                throw new RefundTargetNotFoundException(sprintf(
                    'Return %s referenced by refund %s has no cmz_return_lines rows.',
                    $returnId,
                    $refundReference,
                ));
            }
            if (count($returnLineIds) > 1) {
                throw new AmbiguousRefundTargetException(sprintf(
                    'Return %s for refund %s spans %d order lines; per-line refund target is ambiguous.',
                    $returnId,
                    $refundReference,
                    count($returnLineIds),
                ));
            }

            $orderLineId = $returnLineIds[0];
        } else {
            // Fallback БЕЗ return_id разрешён СТРОГО для однострочного заказа!
            $orderLineIds = array_values(array_unique(array_map(
                static fn (object $row): string => (string) $row->id,
                $db->table('cmz_order_lines')
                    ->where('order_id', $orderId)
                    ->orderBy('position')
                    ->get()
                    ->all(),
            )));

            if ($orderLineIds === []) {
                throw new RefundTargetNotFoundException('Order has no lines for order_id='.$orderId);
            }
            if (count($orderLineIds) > 1) {
                throw new AmbiguousRefundTargetException(sprintf(
                    'Multi-line order %s (%d lines) requires cmz_refunds.return_id to resolve exact line/grant for refund %s.',
                    $orderId,
                    count($orderLineIds),
                    $refundReference,
                ));
            }

            $orderLineId = $orderLineIds[0];
        }

        $line = $db->table('cmz_order_lines')
            ->where('id', $orderLineId)
            ->where('order_id', $orderId)
            ->first();
        if ($line === null) {
            throw new RefundTargetNotFoundException(sprintf(
                'Order line %s does not belong to order %s.',
                $orderLineId,
                $orderId,
            ));
        }

        $fulfillment = $db->table('mkt_order_line_fulfillments')
            ->where('order_id', $orderId)
            ->where('order_line_id', $orderLineId)
            ->first();

        $allocation = $db->table('mkt_payment_group_allocations')
            ->where('order_id', $orderId)
            ->first();

        $sellerRef = isset($line->seller_ref) && is_string($line->seller_ref) && $line->seller_ref !== ''
            ? $line->seller_ref
            : (isset($allocation->seller_ref) && is_string($allocation->seller_ref) && $allocation->seller_ref !== ''
                ? $allocation->seller_ref
                : 'seller:edufy_platform');

        $downstreamGrantRef = $fulfillment !== null && isset($fulfillment->downstream_ref) && is_string($fulfillment->downstream_ref)
            ? $fulfillment->downstream_ref
            : null;

        return new RefundOrderTarget(
            orderId: $orderId,
            orderLineId: $orderLineId,
            sellerRef: $sellerRef,
            returnId: $returnId,
            downstreamGrantRef: $downstreamGrantRef,
        );
    }
}

interface PaymentRefundBindingStore
{
    public function createPendingSubmit(PaymentRefundBinding $binding): void;

    public function findByRefundReference(string $refundReference): ?PaymentRefundBinding;

    public function markState(string $refundReference, string $newState): void;
}

/**
 * Доменный отказ пред-PSP авторизации возврата (израсходованы кредиты сверх pro-rata или активный hold в Tariffler).
 * `BilliumPaymentGateway::refund()` транслирует это исключение в `Commerz\Sales\Gateways\Exceptions\PaymentDeclined`,
 * благодаря чему `RefundWorkflow.php:114` фиксирует `RefundStatus::Failed` (НИКОГДА `RefundStatus::Unknown`!)
 * с 0 вызовами PSP! (Audit B4 #5)
 */
final class RefundBlockedByConsumedUsageException extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}

/**
 * Координатор пред-PSP блокировки возврата (v6.0; Audit B2 #4; Audit B3 #4; Audit B4 #5; Audit B5 #4, #17, E2E-14):
 * Вызывается ВНУТРИ `BilliumPaymentGateway::refund(GatewayRefundRequest $request)` ПОСЛЕ генерации реального
 * `$request->reference = 'refund:{id}'` в `Commerz\Sales\Refunds\Internal\RefundJournal::open()`,
 * но СТРОГО ДО вызова PSP (`BillingPaymentPort::initiateRefund()`)!
 * 1. Атомарно блокирует конкретную строку `mkt_order_line_fulfillments` (разрешённую по `cmz_refunds.return_id` ->
 *    `cmz_return_lines.order_line_id`) + соответствующий Tariffler-грант через `Billing\Contracts\RefundAuthorizationPort`
 *    (0 прямых импортов `Tariffler\*` из `Marketplace`!).
 * 2. Проверяет отсутствие открытых удержаний (`held|dispatching|pending_reconciliation`).
 * 3. Замораживает точный неиспользованный остаток кредитов (например, `400/500`), чтобы параллельный
 *    spend не мог его потратить во время полёта HTTP-вызова к PSP!
 * 4. Вычисляет предельно допустимую сумму возврата `floor(lineTotalMinor * unusedMinor / initialMinor)`
 *    и при превышении (`$requestedAmountMinor > $lock->maxRefundableMinor`) освобождает заморозку и бросает
 *    `RefundBlockedByConsumedUsageException` (транслируется шлюзом в Commerz `PaymentDeclined` -> `RefundStatus::Failed`!).
 * 5. Персистит строку `mkt_payment_refund_bindings` в состоянии **`state = 'frozen_pending_submit'`** ДО вызова PSP!
 *    Перевод в `'submitted'` происходит ТОЛЬКО после получения ответа PSP; при отказе либо при подтверждённом
 *    отсутствии возврата (`findRefund() === null`) freeze освобождается и состояние переводится в `'failed_released'`!
 */
final class RefundPreAuthorizationCoordinator
{
    /** @var \Closure(): int */
    private readonly \Closure $transactionLevel;

    /**
     * @param  (\Closure(): int)|null  $transactionLevel
     */
    public function __construct(
        private readonly RefundAuthorizationPort $refundAuthorization,
        private readonly PaymentRefundBindingStore $bindings,
        ?\Closure $transactionLevel = null,
    ) {
        $this->transactionLevel = $transactionLevel ?? static fn (): int => DB::connection('commerce')->transactionLevel();
    }

    public function authorizeAndFreezeForGatewayRequest(
        GatewayRefundRequest $request,
        RefundOrderTarget $target,
    ): PaymentRefundBinding {
        if (($this->transactionLevel)() > 0) {
            throw new LogicException('RefundPreAuthorizationCoordinator must execute outside caller TX (Tx0).');
        }

        $requestedAmountMinor = $request->amount->amountMinor;
        $currency = $request->amount->currency->code;

        $lock = $this->refundAuthorization->preAuthorizeAndFreezeRefund(
            refundReference: $request->reference,
            orderId: $target->orderId,
            orderLineId: $target->orderLineId,
            paymentReference: $request->paymentReference,
            requestedAmountMinor: $requestedAmountMinor,
            currency: $currency,
        );

        if (($lock->blockedReason ?? null) !== null) {
            if (($lock->refundFreezeToken ?? '') !== '') {
                $this->refundAuthorization->releaseFreeze($lock->refundFreezeToken, (string) $lock->blockedReason);
            }

            throw new RefundBlockedByConsumedUsageException(
                (string) $lock->blockedReason,
                sprintf('Refund %s blocked before PSP (%s) for order=%s line=%s.', $request->reference, (string) $lock->blockedReason, $target->orderId, $target->orderLineId),
            );
        }

        if ($requestedAmountMinor > $lock->maxRefundableMinor) {
            $this->refundAuthorization->releaseFreeze($lock->refundFreezeToken, 'requested_amount_exceeds_unused_prorata');

            throw new RefundBlockedByConsumedUsageException(
                'requested_amount_exceeds_unused_prorata',
                sprintf(
                    'Refund amount %d exceeds pro-rata unused ceiling %d for order=%s line=%s.',
                    $requestedAmountMinor,
                    $lock->maxRefundableMinor,
                    $target->orderId,
                    $target->orderLineId,
                ),
            );
        }

        // Audit B5 #4: персистим binding со статусом 'frozen_pending_submit' ДО сетевого вызова PSP!
        $binding = new PaymentRefundBinding(
            refundReference: $request->reference,
            paymentReference: $request->paymentReference,
            orderId: $target->orderId,
            orderLineId: $target->orderLineId,
            sellerRef: $target->sellerRef,
            freezeToken: $lock->refundFreezeToken,
            frozenCreditsMinor: $lock->frozenUnusedCreditsMinor,
            maxRefundableMinor: $lock->maxRefundableMinor,
            state: 'frozen_pending_submit',
            returnId: $target->returnId,
            downstreamGrantRef: $target->downstreamGrantRef,
        );

        $this->bindings->createPendingSubmit($binding);

        return $binding;
    }

    public function applyTerminalFailureIfHeld(PaymentRefundBinding $binding, string $reason): void
    {
        if (in_array($binding->state, ['frozen_pending_submit', 'submitted'], true)) {
            $this->refundAuthorization->releaseFreeze($binding->freezeToken, $reason);
            $this->bindings->markState($binding->refundReference, 'failed_released');
        }
    }
}

/**
 * Эталон P7.3 (v6.0; Audit B #37, #45; Audit B2 #4; Audit B3 #4; Audit B4 #5; Audit B5 #4, #17):
 * Реализует реальный SPI `Commerz\Sales\Gateways\Contracts\PaymentGateway` (все 5 методов:
 * `key`, `initiate`, `find`, `refund`, `findRefund`), используя реальные поля
 * `GatewayRefundRequest(reference, paymentReference, paymentExternalId, amount, reason)` и таблицу
 * `mkt_payment_refund_bindings`.
 *
 * КРИТИЧНО (B4 #5; B5 #4, #17):
 * - Commerz `RefundJournal::open()` генерирует `$request->reference = 'refund:{id}'` внутренне ДО вызова
 *   `PaymentGateway::refund()`. ВНУТРИ `BilliumPaymentGateway::refund()`:
 *   1. Ищет существующий binding по `$request->reference` (идемпотентный retry!).
 *   2. Если binding отсутствует — разрешает точную строку заказа и грант через
 *      `PaymentOrderTargetResolver::resolveForRefund($request->reference, $request->paymentReference)`
 *      (`cmz_refunds.return_id` -> `cmz_return_lines.order_line_id` -> `mkt_order_line_fulfillments`; fail-closed
 *      при неоднозначности многострочного заказа без `return_id`!), вызывает
 *      `RefundPreAuthorizationCoordinator::authorizeAndFreezeForGatewayRequest(...)` — персистит binding
 *      со статусом **`'frozen_pending_submit'`** ДО вызова PSP! При отказе (`RefundBlockedByConsumedUsageException` /
 *      `RefundTargetNotFoundException` / `AmbiguousRefundTargetException`) бросает **`PaymentDeclined`**
 *      (Commerz `RefundWorkflow.php:114` фиксирует **`RefundStatus::Failed`**, а не `Unknown`, с 0 вызовами PSP!).
 *   3. Вызывает `BillingPaymentPort::initiateRefund(...)`, и **ТОЛЬКО ПОСЛЕ ответа PSP** переводит binding
 *      из `'frozen_pending_submit'` в **`'submitted'`**!
 * - `findRefund(string $reference)` (Audit B5 #4):
 *   1. Если провайдер вернул **`null`** (подтверждённое отсутствие возврата — в т. ч. при краше между записью
 *      `'frozen_pending_submit'` и отправкой в PSP!), и локальный binding находится в `'frozen_pending_submit'` или
 *      `'submitted'` — атомарно освобождает заморозку Tariffler (`releaseFreeze()`) и переводит binding в
 *      **`'failed_released'`** ДО возврата `null` в Commerz `RefundWorkflow` (который затем фиксирует `RefundStatus::Failed`
 *      в `RefundWorkflow.php:170-179`)!
 *   2. Если провайдер вернул терминальный `GatewayRefundStatus::Failed` — также освобождает freeze и переводит
 *      binding в `'failed_released'`.
 *   3. При `GatewayRefundStatus::Pending` / `Unknown` (не `null`) freeze УДЕРЖИВАЕТСЯ до подтверждения исхода!
 *
 * ВАЖНО (Deptrac): `Marketplace` НИКОГДА не импортирует `Billium\*` или `Tariffler\*` напрямую!
 */
final class BilliumPaymentGateway implements PaymentGateway
{
    /** @var \Closure(): int */
    private readonly \Closure $transactionLevel;

    /**
     * @param  (\Closure(): int)|null  $transactionLevel
     */
    public function __construct(
        private readonly BillingPaymentPort $billingPayments,
        private readonly PaymentRefundBindingStore $refundBindings,
        private readonly RefundPreAuthorizationCoordinator $refundCoordinator,
        private readonly PaymentOrderTargetResolver $paymentTargets,
        ?\Closure $transactionLevel = null,
    ) {
        $this->transactionLevel = $transactionLevel ?? static fn (): int => DB::connection('commerce')->transactionLevel();
    }

    public function key(): string
    {
        return 'billium_acquiring';
    }

    public function initiate(GatewayPaymentRequest $request): GatewayPaymentResult
    {
        if (($this->transactionLevel)() > 0) {
            throw new LogicException('BilliumPaymentGateway::initiate() must execute outside DB transaction (PAY-02).');
        }

        $outcome = $this->billingPayments->initiateAcquiringPayment(
            paymentReference: $request->reference,
            orderRef: $request->orderRef,
            orderNumber: $request->orderNumber,
            amountMinor: $request->amount->amountMinor,
            currency: $request->amount->currency->code,
            customerRef: $request->customer !== null ? (string) $request->customer : null,
            customerEmail: $request->customerEmail,
            meta: $request->meta,
        );

        return new GatewayPaymentResult(
            status: GatewayPaymentStatus::from($outcome->status),
            externalId: $outcome->billiumOperationRef,
            authorized: $outcome->authorizedMinor !== null ? Money::ofMinor($outcome->authorizedMinor, $request->amount->currency) : null,
            captured: $outcome->capturedMinor !== null ? Money::ofMinor($outcome->capturedMinor, $request->amount->currency) : null,
            actionUrl: $outcome->confirmationUrl,
            meta: [
                'billium_operation_ref' => $outcome->billiumOperationRef,
                'order_group_ref' => $outcome->orderGroupRef ?? '',
            ],
        );
    }

    public function find(string $reference): ?GatewayPaymentResult
    {
        if (($this->transactionLevel)() > 0) {
            throw new LogicException('BilliumPaymentGateway::find() must execute outside DB transaction.');
        }

        $found = $this->billingPayments->findPaymentByReference($reference);
        if ($found === null) {
            return null;
        }

        $currency = Currency::of($found->currency);

        return new GatewayPaymentResult(
            status: GatewayPaymentStatus::from($found->status),
            externalId: $found->billiumOperationRef,
            authorized: $found->authorizedMinor !== null ? Money::ofMinor($found->authorizedMinor, $currency) : null,
            captured: $found->capturedMinor !== null ? Money::ofMinor($found->capturedMinor, $currency) : null,
            actionUrl: $found->confirmationUrl,
            meta: ['billium_operation_ref' => $found->billiumOperationRef],
        );
    }

    public function refund(GatewayRefundRequest $request): GatewayRefundResult
    {
        if (($this->transactionLevel)() > 0) {
            throw new LogicException('BilliumPaymentGateway::refund() must execute outside DB transaction.');
        }

        // Шаг 1 (Audit B4 #5; B5 #4, #17): ищем существующий binding по $request->reference (идемпотентный retry);
        // если его ещё нет — разрешаем КОНКРЕТНУЮ строку заказа через resolveForRefund($request->reference, $request->paymentReference),
        // замораживаем её Tariffler-грант и персистим binding со статусом 'frozen_pending_submit' ДО вызова PSP!
        $binding = $this->refundBindings->findByRefundReference($request->reference);
        if ($binding === null) {
            try {
                $target = $this->paymentTargets->resolveForRefund($request->reference, $request->paymentReference);
                $binding = $this->refundCoordinator->authorizeAndFreezeForGatewayRequest(
                    request: $request,
                    target: $target,
                );
            } catch (RefundTargetNotFoundException $e) {
                throw new PaymentDeclined($this->key(), 'refund_payment_target_not_found');
            } catch (AmbiguousRefundTargetException $e) {
                throw new PaymentDeclined($this->key(), 'refund_target_ambiguous_missing_return_id');
            } catch (RefundBlockedByConsumedUsageException $e) {
                // RefundWorkflow.php:114 ловит PaymentDeclined и чисто помечает попытку как RefundStatus::Failed (НЕ Unknown)!
                throw new PaymentDeclined($this->key(), $e->reasonCode);
            }
        }

        if ($binding->paymentReference !== $request->paymentReference) {
            throw new PaymentDeclined($this->key(), 'refund_payment_reference_mismatch');
        }
        if ($binding->state === 'failed_released') {
            throw new PaymentDeclined($this->key(), 'refund_binding_already_failed_released');
        }
        if ($request->amount->amountMinor > $binding->maxRefundableMinor) {
            throw new PaymentDeclined($this->key(), 'requested_amount_exceeds_unused_prorata');
        }

        // Шаг 2 (Audit B5 #4): вызываем PSP при binding.state === 'frozen_pending_submit' (НЕ помечая 'submitted' заранее!).
        $res = $this->billingPayments->initiateRefund(
            refundReference: $request->reference,
            paymentReference: $request->paymentReference,
            paymentExternalId: $request->paymentExternalId,
            amountMinor: $request->amount->amountMinor,
            currency: $request->amount->currency->code,
            reason: $request->reason,
            refundFreezeToken: $binding->freezeToken,
        );

        // Шаг 3 (Audit B5 #4): переводим в 'submitted' ТОЛЬКО после получения ответа PSP!
        if ($binding->state === 'frozen_pending_submit') {
            $this->refundBindings->markState($binding->refundReference, 'submitted');
            $binding = new PaymentRefundBinding(
                refundReference: $binding->refundReference,
                paymentReference: $binding->paymentReference,
                orderId: $binding->orderId,
                orderLineId: $binding->orderLineId,
                sellerRef: $binding->sellerRef,
                freezeToken: $binding->freezeToken,
                frozenCreditsMinor: $binding->frozenCreditsMinor,
                maxRefundableMinor: $binding->maxRefundableMinor,
                state: 'submitted',
                returnId: $binding->returnId,
                downstreamGrantRef: $binding->downstreamGrantRef,
            );
        }

        $status = GatewayRefundStatus::from($res->status);

        // Шаг 4: единая обработка терминального отказа (идентично findRefund()!).
        if ($status === GatewayRefundStatus::Failed) {
            $this->refundCoordinator->applyTerminalFailureIfHeld($binding, 'psp_refund_failed');
        }

        return new GatewayRefundResult(
            status: $status,
            externalId: $res->billiumRefundRef,
            meta: [
                'billium_refund_ref' => $res->billiumRefundRef,
                'refund_freeze_token' => $binding->freezeToken,
                'frozen_credits_minor' => (string) $binding->frozenCreditsMinor,
                'order_line_id' => $binding->orderLineId,
            ],
        );
    }

    public function findRefund(string $reference): ?GatewayRefundResult
    {
        if (($this->transactionLevel)() > 0) {
            throw new LogicException('BilliumPaymentGateway::findRefund() must execute outside DB transaction.');
        }

        $found = $this->billingPayments->findRefundByReference($reference);
        if ($found === null) {
            // Audit B5 #4: провайдер подтвердил отсутствие возврата (в т. ч. при падении процесса
            // между записью 'frozen_pending_submit' и вызовом PSP). Commerz RefundWorkflow.php:170
            // терминально переведёт возврат в RefundStatus::Failed — обязаны освободить freeze
            // и перевести binding в 'failed_released' ДО возврата null!
            $binding = $this->refundBindings->findByRefundReference($reference);
            if ($binding !== null && in_array($binding->state, ['frozen_pending_submit', 'submitted'], true)) {
                $this->refundCoordinator->applyTerminalFailureIfHeld($binding, 'psp_refund_absent_on_lookup');
            }

            return null;
        }

        $status = GatewayRefundStatus::from($found->status);

        // Audit B3 #4 / B4 #5 / B5 #4: при восстановлении после unknown/pending применяем ТОЧНО ТАКОЙ ЖЕ
        // терминальный переход: обнаруженный Failed обязан освободить заморозку в Tariffler!
        if ($status === GatewayRefundStatus::Failed) {
            $binding = $this->refundBindings->findByRefundReference($reference);
            if ($binding !== null) {
                $this->refundCoordinator->applyTerminalFailureIfHeld($binding, 'psp_refund_failed_on_lookup');
            }
        }

        return new GatewayRefundResult(
            status: $status,
            externalId: $found->billiumRefundRef,
            meta: ['billium_refund_ref' => $found->billiumRefundRef],
        );
    }
}

interface CommerceDomainEventPublisher
{
    /** @param array<string, mixed> $payload */
    public function publish(string $eventName, string $idempotencyKey, array $payload): void;
}

/**
 * Локальный доменный сервис исполнения строки `edufy.listing:*` внутри модуля `Marketplace` (B2 #27):
 * создаёт/подтверждает `mkt_purchases`, рассчитывает комиссию (`CommissionResolver`) и записывает
 * проводку в `mkt_author_ledger` с инвариантом `commission_minor + net_minor === gross_minor`.
 */
interface ListingFulfillmentService
{
    public function fulfillListingLine(
        string $effectKey,
        string $orderId,
        string $lineId,
        string $listingId,
        string $customerRef,
        int $grossMinor,
        string $currency,
        DateTimeImmutable $paidAt,
    ): string;
}

/**
 * Исключение fail-closed отказа при неизвестном типе sellable в `EdufyCommerceOutboxConsumer` (Audit B5 #12):
 * запрещает молча писать фиктивную строку `status = 'fulfilled'` с `downstream_ref = null`!
 */
final class UnsupportedSellableFulfillmentTypeException extends RuntimeException {}

/**
 * Квитанция постановки физической отгрузки мерча/товаров в очередь доставки (Audit B5 #12).
 */
final readonly class PhysicalShipmentDispatchReceipt
{
    public function __construct(
        public string $shipmentDispatchId,
    ) {
        if (trim($shipmentDispatchId) === '') {
            throw new InvalidArgumentException('Physical shipment dispatch requires a non-empty shipmentDispatchId.');
        }
    }
}

/**
 * Порт постановки физической позиции (`edufy.physical_merchandise:*` / physical `variant:*`) в контур отгрузки
 * (`cmz_fulfillments` / `commerz-shipping`, Audit B5 #12).
 */
interface PhysicalShipmentFulfillmentPort
{
    public function enqueueShipment(
        string $effectKey,
        string $orderId,
        string $lineId,
        string $sellableRef,
        string $sku,
        int $quantity,
        string $customerRef,
        DateTimeImmutable $paidAt,
    ): PhysicalShipmentDispatchReceipt;
}

/**
 * Эталон P7.3 (v6.0; Audit B #11, #27, #34, #38, #45; Audit B2 #4, #26, #27; Audit B3 #14, #15; Audit B5 #12):
 * Реальный `Commerz\Outbox\Contracts\OutboxConsumer`.
 * - Проверяет `$event->type` (НЕ `$event->name`!).
 * - Читает **НЕИЗМЕНЯЕМЫЙ `paid_at` из реальной таблицы Commerz `cmz_order_events`**
 *   (`WHERE order_id = ? AND type = 'payment_state_changed' AND data->>'to' = 'paid' ORDER BY id ASC LIMIT 1` -> `created_at`,
 *   1:1 с `OrderJournal.php:36` и `OrderStatus.php:215`, с fallback на `$event->occurredAt`).
 * - Единая таблица квитанций исполнения строк: **`mkt_order_line_fulfillments`** (`UNIQUE(order_id, order_line_id)`),
 *   единый ключ эффекта: **`cmz:order:{order_id}:line:{line_id}:fulfill`**, единый публичный порт Billing:
 *   **`Billing\Contracts\CommerceFulfillmentPort`** (`fulfillTariffPlanLine`, `fulfillAiCreditPackLine`,
 *   `fulfillTutorPackLine`, `finalizeFrozenRefund`)!
 * - **Audit B5 #12:**
 *   - Физический мерч (`edufy.physical_merchandise:*` или physical `variant:*`) передаётся в `PhysicalShipmentFulfillmentPort`
 *     и записывается строго со статусом **`status = 'awaiting_shipment'`** и непустым **`shipment_dispatch_id`**
 *     (НИКОГДА `'fulfilled'` с `downstream_ref = null`!).
 *   - Любой неизвестный тип sellable немедленно отклоняется fail-closed исключением **`UnsupportedSellableFulfillmentTypeException`**!
 * - На `sales.refund_succeeded` финализирует предварительно замороженный возврат и переводит
 *   `mkt_payment_refund_bindings.state = 'settled'`.
 */
final class EdufyCommerceOutboxConsumer implements OutboxConsumer
{
    /** @var \Closure(): \Illuminate\Database\ConnectionInterface */
    private readonly \Closure $dbResolver;

    /**
     * @param  (\Closure(): \Illuminate\Database\ConnectionInterface)|null  $dbResolver
     */
    public function __construct(
        private readonly CommerceFulfillmentPort $fulfillmentPort,
        private readonly ListingFulfillmentService $listingFulfillment,
        private readonly PhysicalShipmentFulfillmentPort $physicalShipmentFulfillment,
        private readonly PaymentRefundBindingStore $refundBindings,
        private readonly CommerceDomainEventPublisher $outbox,
        ?\Closure $dbResolver = null,
    ) {
        $this->dbResolver = $dbResolver ?? static fn () => DB::connection('commerce');
    }

    public function key(): string
    {
        return 'edufy.commerce.fulfillment';
    }

    public function consume(IntegrationEvent $event): void
    {
        if ($event->type === 'sales.payment_state_changed' && ($event->payload['to'] ?? null) === 'paid') {
            $orderId = (string) $event->payload['order_id'];
            $this->handleOrderPaid($orderId, $event->occurredAt);

            return;
        }

        if ($event->type === 'sales.refund_succeeded') {
            $this->handleRefundSucceeded(
                orderId: (string) $event->payload['order_id'],
                refundId: (string) $event->payload['refund_id'],
                paymentId: (string) $event->payload['payment_id'],
                amountMinor: (int) $event->payload['amount_minor'],
                currency: (string) $event->payload['currency'],
                refundedAt: $event->occurredAt,
            );
        }
    }

    private function handleOrderPaid(string $orderId, DateTimeImmutable $eventOccurredAt): void
    {
        $db = ($this->dbResolver)();
        $order = $db->table('cmz_orders')->where('id', $orderId)->first();
        if ($order === null) {
            throw new LogicException("Order [{$orderId}] not found during outbox fulfillment.");
        }

        // КРИТИЧНО (Audit B3 #15): читаем реальную таблицу Commerz `cmz_order_events`
        // (OrderJournal.php:36 -> table 'order_events' с префиксом 'cmz_', OrderStatus.php:215 -> type='payment_state_changed', data->>'to'='paid')
        // с fallback на неизменяемый $eventOccurredAt (НИКОГДА не читать `cmz_orders.updated_at`!).
        $paidEventRow = $db->table('cmz_order_events')
            ->where('order_id', $orderId)
            ->where('type', 'payment_state_changed')
            ->whereRaw("data->>'to' = ?", ['paid'])
            ->orderBy('id', 'asc')
            ->first();

        $frozenPaidAt = $paidEventRow !== null && isset($paidEventRow->created_at)
            ? (new DateTimeImmutable((string) $paidEventRow->created_at))->setTimezone(new DateTimeZone('UTC'))
            : $eventOccurredAt->setTimezone(new DateTimeZone('UTC'));

        $lines = $db->table('cmz_order_lines')->where('order_id', $orderId)->orderBy('position')->get();
        $hasSubscriptionLine = false;

        foreach ($lines as $line) {
            $sellableRef = (string) $line->sellable_ref;
            $lineId = (string) $line->id;
            $effectKey = sprintf('cmz:order:%s:line:%s:fulfill', $orderId, $lineId);

            $existing = $db->table('mkt_order_line_fulfillments')
                ->where('effect_key', $effectKey)
                ->first();
            if ($existing !== null && in_array($existing->status ?? null, ['fulfilled', 'awaiting_shipment'], true)) {
                if (str_starts_with($sellableRef, 'edufy.tariff_plan:')) {
                    $hasSubscriptionLine = true;
                }
                continue;
            }

            $downstreamRef = null;
            $shipmentDispatchId = null;
            $status = 'fulfilled';

            if (str_starts_with($sellableRef, 'edufy.ai_pack:')) {
                $receipt = $this->fulfillmentPort->fulfillAiCreditPackLine(
                    effectKey: $effectKey,
                    orderId: $orderId,
                    lineId: $lineId,
                    sellableRef: $sellableRef,
                    customerRef: (string) $order->customer_ref,
                    quantity: (int) $line->quantity,
                    lineTotalMinor: (int) $line->total_minor,
                    paidAt: $frozenPaidAt,
                );
                $downstreamRef = $receipt->grantUuid;
            } elseif (str_starts_with($sellableRef, 'edufy.tariff_plan:')) {
                $hasSubscriptionLine = true;
                $receipt = $this->fulfillmentPort->fulfillTariffPlanLine(
                    effectKey: $effectKey,
                    orderId: $orderId,
                    lineId: $lineId,
                    sellableRef: $sellableRef,
                    customerRef: (string) $order->customer_ref,
                    paidAt: $frozenPaidAt,
                );
                $downstreamRef = $receipt->assignmentId;
            } elseif (str_starts_with($sellableRef, 'edufy.listing:')) {
                $listingId = substr($sellableRef, strlen('edufy.listing:'));
                $downstreamRef = $this->listingFulfillment->fulfillListingLine(
                    effectKey: $effectKey,
                    orderId: $orderId,
                    lineId: $lineId,
                    listingId: $listingId,
                    customerRef: (string) $order->customer_ref,
                    grossMinor: (int) $line->total_minor,
                    currency: (string) $order->currency,
                    paidAt: $frozenPaidAt,
                );
            } elseif (str_starts_with($sellableRef, 'edufy.tutor_pack:')) {
                $receipt = $this->fulfillmentPort->fulfillTutorPackLine(
                    effectKey: $effectKey,
                    orderId: $orderId,
                    lineId: $lineId,
                    sellableRef: $sellableRef,
                    customerRef: (string) $order->customer_ref,
                    quantity: (int) $line->quantity,
                    paidAt: $frozenPaidAt,
                );
                $downstreamRef = $receipt->grantUuid;
            } elseif (self::isPhysicalMerchandiseLine($sellableRef, $line)) {
                // Audit B5 #12: физический мерч/товар НИКОГДА не помечается 'fulfilled' с null-ссылкой!
                // Ставится в очередь отгрузки и фиксируется со статусом 'awaiting_shipment' и непустым shipment_dispatch_id.
                $shipmentReceipt = $this->physicalShipmentFulfillment->enqueueShipment(
                    effectKey: $effectKey,
                    orderId: $orderId,
                    lineId: $lineId,
                    sellableRef: $sellableRef,
                    sku: (string) ($line->sku ?? ''),
                    quantity: (int) $line->quantity,
                    customerRef: (string) $order->customer_ref,
                    paidAt: $frozenPaidAt,
                );
                $shipmentDispatchId = $shipmentReceipt->shipmentDispatchId;
                $downstreamRef = $shipmentReceipt->shipmentDispatchId;
                $status = 'awaiting_shipment';
            } else {
                // Audit B5 #12: неизвестный тип sellable всегда fail-closed!
                throw new UnsupportedSellableFulfillmentTypeException(sprintf(
                    'Unsupported sellable fulfillment type for order=%s line=%s sellable_ref=%s kind=%s.',
                    $orderId,
                    $lineId,
                    $sellableRef,
                    (string) ($line->kind ?? 'unknown'),
                ));
            }

            if ($downstreamRef === null || trim($downstreamRef) === '') {
                throw new LogicException(sprintf(
                    'Fulfillment handler returned empty downstream_ref for order=%s line=%s sellable_ref=%s.',
                    $orderId,
                    $lineId,
                    $sellableRef,
                ));
            }

            $db->table('mkt_order_line_fulfillments')->updateOrInsert(
                ['order_id' => $orderId, 'order_line_id' => $lineId],
                [
                    'effect_key' => $effectKey,
                    'sellable_ref' => $sellableRef,
                    'downstream_ref' => $downstreamRef,
                    'shipment_dispatch_id' => $shipmentDispatchId,
                    'frozen_paid_at' => $frozenPaidAt->format(DATE_ATOM),
                    'line_total_minor' => (int) $line->total_minor,
                    'status' => $status,
                    'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
                ],
            );
        }

        $this->outbox->publish('commerce.order.paid', 'order_paid:'.$orderId, [
            'order_id' => $orderId,
            'order_number' => (string) $order->number,
            'customer_ref' => (string) $order->customer_ref,
            'total_minor' => (int) $order->total_minor,
            'currency' => (string) $order->currency,
            'paid_at' => $frozenPaidAt->format(DATE_ATOM),
        ]);

        if ($hasSubscriptionLine) {
            $this->outbox->publish('commerce.subscription.changed', 'sub_changed:'.$orderId, [
                'order_id' => $orderId,
                'customer_ref' => (string) $order->customer_ref,
                'change_kind' => 'activated',
                'effective_at' => $frozenPaidAt->format(DATE_ATOM),
            ]);
        }
    }

    private static function isPhysicalMerchandiseLine(string $sellableRef, object $line): bool
    {
        if (str_starts_with($sellableRef, 'edufy.physical_merchandise:')) {
            return true;
        }

        if (str_starts_with($sellableRef, 'variant:')) {
            $kind = isset($line->kind) ? (string) $line->kind : '';
            $requiresShipping = isset($line->requires_shipping) && (bool) $line->requires_shipping;

            return $kind === 'physical' || $requiresShipping;
        }

        return false;
    }

    private function handleRefundSucceeded(
        string $orderId,
        string $refundId,
        string $paymentId,
        int $amountMinor,
        string $currency,
        DateTimeImmutable $refundedAt,
    ): void {
        $refundReference = 'refund:'.$refundId;
        $binding = $this->refundBindings->findByRefundReference($refundReference);

        // Финализирует заморозку, созданную ДО вызова PSP в RefundPreAuthorizationCoordinator (B3 #4):
        // при полном возврате остатка -> GrantLedger::voidGrant() закрывает 100% $free;
        // при строгом частичном возврате R < unused -> атомарно в 1 TX: GrantLedger::voidGrant() +
        // GrantLedger::issueGrant(quantity: unused - R, replacedGrantId: $grantId, expiresAt: $origExpiresAt, priority: $origPriority).
        $this->fulfillmentPort->finalizeFrozenRefund(
            effectKey: sprintf('cmz:order:%s:refund:%s', $orderId, $refundId),
            orderId: $orderId,
            refundId: $refundId,
            paymentId: $paymentId,
            refundFreezeToken: $binding?->freezeToken,
            refundAmountMinor: $amountMinor,
            currency: $currency,
            refundedAt: $refundedAt,
        );

        if ($binding !== null && $binding->state !== 'settled') {
            $this->refundBindings->markState($refundReference, 'settled');
        }
    }
}
