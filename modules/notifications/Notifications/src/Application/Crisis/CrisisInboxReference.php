<?php

declare(strict_types=1);

namespace Notifications\Application\Crisis;

use Illuminate\Support\Str;
use LogicException;

/** Scoped opaque operation reference, 110 bytes within the existing carrier's 120-byte key. */
final readonly class CrisisInboxReference
{
    public function __construct(public string $schoolId, public string $studentId, public string $crisisId)
    {
        foreach ([$schoolId, $studentId, $crisisId] as $id) {
            if (! Str::isUuid($id)) {
                throw new LogicException('Invalid crisis inbox reference.');
            }
        }
    }

    public function key(): string
    {
        return implode(':', [$this->schoolId, $this->studentId, $this->crisisId]);
    }

    public static function fromKey(string $key): self
    {
        $parts = explode(':', $key);
        if (count($parts) !== 3) {
            throw new LogicException('Missing crisis inbox scope.');
        }

        return new self(schoolId: $parts[0], studentId: $parts[1], crisisId: $parts[2]);
    }
}
