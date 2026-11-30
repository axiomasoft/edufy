<?php

declare(strict_types=1);

namespace Billing\Contracts\Segments;

use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Tenancy\EdufyScopedContextResolver;
use InvalidArgumentException;

final readonly class CanonicalRef
{
    public function __construct(public ActorSegment $segment, public string $id)
    {
        if ($segment === ActorSegment::PlatformSeller) {
            if ($id !== 'installation') {
                throw new InvalidArgumentException('Expected platform installation');
            }
        } else {
            self::assertUuid($id);
        }
    }

    public static function assertUuid(string $id): void
    {
        if ($id !== strtolower($id) || ! EdufyScopedContextResolver::isUuid($id)) {
            throw new InvalidArgumentException('Expected a canonical Edufy UUID');
        }
    }

    /** @return array{namespace: string, type: string, external_id: string} */
    public function toTarifflerRefArray(): array
    {
        $type = match ($this->segment) {
            ActorSegment::PublicSchool, ActorSegment::PrivateSchool => 'school',
            ActorSegment::SchoolTutor => 'school_staff',
            ActorSegment::PrivateTutor => 'tutor',
            ActorSegment::PlatformSeller => 'platform',
            default => $this->segment->value,
        };

        return ['namespace' => 'edufy', 'type' => $type, 'external_id' => $this->id];
    }

    public function toBilliumAccountRef(): ?string
    {
        return match ($this->segment) {
            ActorSegment::SchoolTutor, ActorSegment::Student => null,
            ActorSegment::PlatformSeller => 'acct:platform_seller:'.$this->toVaulterHostUuid(),
            default => 'acct:'.$this->toTarifflerRefArray()['type'].':'.$this->id,
        };
    }

    public function toBilliumSellerRef(): ?string
    {
        return match ($this->segment) {
            ActorSegment::PlatformSeller => 'seller:edufy_platform',
            ActorSegment::PrivateTutor => 'seller:tutor:'.$this->id,
            ActorSegment::PublicSchool, ActorSegment::PrivateSchool => 'seller:school:'.$this->id,
            default => null,
        };
    }

    public function toCommerzSellerRef(): ?string
    {
        return $this->toBilliumSellerRef();
    }

    public function toCommerzCustomerRef(): ?string
    {
        return match ($this->segment) {
            ActorSegment::PlatformSeller => null,
            ActorSegment::Parent, ActorSegment::Student, ActorSegment::PrivateTutor,
            ActorSegment::SchoolTutor => self::commerzUserRef($this->id),
            ActorSegment::SchoolNetwork => 'b2b_unit:network:'.$this->id,
            default => 'b2b_unit:'.$this->toTarifflerRefArray()['type'].':'.$this->id,
        };
    }

    public static function commerzUserRef(string $accountId): string
    {
        self::assertUuid($accountId);

        return 'customer:user:'.$accountId;
    }

    public static function commerzUserId(string $reference): ?string
    {
        $prefix = 'customer:user:';
        if (! str_starts_with($reference, $prefix)) {
            return null;
        }

        $id = substr($reference, strlen($prefix));

        return $id === strtolower($id) && EdufyScopedContextResolver::isUuid($id) ? $id : null;
    }

    /** A null hierarchy parent selects the platform overview. A student with a parent scope attends school. */
    public function toTenantKey(?string $parentScopeId = null): TenantKey
    {
        if ($parentScopeId !== null) {
            self::assertUuid($parentScopeId);

            return match ($this->segment) {
                ActorSegment::SchoolTutor, ActorSegment::Student => new TenantKey('school', $parentScopeId),
                ActorSegment::Region, ActorSegment::SchoolNetwork => new TenantKey('ministry', $parentScopeId),
                default => throw new InvalidArgumentException('Unexpected parent scope'),
            };
        }

        return match ($this->segment) {
            ActorSegment::Region, ActorSegment::SchoolNetwork, ActorSegment::PlatformSeller => TenantKey::platform(),
            ActorSegment::SchoolTutor => throw new InvalidArgumentException('School staff requires a school scope'),
            ActorSegment::Ministry => new TenantKey('ministry', $this->id),
            ActorSegment::PublicSchool, ActorSegment::PrivateSchool => new TenantKey('school', $this->id),
            default => new TenantKey('person', $this->id),
        };
    }

    public function toDomainTenantRef(?string $parentScopeId = null): string
    {
        return EdufyScopedContextResolver::toDomainTenantRef($this->toTenantKey($parentScopeId));
    }

    public function toVaulterHostUuid(?string $parentScopeId = null): string
    {
        $key = $this->toTenantKey($parentScopeId);
        if (! $key->isPlatform()) {
            return $key->id;
        }
        $uuid = config('files.vaulter.edufy_platform_tenant_uuid');
        if (! is_string($uuid) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            throw new InvalidArgumentException('Invalid edufy_platform_tenant_uuid');
        }

        return $uuid;
    }
}
