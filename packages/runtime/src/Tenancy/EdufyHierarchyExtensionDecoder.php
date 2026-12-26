<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tenancy;

use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\Purpose;
use Tenant\Exceptions\TenantFailure;

final class EdufyHierarchyExtensionDecoder implements ExtensionDecoder
{
    /** @return array<string, mixed> */
    private static function bindings(): array
    {
        /** @var array<string, mixed> $config */
        static $config = null;
        if ($config === null) {
            $loaded = require dirname(__DIR__, 2).'/config/runtime-tenancy.php';
            $config = is_array($loaded) ? $loaded : [];
        }

        return $config;
    }

    public static function type(): string
    {
        return (string) (self::bindings()['extension_type'] ?? '');
    }

    /** @return array<string, string> */
    private static function wireKeys(): array
    {
        /** @var array<string, string> $keys */
        $keys = self::bindings()['wire_keys'] ?? [];

        return $keys;
    }

    /** @return list<string> */
    public static function allowedCamelKeys(): array
    {
        return array_keys(self::wireKeys());
    }

    public function validate(ExtensionRef $reference, PhaseContext $context, Purpose $purpose): void
    {
        if ($reference->type !== self::type() || $reference->version !== 1 || ! $reference->required) {
            throw new TenantFailure('unsupported_extension');
        }
        $identity = $context->candidate()->context?->identity;
        foreach ($reference->refs as $key => $value) {
            $valid = match ($key) {
                'schoolId', 'ministryId', 'regionId', 'networkId' => EdufyScopedContextResolver::isUuid($value),
                'portalId' => preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $value) === 1,
                'ownershipKind' => in_array($value, ['public_municipal', 'public_regional', 'public_federal', 'autonomous', 'private'], true),
                'billingMode' => in_array($value, ['ministry_delegated', 'delegated_plus_topup', 'self_pay'], true),
                'serviceContext' => in_array($value, ['school_lesson', 'home_homework', 'tutor_workspace', 'portal_commerce', 'platform_admin'], true),
                default => false,
            };
            if (! $valid || ($identity !== null && $key === $identity->namespace.'Id' && $value !== $identity->id)) {
                throw new TenantFailure('unsupported_extension');
            }
        }
    }

    /**
     * @param  array<string, string>  $refs
     * @return array<string, string>
     */
    public static function toWireSnakeCase(array $refs): array
    {
        return self::mapKeys($refs, self::wireKeys());
    }

    /**
     * @param  array<string, string>  $refs
     * @return array<string, string>
     */
    public static function fromWireSnakeCase(array $refs): array
    {
        return self::mapKeys($refs, array_flip(self::wireKeys()));
    }

    private static function mapKeys(array $refs, array $keys): array
    {
        $mapped = [];
        foreach ($refs as $key => $value) {
            $mapped[$keys[$key] ?? throw new TenantFailure('unsupported_extension')] = $value;
        }

        return $mapped;
    }
}
