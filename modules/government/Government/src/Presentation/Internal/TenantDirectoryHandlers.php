<?php

declare(strict_types=1);

namespace Government\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Government\Domain\Models\Ministry;

/** Machine-only inventory of the owner's organisation roots; no per-school data or outbound IO. */
final readonly class TenantDirectoryHandlers
{
    public function __construct(private TenantContext $tenant) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $grants = config('government.wire.tenant_directory_machine_grants.platform', []);
        if ($request->caller->service !== 'platform' || $request->actorCredential !== null
            || $request->scope['type'] !== 'platform' || $request->scope['owner'] !== 'government'
            || $request->scope['id'] !== null || $request->scope['purpose'] !== 'tenants.read'
            || ! is_array($grants) || ! in_array('ministry', $grants, true)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $this->tenant->runFor(TenantKey::platform(), function () use ($request): HandlerResult {
            $limit = $request->payload['limit'];
            $after = $request->payload['after_id'];
            $rows = Ministry::query()->when($after !== null, fn ($query) => $query->where('id', '>', $after))
                ->orderBy('id')->limit($limit + 1)->get(['id', 'is_active']);
            $more = $rows->count() > $limit;
            $page = $rows->take($limit)->map(static fn (Ministry $row): array => [
                'id' => $row->id, 'is_active' => $row->is_active,
            ])->values()->all();

            return new HandlerResult(['result' => [
                'tenants' => $page, 'next_after_id' => $more ? $page[array_key_last($page)]['id'] : null,
            ]]);
        });
    }
}
