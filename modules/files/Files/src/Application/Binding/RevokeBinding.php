<?php

declare(strict_types=1);

namespace Files\Application\Binding;

use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Files\Application\ScopeTenant;
use Files\Domain\Events\BindingRevoked;
use Files\Domain\Models\Binding;
use Files\Domain\Models\DownloadReceipt;
use Illuminate\Support\Facades\DB;

/** A later revoke blocks new downloads and tells the owner. It does not undo a committed domain approval. */
final readonly class RevokeBinding
{
    public function __construct(
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private ScopeTenant $scopes,
    ) {}

    public function execute(string $fileVersionId): void
    {
        DB::transaction(function () use ($fileVersionId): void {
            BindingLocks::acquire([$fileVersionId]);
            $bindings = Binding::query()->where('file_version_id', $fileVersionId)->whereNull('revoked_at')->orderBy('id')->get();
            if ($bindings->isEmpty()) {
                return;
            }
            $revokedAt = now();
            foreach ($bindings as $binding) {
                if (! $binding instanceof Binding) {
                    continue;
                }
                $binding->forceFill(['revoked_at' => $revokedAt])->save();
            }
            DownloadReceipt::query()->where('file_version_id', $fileVersionId)->whereNull('revoked_at')->update(['revoked_at' => $revokedAt]);
            foreach ($bindings as $binding) {
                if (! $binding instanceof Binding) {
                    continue;
                }
                $this->scopes->run($binding->scope_type, $binding->scope_id, function () use ($binding): void {
                    $this->events->publish(new BindingRevoked(
                        tenant: $this->tenant,
                        registry: $this->registry,
                        payload: [
                            'file_version_id' => $binding->file_version_id,
                            'object_id' => $binding->object_id,
                            'binding_id' => $binding->id,
                            'caller_service' => $binding->caller_service,
                        ],
                    ));
                });
            }
        });
    }
}
