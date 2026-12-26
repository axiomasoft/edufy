<?php

declare(strict_types=1);

namespace Edufy\Sdk\Operations;

final readonly class OperationDescriptor
{
    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $allowedCallers
     */
    public function __construct(
        public string $id,
        public string $service,
        public string $module,
        public string $handlerClass,
        public string $version = 'v1',
        public bool $mutation = false,
        public bool $transactional = true,
        public int $defaultTimeoutMs = 5000,
        public array $permissions = [],
        public ?string $entitlementSlot = null,
        public ?string $restMethod = null,
        public ?string $restPath = null,
        public ?string $wirePath = null,
        public array $allowedCallers = [],
        public ?string $mcpToolName = null,
        public string $summary = '',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'service' => $this->service,
            'module' => $this->module,
            'handler_class' => $this->handlerClass,
            'version' => $this->version,
            'mutation' => $this->mutation,
            'transactional' => $this->transactional,
            'default_timeout_ms' => $this->defaultTimeoutMs,
            'permissions' => $this->permissions,
            'entitlement_slot' => $this->entitlementSlot,
            'rest_method' => $this->restMethod,
            'rest_path' => $this->restPath,
            'wire_path' => $this->wirePath,
            'allowed_callers' => $this->allowedCallers,
            'mcp_tool_name' => $this->mcpToolName,
            'summary' => $this->summary,
        ];
    }
}
