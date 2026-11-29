<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Contracts\AccountReader;
use Identity\Contracts\PlatformAdministratorDirectory;
use Identity\Contracts\PlatformModerationReader;
use Identity\Contracts\PrivacyReviewAuthority;
use Identity\Contracts\SchoolCreationAuthorizer;
use Identity\Domain\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Owner handlers for identity.global_grants.*: platform-level grants only (ministry grants stay in Government).
 * A deny is an answer (allowed=false); a failing grant source is a wire error so the consumer fails closed —
 * never allowed=false with basis "error". The answer carries a decision_version, not a lasting permission.
 */
final readonly class GlobalGrantsHandlers
{
    public const string PLATFORM_ADMINISTER = 'platform.administer';

    public const string PRIVACY_REVIEW = 'privacy_review.authorize';

    public const string CLUB_VETTING_REVIEW = 'club_vetting.review';

    public const string SCHOOL_CREATE = 'school.create';

    public const int MAX_LIMIT = 500;

    public function __construct(
        private IdentityReadScope $scope,
        private AccountReader $accounts,
        private PlatformAdministratorDirectory $administrators,
        private PlatformModerationReader $moderation,
    ) {}

    /** PrivacyReviewAuthority and SchoolCreationAuthorizer are resolved lazily: their bindings require capabilities. */
    public function evaluate(OperationRequest $request): HandlerResult
    {
        $actor = self::uuid($request->payload['actor_id'] ?? null, '/payload/actor_id');
        $permission = self::permission($request->payload['permission'] ?? null);
        $context = $request->payload['context'] ?? null;
        $context = is_array($context) ? $context : [];

        return $this->scope->run($request, fn (): array => $this->guarded(function () use ($actor, $permission, $context): array {
            [$allowed, $basis] = match ($permission) {
                self::PLATFORM_ADMINISTER => $this->accounts->isPlatformAdministrator($actor) ? [true, 'platform_admin'] : [false, null],
                self::CLUB_VETTING_REVIEW => $this->moderation->canReviewClubVetting($actor) ? [true, 'platform_moderator'] : [false, null],
                self::PRIVACY_REVIEW => $this->denyAsAnswer(fn (): string => app(PrivacyReviewAuthority::class)->authorize($actor, ($context['platform_only'] ?? false) === true)),
                self::SCHOOL_CREATE => $this->denyAsAnswer(function () use ($actor, $context): string {
                    $country = self::uuid($context['country_id'] ?? null, '/payload/context/country_id');
                    $user = User::query()->find($actor);
                    if ($user === null) {
                        throw new AuthorizationException('Unknown school creator.');
                    }
                    app(AuthorizationEngine::class)->withinContext($user, 'admin', 'country', $country,
                        fn () => app(SchoolCreationAuthorizer::class)->assertAllowed($actor, $country));

                    return 'school_creator';
                }),
            };

            return ['allowed' => $allowed, 'basis' => $allowed ? $basis : null, 'decision_version' => self::decisionVersion($actor)];
        }));
    }

    public function holders(OperationRequest $request): HandlerResult
    {
        $permission = self::permission($request->payload['permission'] ?? null);
        $after = ($request->payload['after_id'] ?? null) === null ? null : self::uuid($request->payload['after_id'], '/payload/after_id');
        $limit = $request->payload['limit'] ?? null;
        if (! is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/limit', 'reason' => 'identity.limit_1_500']]);
        }

        return $this->scope->run($request, fn (): array => $this->guarded(function () use ($permission, $after, $limit): array {
            $ids = match ($permission) {
                self::PLATFORM_ADMINISTER => $this->administrators->administratorIds(),
                self::CLUB_VETTING_REVIEW => $this->moderation->actorIdsForClubVetting(),
                default => throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/permission', 'reason' => 'identity.permission_has_no_holders']]),
            };
            $ids = array_values(array_unique(array_map(strval(...), $ids)));
            sort($ids, SORT_STRING);
            if ($after !== null) {
                $ids = array_values(array_filter($ids, static fn (string $id): bool => strcmp($id, $after) > 0));
            }
            $page = array_slice($ids, 0, $limit);

            return ['actor_ids' => $page, 'next_after_id' => count($ids) > $limit ? $page[$limit - 1] : null];
        }));
    }

    /**
     * @param  callable(): string  $decide
     * @return array{0: bool, 1: string|null}
     */
    private function denyAsAnswer(callable $decide): array
    {
        try {
            return [true, $decide()];
        } catch (AuthorizationException) {
            return [false, null];
        }
    }

    /**
     * @param  callable(): array<string, mixed>  $read
     * @return array<string, mixed>
     */
    private function guarded(callable $read): array
    {
        try {
            return $read();
        } catch (WireException $error) {
            throw $error;
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable);
        }
    }

    /** Changes whenever the actor's principal changes (merge, block, admin flag, credentials). */
    private static function decisionVersion(string $actor): string
    {
        $revision = User::withTrashed()->whereKey($actor)->value('principal_revision');

        return 'p'.(is_int($revision) ? $revision : 0);
    }

    private static function permission(mixed $permission): string
    {
        $known = [self::PLATFORM_ADMINISTER, self::PRIVACY_REVIEW, self::CLUB_VETTING_REVIEW, self::SCHOOL_CREATE];
        if (! is_string($permission) || ! in_array($permission, $known, true)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/permission', 'reason' => 'identity.permission_unknown']]);
        }

        return $permission;
    }

    private static function uuid(mixed $id, string $pointer): string
    {
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => $pointer, 'reason' => 'identity.uuid_required']]);
        }

        return $id;
    }
}
