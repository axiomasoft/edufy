<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Documents\Exceptions\NodePayloadException;
use InvalidArgumentException;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Support\HeldMessageIdentity as DomainHeldMessageIdentity;

/** Stable source identity is separate from the immutable proposal fingerprint. */
final class HeldMessageIdentity
{
    /** @param array<array-key, mixed> $attachments */
    public static function request(?string $school, string $channel, string $sender, ?string $client, string $body, array $attachments = []): string
    {
        try {
            return DomainHeldMessageIdentity::request(school: $school, channel: $channel, sender: $sender, client: $client, body: $body, attachments: $attachments);
        } catch (InvalidArgumentException $error) {
            throw new NodePayloadException($error->getMessage());
        }
    }

    public static function key(?string $school, string $channel, string $sender, ?string $client, string $request): string
    {
        return DomainHeldMessageIdentity::key(school: $school, channel: $channel, sender: $sender, client: $client, request: $request);
    }

    /** @param array<array-key, mixed> $attachments */
    public static function fingerprint(string $key, string $body, array $attachments = []): string
    {
        try {
            return DomainHeldMessageIdentity::fingerprint(key: $key, body: $body, attachments: $attachments);
        } catch (InvalidArgumentException $error) {
            throw new NodePayloadException($error->getMessage());
        }
    }

    public static function assertBound(HeldMessage $held): void
    {
        DomainHeldMessageIdentity::assertBound($held);
    }
}
