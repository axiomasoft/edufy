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
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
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
 * Персистентная привязка возврата в `mkt_payment_refund_bindings` (Audit B3 #4):
 * создаётся `RefundPreAuthorizationCoordinator` ДО вызова Commerz `PaymentGateway::refund()`
 * и читается строго по `$request->reference` (`refund:{id}`) и `$request->paymentReference` (`payment:{id}`) —
 * т.к. у реального `Commerz\Sales\Gateways\Data\GatewayRefundRequest` НЕТ поля `meta`!
 */
final readonly class PaymentRefundBinding
{
    public function __construct(
        public string $refundReference,      // PK: `refund:{id}`
        public string $paymentReference,     // `payment:{id}`
        public string $orderId,              // UUID заказа
        public ?string $orderLineId,         // UUID строки заказа (если возврат по конкретной строке)
        public string $sellerRef,
        public string $freezeToken,          // UUID UNIQUE
        public int $frozenCreditsMinor,
        public int $maxRefundableMinor,
        public string $state,                // frozen | submitted | settled | released_failed
    ) {}
}

interface PaymentRefundBindingStore
{
    public function createFrozen(PaymentRefundBinding $binding): void;

    public function findByRefundReference(string $refundReference): ?PaymentRefundBinding;

    public function markState(string $refundReference, string $newState): void;
}

/**
 * Координатор пред-PSP блокировки возврата (Audit B2 #4; Audit B3 #4, E2E-14):
 * Выполняется СТРОГО ДО вызова Commerz `PaymentGateway::refund()`!
 * 1. Атомарно блокирует `mkt_order_line_fulfillments` + соответствующий Tariffler-грант через
 *    `Billing\Contracts\RefundAuthorizationPort` (0 прямых импортов `Tariffler\*` из `Marketplace`!).
 * 2. Проверяет отсутствие открытых удержаний (`held|dispatching|pending_reconciliation`).
 * 3. Замораживает точный неиспользованный остаток кредитов (например, `400/500`), чтобы параллельный
 *    spend не мог его потратить во время полёта HTTP-вызова к PSP!
 * 4. Вычисляет предельно допустимую сумму возврата `floor(lineTotalMinor * unusedMinor / initialMinor)`
 *    и пересчитанную налоговую базу по исходной `TaxPolicyVersion`.
 * 5. Персистит строку `mkt_payment_refund_bindings (state = 'frozen')`, чтобы `BilliumPaymentGateway::refund()`
 *    и `BilliumPaymentGateway::findRefund()` работали строго по `$request->reference` / `$request->paymentReference`!
 */
final class RefundPreAuthorizationCoordinator
{
    public function __construct(
        private readonly RefundAuthorizationPort $refundAuthorization,
        private readonly PaymentRefundBindingStore $bindings,
    ) {}

    public function lockAndAuthorizeBeforePsp(
        string $refundReference,
        string $paymentReference,
        string $orderId,
        ?string $orderLineId,
        string $sellerRef,
        int $requestedAmountMinor,
        string $currency,
    ): PaymentRefundBinding {
        if (DB::connection('commerce')->transactionLevel() > 0) {
            throw new LogicException('RefundPreAuthorizationCoordinator must execute outside caller TX (Tx0).');
        }

        $lock = $this->refundAuthorization->preAuthorizeAndFreezeRefund(
            refundReference: $refundReference,
            orderId: $orderId,
            orderLineId: $orderLineId,
            paymentReference: $paymentReference,
            requestedAmountMinor: $requestedAmountMinor,
            currency: $currency,
        );

        if ($requestedAmountMinor > $lock->maxRefundableMinor) {
            $this->refundAuthorization->releaseFreeze($lock->refundFreezeToken, 'requested_amount_exceeds_unused_prorata');

            throw new RuntimeException(sprintf(
                'Refund amount %d exceeds pro-rata unused ceiling %d for order=%s.',
                $requestedAmountMinor,
                $lock->maxRefundableMinor,
                $orderId,
            ));
        }

        $binding = new PaymentRefundBinding(
            refundReference: $refundReference,
            paymentReference: $paymentReference,
            orderId: $orderId,
            orderLineId: $orderLineId,
            sellerRef: $sellerRef,
            freezeToken: $lock->refundFreezeToken,
            frozenCreditsMinor: $lock->frozenUnusedCreditsMinor,
            maxRefundableMinor: $lock->maxRefundableMinor,
            state: 'frozen',
        );

        $this->bindings->createFrozen($binding);

        return $binding;
    }

    public function applyTerminalFailureIfHeld(PaymentRefundBinding $binding, string $reason): void
    {
        if (in_array($binding->state, ['frozen', 'submitted'], true)) {
            $this->refundAuthorization->releaseFreeze($binding->freezeToken, $reason);
            $this->bindings->markState($binding->refundReference, 'released_failed');
        }
    }
}

/**
 * Эталон P7.3 (v4.0; Audit B #37, #45; Audit B2 #4; Audit B3 #4):
 * Реализует реальный SPI `Commerz\Sales\Gateways\Contracts\PaymentGateway` (все 5 методов:
 * `key`, `initiate`, `find`, `refund`, `findRefund`), используя реальные поля
 * `GatewayRefundRequest(reference, paymentReference, paymentExternalId, amount, reason)` и таблицу
 * `mkt_payment_refund_bindings`.
 *
 * КРИТИЧНО (B3 #4):
 * - `refund()` ищет предварительно замороженный binding в `mkt_payment_refund_bindings` строго по
 *   `$request->reference` и проверяет совпадение `$request->paymentReference` + `$request->amount->amountMinor <= maxRefundableMinor`!
 * - `findRefund(string $reference)` применяет **ТОЧНО ТАКОЙ ЖЕ терминальный переход**, как `refund()`:
 *   при обнаруженном терминальном `GatewayRefundStatus::Failed` освобождает freeze (`releaseFreeze()`)
 *   и переводит binding в `'released_failed'` (freeze никогда не зависает!).
 * - При `GatewayRefundStatus::Pending` / `Unknown` freeze УДЕРЖИВАЕТСЯ до подтверждения исхода!
 *
 * ВАЖНО (Deptrac): `Marketplace` НИКОГДА не импортирует `Billium\*` или `Tariffler\*` напрямую!
 */
final class BilliumPaymentGateway implements PaymentGateway
{
    public function __construct(
        private readonly BillingPaymentPort $billingPayments,
        private readonly PaymentRefundBindingStore $refundBindings,
        private readonly RefundPreAuthorizationCoordinator $refundCoordinator,
    ) {}

    public function key(): string
    {
        return 'billium_acquiring';
    }

    public function initiate(GatewayPaymentRequest $request): GatewayPaymentResult
    {
        if (DB::connection('commerce')->transactionLevel() > 0) {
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
        if (DB::connection('commerce')->transactionLevel() > 0) {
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
        if (DB::connection('commerce')->transactionLevel() > 0) {
            throw new LogicException('BilliumPaymentGateway::refund() must execute outside DB transaction.');
        }

        // Шаг 1 (Audit B3 #4): ищем binding строго по $request->reference + $request->paymentReference
        // (GatewayRefundRequest не содержит поля meta!).
        $binding = $this->refundBindings->findByRefundReference($request->reference);
        if ($binding === null) {
            throw new RuntimeException('Missing pre-authorized mkt_payment_refund_bindings row for refund '.$request->reference);
        }
        if ($binding->paymentReference !== $request->paymentReference) {
            throw new RuntimeException(sprintf(
                'Payment reference mismatch for refund %s: expected %s, got %s.',
                $request->reference,
                $binding->paymentReference,
                $request->paymentReference,
            ));
        }
        if ($request->amount->amountMinor > $binding->maxRefundableMinor) {
            throw new RuntimeException(sprintf(
                'Refund amount %d exceeds pre-authorized ceiling %d for %s.',
                $request->amount->amountMinor,
                $binding->maxRefundableMinor,
                $request->reference,
            ));
        }

        if ($binding->state === 'frozen') {
            $this->refundBindings->markState($binding->refundReference, 'submitted');
        }

        // Шаг 2: отправляем в PSP ТОЛЬКО предварительно авторизованную сумму под freeze token.
        $res = $this->billingPayments->initiateRefund(
            refundReference: $request->reference,
            paymentReference: $request->paymentReference,
            paymentExternalId: $request->paymentExternalId,
            amountMinor: $request->amount->amountMinor,
            currency: $request->amount->currency->code,
            reason: $request->reason,
            refundFreezeToken: $binding->freezeToken,
        );

        $status = GatewayRefundStatus::from($res->status);

        // Шаг 3: единая обработка терминального отказа (идентично findRefund()!).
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
            ],
        );
    }

    public function findRefund(string $reference): ?GatewayRefundResult
    {
        if (DB::connection('commerce')->transactionLevel() > 0) {
            throw new LogicException('BilliumPaymentGateway::findRefund() must execute outside DB transaction.');
        }

        $found = $this->billingPayments->findRefundByReference($reference);
        if ($found === null) {
            return null;
        }

        $status = GatewayRefundStatus::from($found->status);

        // Audit B3 #4: при восстановлении после unknown/pending применяем ТОЧНО ТАКОЙ ЖЕ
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
 * Эталон P7.3 (v4.0; Audit B #11, #27, #34, #38, #45; Audit B2 #4, #26, #27; Audit B3 #14, #15):
 * Реальный `Commerz\Outbox\Contracts\OutboxConsumer`.
 * - Проверяет `$event->type` (НЕ `$event->name`!).
 * - Читает **НЕИЗМЕНЯЕМЫЙ `paid_at` из реальной таблицы Commerz `cmz_order_events`**
 *   (`WHERE order_id = ? AND type = 'payment_state_changed' AND data->>'to' = 'paid' ORDER BY id ASC LIMIT 1` -> `created_at`,
 *   1:1 с `OrderJournal.php:36` и `OrderStatus.php:215`, с fallback на `$event->occurredAt`).
 * - Единая таблица квитанций исполнения строк: **`mkt_order_line_fulfillments`** (`UNIQUE(order_id, order_line_id)`),
 *   единый ключ эффекта: **`cmz:order:{order_id}:line:{line_id}:fulfill`**, единый публичный порт Billing:
 *   **`Billing\Contracts\CommerceFulfillmentPort`** (`fulfillTariffPlanLine`, `fulfillAiCreditPackLine`,
 *   `fulfillTutorPackLine`, `finalizeFrozenRefund`)!
 * - На `sales.refund_succeeded` финализирует предварительно замороженный возврат и переводит
 *   `mkt_payment_refund_bindings.state = 'settled'`.
 */
final class EdufyCommerceOutboxConsumer implements OutboxConsumer
{
    public function __construct(
        private readonly CommerceFulfillmentPort $fulfillmentPort,
        private readonly ListingFulfillmentService $listingFulfillment,
        private readonly PaymentRefundBindingStore $refundBindings,
        private readonly CommerceDomainEventPublisher $outbox,
    ) {}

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
        $db = DB::connection('commerce');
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
            if ($existing !== null && ($existing->status ?? null) === 'fulfilled') {
                if (str_starts_with($sellableRef, 'edufy.tariff_plan:')) {
                    $hasSubscriptionLine = true;
                }
                continue;
            }

            $downstreamRef = null;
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
            }

            $db->table('mkt_order_line_fulfillments')->updateOrInsert(
                ['order_id' => $orderId, 'order_line_id' => $lineId],
                [
                    'effect_key' => $effectKey,
                    'sellable_ref' => $sellableRef,
                    'downstream_ref' => $downstreamRef,
                    'frozen_paid_at' => $frozenPaidAt->format(DATE_ATOM),
                    'line_total_minor' => (int) $line->total_minor,
                    'status' => 'fulfilled',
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
