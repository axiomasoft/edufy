<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Models\ErasureRequest;
use Platform\Domain\Models\LifecycleAcknowledgement;
use Throwable;

final class SubjectErasureAuthorizer
{
    public const array SCOPES = ['default', 'forum', 'all_spaces'];

    /** @return array<string, mixed> */
    public function authorize(string $requestId, string $subjectUserId, string $scope): array
    {
        $now = now()->toImmutable();
        $result = [
            'authorized' => false,
            'held' => false,
            'authorization_id' => null,
            'request_id' => $requestId,
            'subject_user_id' => $subjectUserId,
            'scope' => $scope,
            'expires_at' => $now->toIso8601ZuluString(),
            'holds' => [],
            'denial_reason' => 'subject_erasure_denied',
        ];

        $request = ErasureRequest::query()->whereKey($requestId)
            ->where('subject_user_id', $subjectUserId)
            ->where('purpose', 'erasure')
            ->whereNull('school_id')
            ->first();

        if ($request === null || ($request->scope['type'] ?? null) !== 'platform' || ($request->scope['id'] ?? null) !== null
            || ! in_array('community', $request->required_owners ?? [], true)
            || ! in_array($request->status, [ErasureStatus::InProgress, ErasureStatus::Pending, ErasureStatus::Blocked], true)) {
            return $result;
        }

        // Existing platform-wide lifecycle orders cover both host spaces.
        $orderScope = array_key_exists('chatom_scope', $request->scope) ? $request->scope['chatom_scope'] : 'all_spaces';
        if ($scope !== $orderScope) {
            return [...$result, 'denial_reason' => 'subject_erasure_scope_mismatch'];
        }

        $result['expires_at'] = $request->sla_due_at->toIso8601ZuluString();
        if ($request->sla_due_at->lessThanOrEqualTo($now)) {
            return [...$result, 'denial_reason' => 'subject_erasure_expired'];
        }

        $holds = $this->activeHolds(array_key_exists('holds', $request->scope) ? $request->scope['holds'] : [], $now);
        if ($holds === null) {
            return [...$result, 'denial_reason' => 'subject_erasure_hold_state_invalid'];
        }

        $heldAcknowledgement = LifecycleAcknowledgement::query()->where('request_id', $requestId)
            ->where('version', $request->version)->where('disposition', 'held')->exists();
        $held = $heldAcknowledgement || $holds !== [];
        if (! $held && $request->status === ErasureStatus::Blocked) {
            return $result;
        }

        return [...$result, 'authorized' => true, 'authorization_id' => $request->id,
            'held' => $held, 'holds' => $holds, 'denial_reason' => $held ? 'legal_hold_active' : null];
    }

    /** @return list<array{hold_id: string, reason: string, space_id?: string|null, expires_at?: string|null}>|null */
    private function activeHolds(mixed $stored, CarbonImmutable $now): ?array
    {
        if (! is_array($stored) || ! array_is_list($stored)) {
            return null;
        }

        $active = [];
        foreach ($stored as $hold) {
            if (! is_array($hold) || ! is_string($hold['hold_id'] ?? null) || ! Str::isUuid($hold['hold_id'])
                || ! is_string($hold['reason'] ?? null) || $hold['reason'] === '') {
                return null;
            }

            $space = $hold['space_id'] ?? null;
            $expiresAt = $hold['expires_at'] ?? null;
            if ($space !== null && (! is_string($space) || $space === '')) {
                return null;
            }
            if ($expiresAt !== null) {
                if (! is_string($expiresAt) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $expiresAt) !== 1) {
                    return null;
                }
                $date = date_parse($expiresAt);
                if ($date['error_count'] !== 0 || $date['warning_count'] !== 0) {
                    return null;
                }
                try {
                    $expiry = CarbonImmutable::parse($expiresAt);
                } catch (Throwable) {
                    return null;
                }
                if ($expiry->lessThanOrEqualTo($now)) {
                    continue;
                }
                $expiresAt = $expiry->toIso8601ZuluString();
            }
            $active[] = ['hold_id' => $hold['hold_id'], 'reason' => $hold['reason'], 'space_id' => $space, 'expires_at' => $expiresAt];
        }

        return $active;
    }
}
