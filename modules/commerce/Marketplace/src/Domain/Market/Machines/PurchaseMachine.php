<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Machines;

use Marketplace\Domain\Market\Actions\ConfirmPurchasePayment;
use Marketplace\Domain\Market\Actions\PurchaseListing;
use Marketplace\Domain\Market\Actions\RefundPurchase;
use Marketplace\Domain\Market\Actions\RevokePurchaseAccess;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Policies\MarketPolicy;
use Marketplace\Domain\Market\Services\PurchaseGuard;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class PurchaseMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'course.purchase',
            from: '[*]',
            to: 'pending',
            guard: fn (array $payload): bool => app(PurchaseGuard::class)->forCreate(payload: MarketRow::of($payload)),
            policy: fn (?string $actor, array $payload): bool => app(MarketPolicy::class)->buyer(actorId: $actor, subject: MarketRow::of($payload)),
            action: fn (array $payload, ?string $actorId): string => app(PurchaseListing::class)->createAction(payload: MarketRow::of($payload), actorId: $actorId),
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $moderator = fn (?string $actor, array $subject, array $payload): bool => app(MarketPolicy::class)->moderator(actorId: $actor, subject: MarketRow::of($subject));
        $system = fn (?string $actor): bool => app(MarketPolicy::class)->system(actorId: $actor);

        return [
            new NamedTransition(
                name: 'course.confirm_payment',
                from: ['pending'],
                to: 'paid',
                guard: fn (): bool => true,
                policy: $system,
                action: fn (array $subject, array $payload) => app(ConfirmPurchasePayment::class)->recorded(subject: MarketRow::of($subject)),
            ),
            new NamedTransition(
                name: 'course.refund',
                from: ['paid'],
                to: 'refunded',
                guard: fn (array $subject): bool => (MarketRow::of($subject)['status'] ?? null) === MktPurchaseStatus::Paid->value,
                policy: $system,
                action: fn (array $subject, array $payload) => app(RefundPurchase::class)->recorded(subject: MarketRow::of($subject)),
            ),
            new NamedTransition(
                name: 'course.revoke_access',
                from: ['paid'],
                to: 'revoked',
                guard: fn (array $subject): bool => (MarketRow::of($subject)['status'] ?? null) === MktPurchaseStatus::Paid->value,
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(RevokePurchaseAccess::class)->recorded(subject: MarketRow::of($subject)),
            ),
        ];
    }
}
