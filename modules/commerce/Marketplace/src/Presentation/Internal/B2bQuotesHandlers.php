<?php

declare(strict_types=1);

namespace Marketplace\Presentation\Internal;

use Commerz\B2b\Approvals\Contracts\ApprovalFlows;
use Commerz\B2b\Approvals\Data\ApproveFlow;
use Commerz\B2b\Approvals\Data\InitiateApprovalFlow;
use Commerz\B2b\BusinessUnits\Contracts\BusinessUnits;
use Commerz\B2b\BusinessUnits\Enums\AssociateRole;
use Commerz\B2b\Quotes\Contracts\B2bQuotes;
use Commerz\B2b\Quotes\Data\ConvertQuoteToOrder;
use Commerz\B2b\Quotes\Data\NegotiatedQuoteId;
use Commerz\B2b\Quotes\Data\PublishNegotiatedQuote;
use Commerz\B2b\Quotes\Data\QuoteRequestLineInput;
use Commerz\B2b\Quotes\Data\StageQuote;
use Commerz\B2b\Quotes\Data\SubmitQuoteRequest;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Identity\ActorRef;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Stores\Data\ChannelId;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;

final readonly class B2bQuotesHandlers
{
    public function __construct(private StorefrontHandlers $actors, private BusinessUnits $units,
        private B2bQuotes $quotes, private ApprovalFlows $flows) {}

    public function bind(HandlerRegistry $registry): void
    {
        foreach (['request', 'approve', 'convert'] as $verb) {
            $registry->bind('commerce.b2b.quotes.'.$verb, fn ($r) => $this->actors->usingDecisions($r, fn () => $this->handle($r, $verb)),
                fn ($r) => $this->authorize($r, $verb), prepare: fn ($r) => $this->prepare($r, $verb), revalidate: fn ($r) => $this->authority($r, $verb));
        }
    }

    private function authorize(OperationRequest $r, string $verb): string
    {
        $this->actors->authorize($r);

        return $this->authority($r, $verb);
    }

    private function authority(OperationRequest $r, string $verb): string
    {
        $customer = $this->actors->customer($r);
        $unit = $this->units->findByCode('school_'.$r->payload['school_id']) ?? throw new WireException(ErrorCode::Forbidden);
        $associate = $this->units->resolveAssociate($unit->id, $customer);
        if ($verb === 'request') {
            $allowed = $r->scope['type'] === 'school' && $r->scope['id'] === $r->payload['school_id']
                && $associate?->role === AssociateRole::Buyer && ! $associate->inherited;
        } else {
            $root = $this->units->get($unit->rootId);
            $allowed = $r->scope['type'] === 'ministry' && $root->code === 'ministry_'.$r->scope['id']
                && $associate?->role === AssociateRole::Approver && $associate->definedOnBusinessUnitId->equals($root->id);
        }
        if (! $allowed) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return (string) $customer;
    }

    private function prepare(OperationRequest $r, string $verb): void
    {
        if ($verb === 'approve') {
            return;
        }
        if ($verb === 'convert') {
            $quote = $this->quotes->getNegotiated(new NegotiatedQuoteId($r->payload['quote_id']));
            $context = $quote->context->withCustomer($quote->buyer, $quote->context->customerGroups);
            $refs = array_map(static fn ($line) => $line->sellable->ref, $quote->lines);
        } else {
            $channel = DB::table('cmz_channels')->where('code', 'b2b_procurement')->soleValue('id');
            $context = app(ContextResolver::class)->resolve(new ChannelId($channel))->withCustomer($this->actors->customer($r));
            $refs = array_map(static fn ($line) => SellableRef::fromString($line['sellable_ref']), $r->payload['lines']);
        }
        $this->actors->prepareDecisions($r, $context, $refs);
    }

    private function handle(OperationRequest $r, string $verb): HandlerResult
    {
        $p = $r->payload;
        $customer = $this->actors->customer($r);
        $unit = $this->units->findByCode('school_'.$p['school_id']);
        if ($verb === 'request') {
            $channel = DB::table('cmz_channels')->where('code', 'b2b_procurement')->soleValue('id');
            $context = app(ContextResolver::class)->resolve(new ChannelId($channel))->withCustomer($customer);
            $lines = array_map(static fn ($line) => new QuoteRequestLineInput($line['line_id'],
                SellableRef::fromString($line['sellable_ref']), $line['quantity']), $p['lines']);
            $request = $this->quotes->submitRequest(new SubmitQuoteRequest($unit->id, $customer, $context, $lines,
                billingAddress: isset($p['billing_address']) ? new Address(...$p['billing_address']) : null,
                shippingAddress: isset($p['shipping_address']) ? new Address(...$p['shipping_address']) : null,
                deliveryMethod: $p['delivery_method'] ?? null));
            // The school requests catalog prices. The system publishes those prices without any buyer overrides.
            $seller = ActorRef::of('service', 'commerce');
            $stage = $this->quotes->stage(new StageQuote($request->id, $seller));
            $quote = $this->quotes->publish(new PublishNegotiatedQuote($stage->id, $seller));
            $flow = $this->flows->initiate(new InitiateApprovalFlow($unit->id, $customer, 'negotiated_quote:'.$quote->id->value, $quote->lockedTotal));
            $result = ['quote_request_id' => $request->id->value, 'quote_id' => $quote->id->value, 'flow_id' => $flow->id->value];
        } else {
            $quote = $this->quotes->getNegotiated(new NegotiatedQuoteId($p['quote_id']));
            $flow = $this->flows->findLatestForSubject('negotiated_quote:'.$quote->id->value);
            if (! $quote->businessUnitId->equals($unit->id) || $flow === null || ! $flow->businessUnitId->equals($unit->id)) {
                throw new WireException(ErrorCode::Forbidden);
            }
            if ($verb === 'approve') {
                $approved = $this->flows->approve(new ApproveFlow($flow->id, $customer));
                $result = ['flow_id' => $approved->id->value, 'status' => $approved->status->value];
            } else {
                $order = $this->quotes->convertToOrder(new ConvertQuoteToOrder($quote->id, $quote->buyer, $flow->id,
                    idempotencyKey: new IdempotencyKey($r->operationId), actor: ActorRef::of($customer->type, $customer->id)));
                $result = ['order_ref' => $order->orderRef, 'order_number' => $order->orderNumber];
            }
        }

        return new HandlerResult(['result' => $result]);
    }
}
