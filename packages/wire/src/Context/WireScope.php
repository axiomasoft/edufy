<?php

declare(strict_types=1);

namespace Edufy\Wire\Context;

use InvalidArgumentException;

/**
 * Typed scope object matching contracts/_shared/scope.schema.json.
 */
final readonly class WireScope
{
    public function __construct(
        public string $type,
        public string $owner,
        public ?string $id,
        public string $purpose,
    ) {
        if ($type === '' || $owner === '' || $purpose === '') {
            throw new InvalidArgumentException('WireScope type, owner and purpose must be non-empty strings.');
        }
    }

    /**
     * @param  array{type: string, owner: string, id: ?string, purpose: string}  $scope
     */
    #[\NoDiscard]
    public static function fromArray(array $scope): self
    {
        return new self(
            type: $scope['type'],
            owner: $scope['owner'],
            id: $scope['id'],
            purpose: $scope['purpose'],
        );
    }

    /**
     * @return array{type: string, owner: string, id: ?string, purpose: string}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'owner' => $this->owner,
            'id' => $this->id,
            'purpose' => $this->purpose,
        ];
    }
}
