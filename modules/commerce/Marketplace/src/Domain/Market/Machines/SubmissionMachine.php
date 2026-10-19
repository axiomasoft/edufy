<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Machines;

use Edufy\Kernel\StateMachine\NamedTransition;
use Marketplace\Domain\Market\Actions\ApproveSubmission;
use Marketplace\Domain\Market\Actions\RejectSubmission;
use Marketplace\Domain\Market\Actions\SendListingToModeration;
use Marketplace\Domain\Market\Policies\MarketPolicy;
use Marketplace\Domain\Market\Services\MarketPrescreenRunner;

final readonly class SubmissionMachine
{
    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $author = fn (?string $actor, array $subject, array $payload): bool => app(MarketPolicy::class)->author(actorId: $actor, subject: MarketRow::of($subject));
        $moderator = fn (?string $actor, array $subject, array $payload): bool => app(MarketPolicy::class)->moderator(actorId: $actor, subject: MarketRow::of($subject));
        $system = fn (?string $actor): bool => app(MarketPolicy::class)->system(actorId: $actor);

        return [
            new NamedTransition(
                name: 'course.start_prescreen',
                from: ['submitted'],
                to: 'prescreen',
                guard: fn (): bool => true,
                policy: fn (?string $actor, array $subject, array $payload): bool => $system($actor),
                action: fn (array $subject, array $payload) => app(MarketPrescreenRunner::class)->recordStart(subject: MarketRow::of($subject)),
            ),
            new NamedTransition(
                name: 'course.queue_for_review',
                from: ['prescreen'],
                to: 'in_review',
                guard: fn (array $subject, array $payload): bool => app(MarketPrescreenRunner::class)->readyForHuman(subject: MarketRow::of($subject), payload: MarketRow::of($payload)),
                policy: fn (?string $actor, array $subject, array $payload): bool => $system($actor),
                action: fn (array $subject, array $payload): null => null,
            ),
            new NamedTransition(
                name: 'course.request_changes',
                from: ['in_review'],
                to: 'changes_requested',
                guard: fn (): bool => true,
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(RejectSubmission::class)->notes(subject: MarketRow::of($subject), payload: MarketRow::of($payload)),
            ),
            new NamedTransition(
                name: 'course.resubmit',
                from: ['changes_requested'],
                to: 'submitted',
                guard: fn (): bool => true,
                policy: $author,
                action: fn (array $subject, array $payload) => app(SendListingToModeration::class)->notifyModerators(subject: MarketRow::of($subject)),
            ),
            new NamedTransition(
                name: 'course.approve',
                from: ['in_review'],
                to: 'approved',
                guard: fn (): bool => true,
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(ApproveSubmission::class)->recorded(subject: MarketRow::of($subject), payload: MarketRow::of($payload)),
            ),
            new NamedTransition(
                name: 'course.reject',
                from: ['in_review'],
                to: 'rejected',
                guard: fn (): bool => true,
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(RejectSubmission::class)->rejected(subject: MarketRow::of($subject), payload: MarketRow::of($payload)),
            ),
            new NamedTransition(
                name: 'course.withdraw_submission',
                from: ['submitted', 'prescreen', 'in_review', 'changes_requested'],
                to: 'withdrawn',
                guard: fn (): bool => true,
                policy: $author,
                action: fn (array $subject, array $payload) => app(SendListingToModeration::class)->withdrawRecorded(subject: MarketRow::of($subject)),
            ),
        ];
    }
}
