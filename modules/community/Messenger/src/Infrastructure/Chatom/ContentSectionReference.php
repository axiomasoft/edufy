<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Private reference identity only. These selectors never grant Content access. */
final readonly class ContentSectionReference
{
    public function __construct(public string $entry, public string $learner, public string $class, public int $section)
    {
        foreach ([$entry, $learner, $class] as $id) {
            if (! Str::isUuid($id) || strtolower($id) !== $id) {
                throw new InvalidArgumentException('Canonical Content section identity required.');
            }
        }

        if ($section < 0 || $section > 255) {
            throw new InvalidArgumentException('Bounded Content section required.');
        }
    }

    public function id(): string
    {
        return 'kb:'.$this->entry.':'.$this->learner.':'.$this->class.':'.$this->section;
    }

    public static function parse(string $id): self
    {
        $parts = explode(':', $id);

        if (count($parts) !== 5 || $parts[0] !== 'kb' || ! ctype_digit($parts[4])
            || (string) (int) $parts[4] !== $parts[4]) {
            throw new InvalidArgumentException('Invalid Content section identity.');
        }

        return new self($parts[1], $parts[2], $parts[3], (int) $parts[4]);
    }
}
