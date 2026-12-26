<?php

declare(strict_types=1);

namespace Edufy\Kernel\Problem;

final readonly class FieldViolation
{
    public function __construct(
        public string $pointer,
        public string $reason,
        public ?string $code = null,
    ) {}

    /** @return array{pointer: string, reason: string, code?: string} */
    public function toArray(): array
    {
        $out = [
            'pointer' => $this->pointer,
            'reason' => $this->reason,
        ];
        if ($this->code !== null) {
            $out['code'] = $this->code;
        }

        return $out;
    }
}
