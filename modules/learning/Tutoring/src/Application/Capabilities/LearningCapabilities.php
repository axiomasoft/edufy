<?php

declare(strict_types=1);

namespace Tutoring\Application\Capabilities;

/**
 * C3.2: honest capability list of the learning skeleton (structure_ready, behavior_status=skeleton_not_implemented).
 * Only discovery itself is available; every product operation answers not_implemented until its use case exists.
 */
final class LearningCapabilities
{
    public const string BEHAVIOR_STATUS = 'skeleton_not_implemented';

    /** @var list<string> */
    public const array NOT_IMPLEMENTED = [
        'learning.courses.read',
        'learning.courses.publish',
        'learning.tutoring_sessions.start',
        'learning.tutoring_sessions.close',
    ];

    /** @return list<array{operation: string, status: 'available'|'not_implemented'}> */
    public function all(): array
    {
        $list = [['operation' => 'learning.capabilities.discover', 'status' => 'available']];
        foreach (self::NOT_IMPLEMENTED as $operation) {
            $list[] = ['operation' => $operation, 'status' => 'not_implemented'];
        }

        return $list;
    }
}
