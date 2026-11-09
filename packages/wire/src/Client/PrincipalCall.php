<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;

/** One exchange or validate call. A failure is deny or unavailable. Nothing here is cached. */
final readonly class PrincipalCall
{
    /** @param array<string, mixed>|null $facts */
    private function __construct(
        public bool $allowed,
        public bool $unreachable,
        public ?array $facts,
        public ?ErrorCode $error,
        public Outcome $outcome,
    ) {}

    public static function from(WireResult $result): self
    {
        if ($result->ok()) {
            $data = is_array($result->data) ? ($result->data['result'] ?? null) : null;

            return new self(true, false, is_array($data) ? $data : null, null, $result->outcome);
        }
        $unreachable = $result->error === ErrorCode::Unavailable || $result->error === ErrorCode::Timeout || $result->outcome === Outcome::Unknown;

        return new self(false, $unreachable, null, $result->error, $result->outcome);
    }

    public function denied(): bool
    {
        return ! $this->allowed;
    }
}
