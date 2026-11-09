<?php

declare(strict_types=1);

namespace Edufy\Runtime\Logging;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Contracts\Container\Container;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/** Adds service, trace/correlation ids and the tenant scope to every record (ids are log fields only, never metric labels). */
final readonly class CorrelationProcessor implements ProcessorInterface
{
    public function __construct(private Container $container) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $correlation = $this->container->make(CorrelationContext::class);
        $extra = $record->extra + [
            'service' => $this->container->make(ServiceIdentity::class)->id,
            'trace_id' => $correlation->traceId(),
            'correlation_id' => $correlation->correlationId(),
            'tenant_scope' => $record->context['tenant_scope'] ?? $this->tenantScope(),
        ];

        return $record->with(extra: $extra);
    }

    private function tenantScope(): ?string
    {
        try {
            $key = $this->container->make(TenantContext::class)->key();

            return $key->type.($key->id === null ? '' : ':'.$key->id);
        } catch (Throwable) {
            return null;
        }
    }
}
