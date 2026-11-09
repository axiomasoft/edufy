<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Ai;

interface TranscriptAuthority
{
    /**
     * Current owner facts, never a reusable grant.
     *
     * @return array{version: 1, tenant: string, channel_ref: string, subject_ref: string, assistant_ref: string,
     *     session_ref: string, policy_revision: string, authorization_ref: string, consent_ref: string,
     *     disclosure_required: true, disclosure_policy_ref: string}
     */
    public function current(string $channel, string $account, string $purpose, ?string $credential = null): array;
}
