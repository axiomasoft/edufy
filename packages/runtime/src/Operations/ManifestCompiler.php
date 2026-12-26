<?php

declare(strict_types=1);

namespace Edufy\Runtime\Operations;

use Edufy\Kernel\Json\JcsDigest;
use Edufy\Sdk\Attributes\ExposeMcp;
use Edufy\Sdk\Attributes\ExposeRest;
use Edufy\Sdk\Attributes\ExposeWire;
use Edufy\Sdk\Attributes\Operation;
use Edufy\Sdk\Attributes\RequiresEntitlement;
use Edufy\Sdk\Attributes\RequiresPermission;
use Edufy\Sdk\ModuleManifest;
use Edufy\Sdk\Operations\OperationDescriptor;
use ReflectionClass;

/**
 * Deterministic AOT compiler turning `ModuleManifest` + PHP 8.6 attributes into canonical metadata.
 * Zero timestamps, zero randomness — identical input always yields identical SHA-256 digest.
 */
final class ManifestCompiler
{
    /**
     * @param  list<ModuleManifest>  $manifests
     * @return array{schema_version: int, manifest_hash: string, modules: list<array<string, mixed>>, operations: list<array<string, mixed>>}
     */
    #[\NoDiscard]
    public function compile(array $manifests): array
    {
        $modules = [];
        $operations = [];

        foreach ($manifests as $manifest) {
            $modules[] = [
                'slug' => $manifest->moduleSlug(),
                'service' => $manifest->serviceId(),
                'package' => $manifest->composerPackage(),
                'owned_schemas' => $manifest->ownedSchemas(),
                'service_provider' => $manifest->serviceProviderClass(),
                'operation_count' => count($manifest->operationClasses()),
                'consumer_count' => count($manifest->eventConsumers()),
            ];

            foreach ($manifest->operationClasses() as $class) {
                $desc = $this->reflectOperation($manifest, $class);
                if ($desc !== null) {
                    $operations[] = $desc->toArray();
                }
            }
        }

        usort($modules, static fn (array $a, array $b): int => $a['slug'] <=> $b['slug']);
        usort($operations, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $body = [
            'schema_version' => 1,
            'modules' => $modules,
            'operations' => $operations,
        ];

        return [
            'schema_version' => 1,
            'manifest_hash' => JcsDigest::hashValue($body),
            'modules' => $modules,
            'operations' => $operations,
        ];
    }

    /** @param class-string $class */
    private function reflectOperation(ModuleManifest $manifest, string $class): ?OperationDescriptor
    {
        $rc = new ReflectionClass($class);
        $opAttrs = $rc->getAttributes(Operation::class);
        if ($opAttrs === []) {
            return null;
        }
        $op = $opAttrs[0]->newInstance();
        $rest = ($rc->getAttributes(ExposeRest::class)[0] ?? null)?->newInstance();
        $wire = ($rc->getAttributes(ExposeWire::class)[0] ?? null)?->newInstance();
        $mcp = ($rc->getAttributes(ExposeMcp::class)[0] ?? null)?->newInstance();
        $entitlement = ($rc->getAttributes(RequiresEntitlement::class)[0] ?? null)?->newInstance();
        $permissions = array_map(
            static fn (\ReflectionAttribute $a): string => $a->newInstance()->permission,
            $rc->getAttributes(RequiresPermission::class),
        );
        sort($permissions, SORT_STRING);

        return new OperationDescriptor(
            id: $op->id,
            service: $manifest->serviceId(),
            module: $manifest->moduleSlug(),
            handlerClass: $class,
            version: $op->version,
            mutation: $op->mutation,
            transactional: $op->transactional,
            defaultTimeoutMs: $op->defaultTimeoutMs,
            permissions: $permissions,
            entitlementSlot: $entitlement?->slot,
            restMethod: $rest?->method->value,
            restPath: $rest?->path,
            wirePath: $wire?->path,
            allowedCallers: $wire !== null ? $wire->allowedCallers : [],
            mcpToolName: $mcp?->name,
            summary: $op->summary,
        );
    }
}
