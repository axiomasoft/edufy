<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Infrastructure\Contracts\BilliumPaymentAdapter;
use Billium\Core\Contracts\Runtime\CallerContext;
use Edufy\Testing\ServiceTestCase;
use LogicException;
use Tenant\Exceptions\Context\ScopeRequired;

final class CheckoutFinancialCallerTest extends ServiceTestCase
{
    public function test_checkout_consumers_share_the_prepared_caller_until_the_frame_exits(): void
    {
        config([
            'edufy-billing-host.execution.callback_seller' => config('edufy-billing-host.default_seller_ref'),
            'edufy-billing-host.financial_session_authority.actor_ref' => 'first-worker',
            'edufy-billing-host.financial_session_authority.directory' => storage_path('no-lease'),
        ]);
        $context = app(CallerContext::class);
        $failure = new LogicException('Checkout interrupted');
        try {
            BilliumPaymentAdapter::forCheckout(function () use ($context, $failure) {
                config(['edufy-billing-host.financial_session_authority.actor_ref' => 'second-worker']);
                $prepared = $context->current();
                self::assertSame('first-worker', $prepared->actorRef);
                self::assertSame($prepared, app(CallerContext::class)->current());
                throw $failure;
            });
            self::fail('Checkout should propagate the failure');
        } catch (LogicException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertSame('second-worker', BilliumPaymentAdapter::forCheckout(fn () => $context->current()->actorRef));
        $this->expectException(ScopeRequired::class);
        $context->current();
    }
}
