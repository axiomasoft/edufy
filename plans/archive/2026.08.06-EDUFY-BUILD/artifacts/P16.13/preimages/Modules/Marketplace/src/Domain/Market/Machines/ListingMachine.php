<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Machines;

use Marketplace\Domain\Market\Actions\PublishListing;
use Marketplace\Domain\Market\Actions\RelistListing;
use Marketplace\Domain\Market\Actions\RemoveListing;
use Marketplace\Domain\Market\Actions\SendListingToModeration;
use Marketplace\Domain\Market\Actions\WithdrawListing;
use Marketplace\Domain\Market\Policies\MarketPolicy;
use Marketplace\Domain\Market\Services\ListingPublicationGuard;
use Platform\Contracts\NamedTransition;

final readonly class ListingMachine
{
    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $author = fn (?string $actor, array $subject, array $payload): bool => app(MarketPolicy::class)->author(actorId: $actor, subject: $subject);
        $moderator = fn (?string $actor, array $subject, array $payload): bool => app(MarketPolicy::class)->moderator(actorId: $actor, subject: $subject);
        $system = fn (?string $actor): bool => app(MarketPolicy::class)->system(actorId: $actor);
        $guard = fn (): ListingPublicationGuard => app(ListingPublicationGuard::class);

        return [
            new NamedTransition(
                name: 'course.send_to_moderation',
                from: ['draft'],
                to: 'pending',
                guard: fn (array $subject): bool => $guard()->readyForModeration($subject),
                policy: $author,
                action: fn (array $subject, array $payload) => app(SendListingToModeration::class)->openSubmission(subject: $subject, actorId: $this->actor($payload)),
            ),
            new NamedTransition(
                name: 'course.publish',
                from: ['pending'],
                to: 'published',
                guard: fn (array $subject, array $payload): bool => $guard()->publicationAuthorized(
                    listingId: (string) $subject['id'],
                    approvingSubmissionId: is_string($payload['_approving_submission_id'] ?? null) ? $payload['_approving_submission_id'] : null,
                ),
                policy: fn (?string $actor, array $subject, array $payload): bool => $system($actor),
                action: fn (array $subject, array $payload) => app(PublishListing::class)->recorded(subject: $subject, payload: $payload),
            ),
            new NamedTransition(
                name: 'course.return_to_draft',
                from: ['pending'],
                to: 'draft',
                guard: fn (array $subject, array $payload): bool => $guard()->canReturnToDraft(
                    listingId: (string) $subject['id'],
                    closingSubmissionId: is_string($payload['_closing_submission_id'] ?? null) ? $payload['_closing_submission_id'] : null,
                ),
                policy: fn (?string $actor, array $subject, array $payload): bool => $system($actor),
                action: fn (): null => null,
            ),
            new NamedTransition(
                name: 'course.submit_update',
                from: ['published'],
                to: 'pending',
                guard: fn (array $subject): bool => $guard()->readyForModeration($subject),
                policy: $author,
                action: fn (array $subject, array $payload) => app(SendListingToModeration::class)->openSubmission(subject: $subject, actorId: $this->actor($payload)),
            ),
            new NamedTransition(
                name: 'course.hide',
                from: ['published'],
                to: 'hidden',
                guard: fn (array $subject): bool => $guard()->hasOpenReport((string) $subject['id']),
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(RemoveListing::class)->notifyAuthor(subject: $subject, status: 'hidden'),
            ),
            new NamedTransition(
                name: 'course.unhide',
                from: ['hidden'],
                to: 'published',
                guard: fn (): bool => true,
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(RemoveListing::class)->notifyAuthor(subject: $subject, status: 'published'),
            ),
            new NamedTransition(
                name: 'course.withdraw',
                from: ['published'],
                to: 'withdrawn',
                guard: fn (): bool => true,
                policy: $author,
                action: fn (array $subject, array $payload): null => app(WithdrawListing::class)->recorded(subject: $subject),
            ),
            new NamedTransition(
                name: 'course.relist',
                from: ['withdrawn'],
                to: 'pending',
                guard: fn (array $subject): bool => $guard()->readyForModeration($subject),
                policy: $author,
                action: fn (array $subject, array $payload) => app(RelistListing::class)->openSubmission(subject: $subject, actorId: $this->actor($payload)),
            ),
            new NamedTransition(
                name: 'course.remove',
                from: ['published', 'hidden', 'withdrawn'],
                to: 'removed',
                guard: fn (array $subject): bool => $guard()->hasConfirmedViolation((string) $subject['id']),
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(RemoveListing::class)->notifyAuthor(subject: $subject, status: 'removed'),
            ),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function actor(array $payload): ?string
    {
        $actorId = $payload['_actor_id'] ?? null;

        return is_string($actorId) ? $actorId : null;
    }
}
