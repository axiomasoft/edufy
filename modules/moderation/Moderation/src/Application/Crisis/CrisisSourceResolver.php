<?php

declare(strict_types=1);

namespace Moderation\Application\Crisis;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Moderation\Application\Ports\Ai\CrisisSourceType;

final readonly class CrisisSourceResolver
{
    /** @param array<string, mixed> $request */
    public function resolve(array $request): CrisisSourceType
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.crisis.crisissourceresolver.resolve', 'moderation');
        $explicit = $request['source_type'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            return CrisisSourceType::from($explicit);
        }

        if (($request['held'] ?? false) === true) {
            return CrisisSourceType::MsgHeldMessage;
        }

        $subjectType = $request['subject_type'] ?? null;
        if ($subjectType === 'soc_posts') {
            return CrisisSourceType::SockitPost;
        }
        if ($subjectType === 'msg_held_messages') {
            return CrisisSourceType::MsgHeldMessage;
        }

        $surface = is_string($request['surface'] ?? null) ? $request['surface'] : '';
        if (in_array($surface, ['class_community', 'school_community', 'club', 'subject', 'school_public', 'platform_announcements'], true)) {
            return CrisisSourceType::SockitPost;
        }

        return CrisisSourceType::ChatomMessage;
    }

    /** @param array<string, mixed> $request */
    public function resolveRef(array $request): ?string
    {
        foreach (['content_ref', 'source_ref', 'request_id'] as $key) {
            $value = $request[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return mb_substr($value, 0, 40);
            }
        }

        return null;
    }
}
