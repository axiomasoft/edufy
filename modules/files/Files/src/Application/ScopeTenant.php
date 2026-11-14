<?php

declare(strict_types=1);

namespace Files\Application;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

/** Enters the school scope carried by a wire envelope, or platform when the scope is not a school. */
final readonly class ScopeTenant
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    public function run(string $scopeType, ?string $scopeId, callable $operation): mixed
    {
        if ($scopeType === 'school' && is_string($scopeId) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $scopeId) === 1) {
            return $this->tenant->runFor(new TenantKey('school', $scopeId), $operation);
        }

        if ($scopeType === 'school') {
            throw new \InvalidArgumentException('School scope requires a valid UUID.');
        }

        return $this->tenant->runFor(TenantKey::platform(), operation: $operation);
    }
}
