<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Schema;

use Government\Domain\Reporting\ContingentFormRevision;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;

final readonly class PayloadSchemaValidator
{
    public function __construct(
        private Validator $validator,
        private ?string $schemaJsonOverride = null,
    ) {}

    public static function fromSchemaJson(string $schemaJson, Validator $validator): self
    {
        return new self(validator: $validator, schemaJsonOverride: $schemaJson);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function assertValid(array $payload): array
    {
        $schema = $this->loadSchema();
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | ($payload === [] ? JSON_FORCE_OBJECT : 0));
        $data = json_decode($encoded, flags: JSON_THROW_ON_ERROR);

        if (! $this->validator->validate(data: $data, schema: $schema)->isValid()) {
            throw new InvalidArgumentException('Payload failed contingent OO-1 json-schema validation.');
        }

        return $payload;
    }

    public function schemaVersion(): string
    {
        return ContingentFormRevision::PAYLOAD_SCHEMA_VERSION;
    }

    private function loadSchema(): \stdClass
    {
        if ($this->schemaJsonOverride !== null) {
            $schema = json_decode($this->schemaJsonOverride, flags: JSON_THROW_ON_ERROR);
            if (! $schema instanceof \stdClass) {
                throw new \RuntimeException('Contingent payload schema must decode to an object.');
            }

            return $schema;
        }

        $path = dirname(__DIR__).'/Schema/contingent_payload.schema.json';
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Missing contingent payload schema artifact.');
        }

        $schema = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        if (! $schema instanceof \stdClass) {
            throw new \RuntimeException('Contingent payload schema must decode to an object.');
        }

        return $schema;
    }
}
