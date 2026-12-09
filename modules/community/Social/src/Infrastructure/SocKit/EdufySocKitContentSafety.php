<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Posts\Contracts\ContentSafety;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Data\SafetyVerdict;
use SocKit\Posts\Enums\SafetyDecision;

final readonly class EdufySocKitContentSafety implements ContentSafety
{
    public function __construct(private WireClient $moderation) {}

    public function assess(OperationHandle $handle, PostCommand $post): SafetyVerdict
    {
        SocKitWireBoundary::outsideTransaction();
        $school = $handle->surface->host->value;
        $surface = EdufySurfaceKindMap::privacyFloorKey($handle->surface->kind);
        if ($surface === null || ! $post->surface->equals($handle->surface) || ! Str::isUuid($school)
            || $handle->surface->host->type !== 'school' || $school !== $handle->actor->installation->id) {
            return new SafetyVerdict(SafetyDecision::Unknown, 'moderation.invalid_scope');
        }
        $digest = hash('sha256', $post->body);
        $proposal = hash('sha256', json_encode([$post->surface->toWire(), $handle->actor->actor?->toWire(),
            $post->resource?->id, $digest, $post->format, $post->audience?->toWire(),
            array_map(static fn ($ref) => $ref->toWire(), $post->media)], JSON_THROW_ON_ERROR));
        $reply = $this->moderation->call('moderation.prescreen.request', [
            'owner' => 'community', 'object_type' => 'social_post', 'object_id' => $proposal,
            'object_revision' => 1, 'content_hash' => $digest, 'snapshot' => ['body' => $post->body],
            'age_band' => $handle->actor->isMinorForPolicy() ? 'unknown' : 'adult',
            'minor_surface' => $handle->actor->isMinorForPolicy(), 'school_id' => $school, 'surface' => $surface,
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'moderation', 'id' => $school, 'purpose' => 'prescreen.request',
        ]));
        $view = $reply->data['result'] ?? [];
        $verdict = $view['verdict'] ?? null;
        $valid = $reply->ok() && ! $reply->pending() && ($view['current'] ?? null) === true
            && ($view['status'] ?? null) === 'active' && ($view['object_revision'] ?? null) === 1
            && is_int($view['policy_version'] ?? null) && $view['policy_version'] > 0
            && ($view['complete'] ?? null) === ($verdict !== 'held');
        $decision = match ($valid ? $verdict : null) {
            'allowed' => ($view['content_out'] ?? $post->body) === $post->body ? SafetyDecision::Allow : SafetyDecision::Hold,
            'held' => SafetyDecision::Hold,
            'rejected' => SafetyDecision::Reject,
            default => SafetyDecision::Unknown,
        };

        return new SafetyVerdict($decision, 'moderation.'.$decision->value);
    }
}
