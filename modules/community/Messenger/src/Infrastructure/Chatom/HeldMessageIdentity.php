<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Illuminate\Auth\Access\AuthorizationException;
use Messenger\Domain\Models\HeldMessage;

/** Stable source identity is separate from the immutable proposal fingerprint. */
final class HeldMessageIdentity
{
    /** @param array<array-key, mixed> $attachments */
    public static function request(?string $school, string $channel, string $sender, ?string $client, string $body, array $attachments = []): string
    {
        $identity = [$school, $channel, $sender, $client, hash('sha256', $body)];

        if ($attachments !== []) {
            $identity[] = FileReferenceDocument::normalize($attachments);
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    public static function key(?string $school, string $channel, string $sender, ?string $client, string $request): string
    {
        return hash('sha256', json_encode(['messenger.held.v1', $school, $channel, $sender, $client ?? $request], JSON_THROW_ON_ERROR));
    }

    /** @param array<array-key, mixed> $attachments */
    public static function fingerprint(string $key, string $body, array $attachments = []): string
    {
        $identity = [$key, $body];

        if ($attachments !== []) {
            $identity[] = FileReferenceDocument::normalize($attachments);
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    public static function assertBound(HeldMessage $held): void
    {
        if ($held->source_key === null || $held->source_hash === null || $held->prescreen_id === null
            || $held->prescreen_request_id === null || $held->client_message_id === null
            || ! hash_equals($held->source_hash, self::fingerprint($held->source_key, $held->body ?? '', $held->attachments ?? []))) {
            throw new AuthorizationException('MESSENGER_HELD_RECONCILIATION_REQUIRED');
        }
    }
}
