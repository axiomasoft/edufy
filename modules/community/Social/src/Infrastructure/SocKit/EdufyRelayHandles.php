<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Surfaces\Data\SurfaceRef;

final readonly class EdufyRelayHandles
{
    public const string BINDING = 'sockit.relay.handles';

    public function __construct(private EdufySocKitActorResolver $actors, private TenantContext $tenant, private OperationHandles $handles) {}

    public function forPanel(PanelId $panel): iterable
    {
        if ($panel->value !== 'edufy.social' || ! $this->tenant instanceof TenantContextResolver || ! app()->runningInConsole()) {
            throw new LogicException('Invalid community relay context.');
        }
        $rows = DB::connection('community')->table('soc_outbox')->where('panel', $panel->value)->where('host_type', 'school')
            ->whereColumn('host_key', 'installation')->select('installation', 'kind', 'host_key', 'incarnation')->distinct()
            ->orderBy('installation')->orderBy('kind')->orderBy('incarnation')->cursor();
        foreach ($rows as $row) {
            $school = new TenantKey('school', $row->installation);
            $this->tenant->push($school);
            try {
                $surface = SurfaceRef::fromWire(['panel' => $panel->value, 'kind' => $row->kind, 'host' => 'school:'.$school->id,
                    'incarnation' => (int) $row->incarnation]);
                yield from $this->actors->relayHandles($school->id, $this->resolve($surface));
            } finally {
                $this->tenant->pop();
            }
        }
    }

    private function resolve(SurfaceRef $surface): iterable
    {
        yield $this->handles->forSurface($surface);
    }
}
