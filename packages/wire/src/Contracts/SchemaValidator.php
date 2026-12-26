<?php

declare(strict_types=1);

namespace Edufy\Wire\Contracts;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;

/** JSON Schema 2020-12 validation against the owner contracts tree; reports JSON pointers + keywords only (never values). */
final class SchemaValidator
{
    public const string BASE = 'https://contracts.edufy.internal/';

    private Validator $validator;

    public function __construct(string $contractsDir)
    {
        $this->validator = new Validator;
        $this->validator->setMaxErrors(20);
        $this->validator->resolver()->registerPrefix(self::BASE, rtrim($contractsDir, '/').'/');
    }

    /** @return list<array{pointer: string, reason: string}> empty when valid */
    public function validate(mixed $data, string $schemaId): array
    {
        $result = $this->validator->validate(Helper::toJSON($data), $schemaId);
        if ($result->isValid()) {
            return [];
        }
        $out = [];
        $this->collect($result->error(), $out);

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /** @param list<array{pointer: string, reason: string}> $out */
    private function collect(?ValidationError $error, array &$out): void
    {
        if ($error === null) {
            return;
        }
        $subs = $error->subErrors();
        if ($subs === []) {
            $path = $error->data()->fullPath();
            $out[] = ['pointer' => '/'.implode('/', array_map(static fn ($p): string => str_replace(['~', '/'], ['~0', '~1'], (string) $p), $path)),
                'reason' => 'schema.'.preg_replace('/[^a-z0-9_]/', '_', strtolower($error->keyword()))];

            return;
        }
        foreach ($subs as $sub) {
            $this->collect($sub, $out);
        }
    }
}
