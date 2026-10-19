<?php

declare(strict_types=1);

namespace Edufy\Kernel\StateMachine;

use Closure;
use InvalidArgumentException;

/** Snapshot-only adapter. With changes, the engine persists; without changes, the owner Action persists and the engine verifies. */
final readonly class NamedStateCarrier
{
    /**
     * @param  list<string>  $fields
     * @param  Closure(array<string, mixed>): string  $read
     * @param  Closure(string, array<string, mixed>): array<string, mixed>|null  $changes
     * @param  Closure(mixed, array<string, mixed>, string): bool|null  $verify
     * @param  Closure(mixed, string): string|null  $successorId
     */
    public function __construct(public array $fields, public Closure $read, public ?Closure $changes = null, public ?Closure $verify = null, public ?Closure $successorId = null)
    {
        if ($fields === [] || count(array_unique($fields)) !== count($fields)) {
            throw new InvalidArgumentException('State carrier requires unique persisted fields.');
        }
        foreach ($fields as $field) {
            if (! preg_match('/^[a-z][a-z0-9_]*$/D', $field)) {
                throw new InvalidArgumentException('Invalid state field.');
            }
        }
    }
}
