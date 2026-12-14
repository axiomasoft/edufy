<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\TenantMapping;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use Edufy\Kernel\Tenancy\TenantContext;
use InvalidArgumentException;
use LogicException;

final class InvalidTenantScopeException extends InvalidArgumentException {}

final readonly class SchoolTranscriptTenantMapping implements TenantMapping
{
    public function __construct(private TenantContext $tenant) {}

    public function parseCanonical(string $rawTenant): string
    {
        if (preg_match('/\Aschool[:-]([0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12})\z/', $rawTenant, $parts) !== 1) {
            throw new InvalidTenantScopeException;
        }

        try {
            $scope = $this->tenant->key();
        } catch (LogicException $exception) {
            throw new InvalidTenantScopeException(previous: $exception);
        }

        $id = strtolower($parts[1]);
        if ($scope->type !== 'school' || $scope->id === null || strtolower($scope->id) !== $id) {
            throw new InvalidTenantScopeException;
        }

        return 'school:'.$id;
    }

    public function matches(?string $nativeTenant, ExecutionContext $context): bool
    {
        try {
            // Native envelopes are already keyed. Only the platform TenantId needs boundary decoding.
            return $nativeTenant !== null && $nativeTenant === $this->parseCanonical($nativeTenant)
                && $nativeTenant === $this->parseCanonical($context->session->tenant->value)
                && $nativeTenant === $this->parseCanonical($context->identity->tenant->value);
        } catch (InvalidTenantScopeException) {
            return false;
        }
    }
}
