<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use Closure;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Tenancy\EdufyScopedContextResolver;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ScopeRequired;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;

final class EdufyVaulterTenantResolver implements ResolvesOwnerTenant, TenantResolver
{
    private ?TenantKey $owner = null;

    public function __construct(private readonly TenantContextResolver $context, private readonly TenantRuntime $runtime) {}

    /** Use the authenticated intent's scope even when att_files uses the older nullable school_id carrier. */
    public function forIntent(UploadIntent $intent, Closure $operation): mixed
    {
        if (trim($intent->purpose) === '') {
            throw new ScopeRequired;
        }
        $key = new TenantKey($intent->scope_type, $intent->scope_id);
        $identity = $this->runtime->current()->context?->identity;
        if ($identity !== null && ($identity->namespace !== $key->type || strtolower($identity->id) !== strtolower((string) $key->id))) {
            throw new LogicException('Upload intent belongs to another active tenant.');
        }
        $previous = $this->owner;
        $this->owner = $key;
        try {
            return $operation();
        } finally {
            $this->owner = $previous;
        }
    }

    /** Satellite operations own their transactions and read between them under the same school RLS scope. */
    public function withinSchoolSession(Closure $operation): mixed
    {
        $school = $this->current();
        if ($this->toDomainTenantRef() !== 'school:'.$school) {
            throw new ScopeRequired;
        }
        $db = app(VaulterDatabase::class)->connection();
        $previous = $db->selectOne("SELECT current_setting('vaulter.tenant_id', true) AS tenant,
            current_setting('files.permission_drive', true) AS drive");
        $db->selectOne("SELECT set_config('vaulter.tenant_id', ?, false), set_config('files.permission_drive', '', false)", [$school]);
        try {
            return $operation();
        } finally {
            $db->selectOne("SELECT set_config('vaulter.tenant_id', ?, false), set_config('files.permission_drive', ?, false)",
                [$previous->tenant ?? '', $previous->drive ?? '']);
        }
    }

    public function current(): string
    {
        return $this->toVaulterHostUuid();
    }

    public function toVaulterHostUuid(): string
    {
        return $this->uuid($this->key());
    }

    public function toDomainTenantRef(): string
    {
        return EdufyScopedContextResolver::toDomainTenantRef($this->key());
    }

    public function tenantOf(Model $owner): string
    {
        if ($owner instanceof File) {
            $owner = UploadIntent::query()->find($owner->id) ?? $owner;
        }
        if ($owner instanceof UploadIntent) {
            return $this->uuid(new TenantKey($owner->scope_type, $owner->scope_id));
        }
        $id = $owner->getAttribute('tenant_id') ?? $owner->getAttribute('school_id');
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new ScopeRequired;
        }

        return strtolower($id);
    }

    private function key(): TenantKey
    {
        if ($this->owner !== null) {
            return $this->owner;
        }
        $key = $this->context->currentOrNull();
        if ($key !== null && ! $key->isPlatform()) {
            return $key;
        }
        $state = $this->runtime->current();

        return match ($state->kind) {
            ContextKind::Active => new TenantKey($state->context->identity->namespace, $state->context->identity->id),
            // Entering a central runtime frame requires an explicit Purpose.
            ContextKind::Central => TenantKey::platform(),
            default => throw new ScopeRequired,
        };
    }

    private function uuid(TenantKey $key): string
    {
        $id = $key->isPlatform() ? config('files.vaulter.edufy_platform_tenant_uuid') : $key->id;
        if (! is_string($id) || strlen($id) !== 36 || ! Str::isUuid($id)) {
            throw new LogicException('Vaulter tenant host key must be a UUID.');
        }

        return EdufyScopedContextResolver::toVaulterHostUuid($key, $id);
    }
}
