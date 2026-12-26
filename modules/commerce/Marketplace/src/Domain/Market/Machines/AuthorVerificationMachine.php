<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Machines;

use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Domain\Market\Actions\SubmitAuthorForVerification;
use Marketplace\Domain\Market\Actions\SuspendAuthor;
use Marketplace\Domain\Market\Actions\VerifyAuthor;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Policies\MarketPolicy;

final readonly class AuthorVerificationMachine
{
    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $author = fn (?string $actor, array $subject, array $payload): bool => app(MarketPolicy::class)->author(actorId: $actor, subject: MarketRow::of($subject));
        $moderator = fn (?string $actor, array $subject, array $payload): bool => app(MarketPolicy::class)->moderator(actorId: $actor, subject: MarketRow::of($subject));

        return [
            new NamedTransition(
                name: 'author.submit',
                from: ['draft'],
                to: 'pending_verification',
                guard: fn (array $subject): bool => $this->profileIsComplete(MarketRow::of($subject)),
                policy: $author,
                action: fn (array $subject, array $payload) => app(SubmitAuthorForVerification::class)->recorded(subject: MarketRow::of($subject)),
            ),
            new NamedTransition(
                name: 'author.verify',
                from: ['pending_verification'],
                to: 'verified',
                guard: fn (): bool => true,
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(VerifyAuthor::class)->recorded(subject: MarketRow::of($subject), actorId: $this->actor(MarketRow::of($payload))),
            ),
            new NamedTransition(
                name: 'author.suspend',
                from: ['verified'],
                to: 'suspended',
                guard: function (array $subject, array $payload): bool {
                    $reason = MarketRow::of($payload)['reason'] ?? null;

                    return is_string($reason) && $reason !== '';
                },
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(SuspendAuthor::class)->recorded(subject: MarketRow::of($subject), actorId: $this->actor(MarketRow::of($payload))),
            ),
            new NamedTransition(
                name: 'author.reinstate',
                from: ['suspended'],
                to: 'verified',
                guard: fn (): bool => true,
                policy: $moderator,
                action: fn (array $subject, array $payload) => app(VerifyAuthor::class)->recorded(subject: MarketRow::of($subject), actorId: $this->actor(MarketRow::of($payload))),
            ),
            new NamedTransition(
                name: 'author.archive',
                from: ['draft', 'pending_verification', 'verified', 'suspended'],
                to: 'archived',
                guard: fn (): bool => true,
                policy: fn (?string $actor, array $subject, array $payload): bool => $author($actor, $subject, $payload) || $moderator($actor, $subject, $payload),
                action: fn (array $subject, array $payload): null => null,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    private function profileIsComplete(array $subject): bool
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.machines.authorverificationmachine.profileIsComplete', 'commerce');
        $profile = MktAuthorProfile::query()->whereKey($subject['id'] ?? null)->first();
        if ($profile === null || trim($profile->display_name) === '') {
            return false;
        }
        $subjects = $profile->subjects;
        $verification = $profile->verification;

        return is_array($subjects) && $subjects !== [] && is_array($verification) && $verification !== [];
    }

    /** @param array<string, mixed> $payload */
    private function actor(array $payload): ?string
    {
        return MarketRow::string($payload['_actor_id'] ?? null);
    }
}
