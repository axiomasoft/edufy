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
            ->orderBy('sequence')->get();
        $responses = CntModulePrescreenObservation::query()->where('kind', 'response')->where('school_id', $event->schoolId)
            ->whereJsonContains('result', ['prescreen_id' => $event->payload['verdict_id'], 'object_revision' => $event->payload['object_revision']])
            ->orderBy('sequence')->get();

        return $this->validObservations($responses, accepted: false)
            ->merge($this->validObservations($accepted, accepted: true))->sortBy('sequence')->values();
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

    /**
     * @param  Collection<int, CntModulePrescreenObservation>  $observations
     * @return Collection<int, CntModulePrescreenObservation>
     */
    private function validObservations(Collection $observations, bool $accepted): Collection
    {
        $valid = [];
        foreach (array_chunk($observations->modelKeys(), 500) as $ids) {
            $function = $accepted ? 'cnt_module_accepted(requested.id)' : 'cnt_module_response_bound(requested.id)';
            $values = implode(', ', array_fill(0, count($ids), '(?::uuid)'));
            // Eloquent selected these IDs under the existing tenant predicate; return booleans only, as before.
            foreach (DB::select('SELECT requested.id::text AS id, '.$function.' AS valid FROM (VALUES '.$values.') AS requested(id)', $ids) as $row) {
                if ($row->valid) {
                    $valid[$row->id] = true;
                }
            }
        }

        return $observations->filter(static fn (CntModulePrescreenObservation $row): bool => isset($valid[$row->id]));
    }
}
