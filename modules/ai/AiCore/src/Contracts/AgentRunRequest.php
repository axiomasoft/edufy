<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class AgentRunRequest
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public string $agentCode,
        public string $schoolId,
        public array $input,
        public ?string $subjectType = null,
        public ?string $subjectId = null,
        public ?string $studentId = null,
        public ?string $initiatedBy = null,
        public ?string $creditAccountId = null,
        public ?string $externalSessionId = null,
        public ?string $estimate = null,
        public ?string $operationId = null,
    ) {}

    /** Identity of the immutable admission body; tracing and the operation key itself are excluded. */
    public function requestHash(): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value);
                }

                return array_map($canonical, $value);
            }
            if (is_object($value) || is_resource($value)) {
                throw new \InvalidArgumentException('A durable run request must contain JSON values.');
            }

            return $value;
        };
        $body = get_object_vars($this);
        unset($body['operationId']);

        return hash('sha256', json_encode($canonical($body), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}
