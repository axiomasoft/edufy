<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModulePrescreenObservation;
use ContentStudio\Domain\Content\Models\CntModulePrescreenRequest;
use ContentStudio\Domain\Content\Models\CntModulePublication;
use ContentStudio\Domain\Content\Models\CntModuleRevisionWithdrawal;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/** SQL-only delegate of the existing pinned Content consumer. Unknown/ambiguous custody is never acknowledged. */
final readonly class WithdrawModuleRevision
{
    public function __construct(private AuditPort $audit, private StateMachinePort $machines) {}

    /** @return Collection<int, CntModulePrescreenObservation> */
    public function accepted(EventEnvelopeData $event): Collection
    {
        $accepted = CntModulePrescreenObservation::query()->where('kind', 'accepted')
            ->where('school_id', $event->schoolId)
            ->whereJsonContains('result', ['verdict' => ['prescreen_id' => $event->payload['verdict_id'], 'object_revision' => $event->payload['object_revision']]])
            ->orderBy('sequence')->get()->filter(static fn ($row): bool => DB::selectOne('SELECT cnt_module_accepted(?::uuid) AS valid', [$row->id])->valid);
        $responses = CntModulePrescreenObservation::query()->where('kind', 'response')->where('school_id', $event->schoolId)
            ->whereJsonContains('result', ['prescreen_id' => $event->payload['verdict_id'], 'object_revision' => $event->payload['object_revision']])
            ->orderBy('sequence')->get()->filter(static fn ($row): bool => DB::selectOne('SELECT cnt_module_response_bound(?::uuid) AS valid', [$row->id])->valid);

        return $responses->merge($accepted)->sortBy('sequence')->values();
    }

    public static function allowsEdge(array $snapshot, array $payload): bool
    {
        return is_string($payload['withdrawal_id'] ?? null) && is_string($payload['event_id'] ?? null)
            && CntModuleRevisionWithdrawal::query()->whereKey($payload['withdrawal_id'])->where('event_id', $payload['event_id'])
                ->where('effect', 'withdrawn')->whereIn('material_basis_id', CntModulePrescreenRequest::query()->select('material_basis_id')
                ->whereIn('id', CntModulePrescreenObservation::query()->select('request_id')
                    ->whereIn('id', CntModulePublication::query()->select('accepted_id')->where('module_id', $snapshot['id'] ?? null))))->exists();
    }

    public function handle(EventEnvelopeData $event, CntModulePrescreenObservation $accepted): void
    {
        $request = CntModulePrescreenRequest::query()->findOrFail($accepted->request_id);
        // Same current-pointer lock/order as publication and SQL custody triggers.
        $module = CntModule::query()->lockForUpdate()->findOrFail($request->module_id);
        $pointer = CntModulePublication::query()->where('module_id', $module->id)->lockForUpdate()->first();
        if (CntModuleRevisionWithdrawal::query()->where('material_basis_id', $request->material_basis_id)->exists()) {
            return;
        }
        $pointerRequest = $pointer === null ? null : CntModulePrescreenRequest::query()->find(CntModulePrescreenObservation::query()->findOrFail($pointer->accepted_id)->request_id);
        $current = $pointerRequest?->material_basis_id === $request->material_basis_id && $module->status === ContentModuleStatus::Published;
        if ($current && ($request->request['object_revision'] !== $module->material_revision || $request->school_id !== $event->schoolId)) {
            throw new LogicException('Current module pointer has inconsistent material or scope custody.');
        }
        $effect = $current ? 'withdrawn' : ($module->status === ContentModuleStatus::QaPending && $module->material_revision === $request->request['object_revision'] ? 'publication_blocked' : 'retained_current');
        $withdrawal = CntModuleRevisionWithdrawal::query()->create([
            'material_basis_id' => $request->material_basis_id, 'accepted_id' => $accepted->id,
            'event_id' => $event->eventId, 'school_id' => $event->schoolId, 'effect' => $effect, 'created_at' => now('UTC'),
        ]);
        if ($current) {
            $this->machines->fire('module.withdraw', 'cnt_module', $module->id, null, ['withdrawal_id' => $withdrawal->id, 'event_id' => $event->eventId]);
        }
        $this->audit->write(new AuditRecord(action: 'content.module.withdrawal_recorded', actorId: null,
            schoolId: $event->schoolId, objectType: 'cnt_module', objectId: $module->id,
            payload: ['event_id' => $event->eventId, 'accepted_id' => $accepted->id, 'material_basis_id' => $request->material_basis_id,
                'verdict_id' => $event->payload['verdict_id'], 'object_revision' => $event->payload['object_revision'], 'effect' => $effect]));
    }
}
