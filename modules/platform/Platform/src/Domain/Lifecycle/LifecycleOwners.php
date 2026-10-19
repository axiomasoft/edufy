<?php

declare(strict_types=1);

namespace Platform\Domain\Lifecycle;

/** Owners pinned on a lifecycle request. Platform's own audit contour is recorded separately. */
final class LifecycleOwners
{
    /** @var list<string> */
    public const PINNED = [
        'identity',
        'files',
        'notifications',
        'school',
        'academy',
        'government',
        'community',
        'commerce',
        'ai',
        'public',
        'moderation',
    ];

    public const LOCAL = 'platform';

    /** @var list<string> */
    public const DISPOSITIONS = ['deleted', 'retained', 'held', 'blocked', 'uncertain'];

    /** @var list<string> */
    public const TERMINAL = ['deleted', 'retained'];

    /** @return list<string> */
    public static function commanded(): array
    {
        return [...self::PINNED, self::LOCAL];
    }
}
