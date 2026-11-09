<?php

declare(strict_types=1);

namespace Edufy\Wire\Contracts;

/** One owner operation from contracts/<owner>/http/v1/operations.json. */
final readonly class Operation
{
    /** @param array{request?: \stdClass, response?: \stdClass} $examples JSON objects (empty objects stay objects) */
    public function __construct(
        public string $id,
        public string $owner,
        public string $version,
        public string $method,
        public string $path,
        public string $kind,
        public string $timeoutClass,
        public int $retentionDays,
        public string $requestSchemaId,
        public string $responseSchemaId,
        public int $successStatus,
        public string $implementedIn,
        public array $examples,
    ) {}

    public function isCommand(): bool
    {
        return $this->kind === 'command';
    }
}
