<?php

declare(strict_types=1);

namespace Billing\Domain\Fsm;

use Billing\Application\Payments\PaymentTransitionWriter;
use Billing\Domain\Models\Payment;
use Closure;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class PaymentMachine
{
    /**
     * @param  Closure(): PaymentTransitionWriter  $resolve
     * @return list<NamedTransition>
     */
    public function transitions(Closure $resolve): array
    {
        $allow = static fn (): bool => true;
        $action = static fn (string $edge) => static function (array $snapshot, array $payload) use ($edge, $resolve): void {
            /** @var array<string, mixed> $snapshot */
            /** @var array<string, mixed> $payload */
            $resolve()->transitionAction(edge: $edge, snapshot: $snapshot, payload: $payload);
        };

        return [
            new NamedTransition(name: 'payment.succeed', from: ['pending'], to: 'succeeded', guard: $allow, policy: $allow, action: $action('payment.succeed')),
            new NamedTransition(name: 'payment.fail', from: ['pending'], to: 'failed', guard: $allow, policy: $allow, action: $action('payment.fail')),
            new NamedTransition(name: 'payment.refund', from: ['succeeded'], to: 'refunded', guard: $allow, policy: $allow, action: $action('payment.refund')),
        ];
    }

    public function model(): string
    {
        return Payment::class;
    }
}
