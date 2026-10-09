<?php

declare(strict_types=1);

namespace Billing\Domain\Fsm;

use Billing\Application\Invoices\InvoiceTransitionWriter;
use Billing\Domain\Models\Invoice;
use Closure;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class InvoiceMachine
{
    /**
     * @param  Closure(): InvoiceTransitionWriter  $resolve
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
            new NamedTransition(name: 'invoice.issue', from: ['draft'], to: 'issued', guard: $allow, policy: $allow, action: $action('invoice.issue')),
            new NamedTransition(name: 'invoice.cancel', from: ['draft', 'issued'], to: 'cancelled', guard: $allow, policy: $allow, action: $action('invoice.cancel')),
            new NamedTransition(name: 'invoice.pay', from: ['issued'], to: 'paid', guard: $allow, policy: $allow, action: $action('invoice.pay')),
            new NamedTransition(
                name: 'invoice.overdue',
                from: ['issued'],
                to: 'overdue',
                guard: static function (array $snapshot): bool {
                    $dueAt = $snapshot['due_at'] ?? null;
                    if ($dueAt === null) {
                        return false;
                    }

                    $dueDate = $dueAt instanceof \DateTimeInterface
                        ? $dueAt->format('Y-m-d')
                        : (is_string($dueAt) ? substr($dueAt, 0, 10) : null);

                    return $dueDate !== null && $dueDate < now()->toDateString();
                },
                policy: $allow,
                action: $action('invoice.overdue'),
            ),
            new NamedTransition(name: 'invoice.pay_overdue', from: ['overdue'], to: 'paid', guard: $allow, policy: $allow, action: $action('invoice.pay_overdue')),
        ];
    }

    public function model(): string
    {
        return Invoice::class;
    }
}
