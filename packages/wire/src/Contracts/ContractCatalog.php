<?php

declare(strict_types=1);

namespace Edufy\Wire\Contracts;

use InvalidArgumentException;

/** Reads owner operations (contracts/<owner>/http/v1/operations.json). Lookup is by declared id/path only: no RPC by class or method. */
final class ContractCatalog
{
    /** @var array<string, array<string, Operation>> owner => id => op */
    private array $owners = [];

    private ?SchemaValidator $validator = null;

    public function __construct(public readonly string $contractsDir, public readonly string $version = 'v1')
    {
        if (! is_dir($contractsDir.'/_shared')) {
            throw new InvalidArgumentException('contracts directory without _shared/: '.$contractsDir);
        }
    }

    public function validator(): SchemaValidator
    {
        return $this->validator ??= new SchemaValidator($this->contractsDir);
    }

    /** @return list<string> */
    public function owners(): array
    {
        $out = [];
        foreach (glob($this->contractsDir.'/*/http/'.$this->version.'/operations.json') ?: [] as $file) {
            $out[] = basename(dirname($file, 3));
        }
        sort($out);

        return $out;
    }

    /** @return array<string, Operation> */
    public function operations(string $owner): array
    {
        if (isset($this->owners[$owner])) {
            return $this->owners[$owner];
        }
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $owner) !== 1) {
            throw new InvalidArgumentException('invalid owner name');
        }
        $file = "{$this->contractsDir}/{$owner}/http/{$this->version}/operations.json";
        if (! is_file($file)) {
            throw new InvalidArgumentException("owner {$owner} has no {$this->version} contract");
        }
        $raw = (string) file_get_contents($file);
        $doc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $objects = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (! is_array($doc) || ($doc['owner'] ?? null) !== $owner || ! is_array($doc['operations'] ?? null)) {
            throw new InvalidArgumentException("malformed operations.json of {$owner}");
        }
        $base = SchemaValidator::BASE."{$owner}/http/{$this->version}/";
        $ops = [];
        foreach ($doc['operations'] as $i => $o) {
            $success = array_values(array_filter(array_keys($o['responses']), static fn ($k): bool => ctype_digit((string) $k)));
            if (count($success) !== 1 || ! str_starts_with((string) $o['id'], $owner.'.')) {
                throw new InvalidArgumentException("operation {$o['id']} of {$owner}: exactly one success status and an owner-prefixed id are required");
            }
            $ops[$o['id']] = new Operation(
                id: $o['id'], owner: $owner, version: $this->version, method: $o['method'], path: $o['path'], kind: $o['kind'],
                timeoutClass: $o['timeout_class'], retentionDays: (int) $o['idempotency_retention_days'],
                requestSchemaId: $base.$o['request'], responseSchemaId: $base.$o['responses'][$success[0]],
                successStatus: (int) $success[0], implementedIn: (string) $o['implemented_in'], examples: (array) ($objects->operations[$i]->examples ?? new \stdClass),
            );
        }

        return $this->owners[$owner] = $ops;
    }

    public function operation(string $id): Operation
    {
        $owner = explode('.', $id, 2)[0];
        $op = $this->operations($owner)[$id] ?? null;
        if ($op === null) {
            throw new InvalidArgumentException("unknown operation {$id}");
        }

        return $op;
    }

    public function byPath(string $owner, string $path): ?Operation
    {
        foreach ($this->operations($owner) as $op) {
            if ($op->path === $path) {
                return $op;
            }
        }

        return null;
    }
}
