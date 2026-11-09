<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
use ContentStudio\Domain\Content\Models\CntModulePrescreenBinding;
use ContentStudio\Domain\Content\Models\CntModulePrescreenObservation;
use ContentStudio\Domain\Content\Models\CntModulePrescreenRequest;
use ContentStudio\Domain\Content\Models\CntModulePublicationPreparation;
use ContentStudio\Domain\Content\Models\CntModuleRevisionWithdrawal;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Frozen Moderation protocol: exact request replay, metadata-only status, separate revision-bound confirmation. */
final readonly class ModulePublicationBinding
{
    public function __construct(
        private PublicationPrescreen $prescreen,
        private ModuleMaterialQa $qa,
        private ModulePublicationScope $scopes,
        private TenantContext $tenant,
        private AgentTaskReader $tasks,
        private EntitlementPort $entitlements,
    ) {}

    /** @return array<string, mixed> */
    public function prepare(string $moduleId): array
    {
        ServiceCatalog::requireCapability('content.application.content.pipeline.firecontentmoduleedge.execute', 'content');
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Module publication owner IO requires no caller transaction.');
        }
        $tenant = $this->tenant->key();
        $scope = $this->scopes->prepare($moduleId);
        $review = $this->qa->currentApproved($moduleId, $scope) ?? throw new LogicException('Module publication requires exact final-material QA.');
        $request = DB::transaction(function () use ($moduleId, $scope, $review): CntModulePrescreenRequest {
            $module = CntModule::query()->lockForUpdate()->findOrFail($moduleId);
            $this->scopes->assertCurrent($moduleId, $scope);
            if ($module->status !== ContentModuleStatus::QaPending || $this->qa->currentApproved($moduleId, $scope)?->id !== $review->id) {
                throw new LogicException('Module publication material or QA changed.');
            }
            $basis = CntModuleMaterialBasis::query()->findOrFail($review->material_basis_id);
            $preparation = CntModulePublicationPreparation::query()->where('material_basis_id', $basis->id)->firstOrFail();
            $existing = CntModulePrescreenRequest::query()->where('material_basis_id', $basis->id)->where('qa_id', $review->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            // QA is bound by the immutable request row, separately from material. Re-reviewing identical
            // bytes must not send a different hash for the same Moderation object revision.
            $body = DB::selectOne('SELECT cnt_module_prescreen_body(?, ?) AS body', [$basis->id, $scope['school_id']])->body;
            if (! is_string($body) || Str::length($body) > 100000) {
                throw $this->unavailable('snapshot_exceeds_frozen_wire_limit');
            }

            return CntModulePrescreenRequest::query()->create([
                'module_id' => $moduleId, 'material_basis_id' => $basis->id, 'preparation_id' => $preparation->id,
                'qa_id' => $review->id, 'school_id' => $scope['school_id'], 'request' => [
                    'owner' => 'content', 'object_type' => 'cnt_module', 'object_id' => $moduleId,
                    'object_revision' => $basis->material_revision, 'content_hash' => hash('sha256', $body), 'snapshot' => ['body' => $body],
                    'school_id' => $scope['school_id'], 'age_band' => 'unknown', 'surface' => 'unknown', 'minor_surface' => true,
                ],
            ])->refresh();
        });
        $this->assertNoObservedRevoke($request);
        // Keep every attempt in immutable custody, but select current work like cnt_module_qa_current:
        // created_at DESC NULLS FIRST, then id DESC, regardless of success or attempt counter.
        // Snapshot order is only UUID order; Collection's default descending sort puts NULL last.
        $material = $request->materialBasis->material;
        $jobs = collect($material['jobs'])->sortBy([
            fn (array $left, array $right): int => ($right['created_at'] === null) <=> ($left['created_at'] === null),
            ['created_at', 'desc'], ['id', 'desc'],
        ])
            ->unique(fn ($job) => $job['job_type'].':'.$job['scene_id'])->keyBy('id');
        // Approved material must use the exact output of its current producer. A successful replacement
        // cannot attest bytes still bound to a superseded attempt, even if that old attempt succeeded.
        foreach ($material['assets'] as $asset) {
            $producer = $jobs->get($asset['generation_job_id']);
            if ($producer === null || $producer['output_asset_id'] !== $asset['id'] || $producer['scene_id'] !== $asset['scene_id']) {
                throw $this->unavailable('incomplete_or_uncertain_ai_output');
            }
        }
        // The task port supplies current execution state, not a financial entitlement. No foreign IO under SQL/FSM locks.
        foreach ($jobs as $job) {
            if ($job['status'] !== 'succeeded' || $this->tasks->status($job['ai_task_id']) !== 'completed'
                || ! $this->tasks->isAttested($job['ai_task_id'])) {
                throw $this->unavailable('incomplete_or_uncertain_ai_output');
            }
        }
        // The existing creditGrant string cannot prove expiry/capture. Observe it outside SQL and stay denied.
        $financial = $scope['school_id'] === null;
        if (! $financial) {
            $this->entitlements->creditGrant($scope['school_id']);
        }
        $operation = $request->id;
        $observed = CntModulePrescreenObservation::query()->where('request_id', $request->id)->where('kind', 'response')
            ->orderBy('sequence')->get()->first(fn ($row) => is_string($row->result['prescreen_id'] ?? null) && is_int($row->result['revision'] ?? null));
        if ($observed !== null) {
            $metadata = $this->prescreen->status($observed->result['prescreen_id'], $scope['school_id']);
            $this->observe($request, 'status', $operation, $metadata);
            $this->assertCurrent($metadata, $request);
            if (array_key_exists('content_out', $metadata) || $metadata['prescreen_id'] !== $observed->result['prescreen_id']) {
                throw $this->unavailable();
            }
            if ($metadata['revision'] !== $observed->result['revision'] || $metadata['policy_version'] !== $observed->result['policy_version']) {
                $operation = $this->confirmationId($request->id, $metadata);
            }
        }
        // An intent survives timeout or a lost response with identical bytes and operation ID.
        $this->observe($request, 'intent', $operation, ['request' => $request->request]);
        try {
            $result = $this->prescreen->request($request->request, $operation);
        } catch (\Throwable $error) {
            $this->observe($request, 'error', $operation, ['type' => $error::class]);
            throw $error;
        }
        $response = $this->observe($request, 'response', $operation, $result);
        $this->assertCurrent($result, $request);
        if ($observed !== null && $observed->result['prescreen_id'] !== $result['prescreen_id']) {
            throw $this->unavailable();
        }
        if (($result['complete'] ?? null) !== true || ($result['verdict'] ?? null) !== 'allowed'
            || (array_key_exists('content_out', $result) && $result['content_out'] !== $request->request['snapshot']['body'])) {
            throw $this->unavailable();
        }
        // This accepts only the exact allowed prescreen response, never a publication or human grant.
        // Persist before the final remote read so an arriving revoke can fence its late positive reply.
        DB::transaction(function () use ($request, $response, $review, $scope, $moduleId): void {
            CntModule::query()->lockForUpdate()->findOrFail($moduleId);
            $this->scopes->assertCurrent($moduleId, $scope);
            if ($this->qa->currentApproved($moduleId, $scope)?->id !== $review->id) {
                throw $this->unavailable('changed_qa_before_prescreen_binding');
            }
            $this->assertNoObservedRevoke($request);
            CntModulePrescreenBinding::query()->firstOrCreate(['response_id' => $response->id],
                ['request_id' => $request->id, 'school_id' => $request->school_id]);
        });
        // Resolve class scope again before the final metadata read; never call foreign owners inside the FSM.
        if ($tenant != $this->tenant->key() || $this->scopes->prepare($moduleId) !== $scope) {
            throw $this->unavailable('scope_changed');
        }
        $status = $this->prescreen->status($result['prescreen_id'], $scope['school_id']);
        $last = $this->observe($request, 'status', $operation, $status);
        $this->assertCurrent($status, $request);
        foreach (['prescreen_id', 'verdict', 'status', 'complete', 'current', 'object_revision', 'policy_version', 'revision'] as $field) {
            if (($status[$field] ?? null) !== ($result[$field] ?? null)) {
                throw $this->unavailable();
            }
        }
        if (array_key_exists('content_out', $status) || $tenant != $this->tenant->key()) {
            throw $this->unavailable();
        }

        return ['request_id' => $request->id, 'response_id' => $response->id, 'status_id' => $last->id,
            'sequence' => $last->sequence, 'operation_id' => $operation, 'scope' => $scope, 'financial' => $financial, 'result' => $response->result];
    }

    /** Called with the FSM's module lock. No foreign IO. @param array<string, mixed> $prepared */
    public function accept(string $moduleId, array $prepared): CntModulePrescreenRequest
    {
        ServiceCatalog::requireCapability('content.application.content.publication.publicationguards.canPublish', 'content');
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Module acceptance requires the local publication transaction.');
        }
        $module = CntModule::query()->lockForUpdate()->findOrFail($moduleId);
        $request = CntModulePrescreenRequest::query()->lockForUpdate()->findOrFail($prepared['request_id']);
        $this->assertNoObservedRevoke($request);
        $this->scopes->assertCurrent($moduleId, $prepared['scope']);
        $last = CntModulePrescreenObservation::query()->where('request_id', $request->id)->orderByDesc('sequence')->firstOrFail();
        $response = CntModulePrescreenObservation::query()->findOrFail($prepared['response_id']);
        if ($module->status !== ContentModuleStatus::QaPending || $request->module_id !== $moduleId || $request->school_id !== $prepared['scope']['school_id']
            || $this->qa->currentApproved($moduleId, $prepared['scope'])?->id !== $request->qa_id
            || $last->id !== $prepared['status_id'] || $last->sequence !== $prepared['sequence']
            || $last->kind !== 'status' || $last->operation_id !== $prepared['operation_id']
            || $response->request_id !== $request->id || $response->kind !== 'response'
            || $response->operation_id !== $last->operation_id || $response->result !== $prepared['result']
            || ($response->result['verdict'] ?? null) !== 'allowed' || ($response->result['complete'] ?? null) !== true
            || (array_key_exists('content_out', $response->result) && $response->result['content_out'] !== $request->request['snapshot']['body'])
            || array_key_exists('content_out', $last->result)
            || ! $prepared['financial']) {
            throw $this->unavailable('changed_material_qa_scope_operation_or_entitlement');
        }
        $this->assertCurrent($last->result, $request);
        foreach (['prescreen_id', 'verdict', 'status', 'complete', 'current', 'object_revision', 'policy_version', 'revision'] as $field) {
            if (($last->result[$field] ?? null) !== ($response->result[$field] ?? null)) {
                throw $this->unavailable();
            }
        }
        $this->observe($request, 'accepted', $last->operation_id, ['response_id' => $response->id, 'status_id' => $last->id, 'verdict' => $last->result]);

        return $request;
    }

    /** A late old allow cannot erase an already observed revoke, including after a new QA of identical bytes. */
    private function assertNoObservedRevoke(CntModulePrescreenRequest $request): void
    {
        if (CntModuleRevisionWithdrawal::query()->where('material_basis_id', $request->material_basis_id)->exists()) {
            throw $this->unavailable('authoritative_withdrawal');
        }
        $ids = CntModulePrescreenRequest::query()->where('material_basis_id', $request->material_basis_id)->pluck('id');
        if (CntModulePrescreenObservation::query()->whereIn('request_id', $ids)->get()
            ->contains(fn ($row) => in_array($row->kind, ['response', 'status'], true) && ($row->result['status'] ?? null) === 'revoked')) {
            throw $this->unavailable('observed_revocation');
        }
    }

    /** Every observed response, including stale/negative ones, survives the later publication rollback. */
    private function observe(CntModulePrescreenRequest $request, string $kind, string $operation, array $result): CntModulePrescreenObservation
    {
        $key = $request->school_id === null ? TenantKey::platform() : new TenantKey('school', $request->school_id);

        return $this->tenant->runFor($key, fn () => DB::transaction(function () use ($request, $kind, $operation, $result): CntModulePrescreenObservation {
            CntModule::query()->lockForUpdate()->findOrFail($request->module_id);
            CntModulePrescreenRequest::query()->lockForUpdate()->findOrFail($request->id);

            return CntModulePrescreenObservation::query()->create([
                'request_id' => $request->id, 'school_id' => $request->school_id, 'operation_id' => $operation, 'kind' => $kind, 'result' => $result,
            ])->refresh();
        }));
    }

    private function assertCurrent(array $result, CntModulePrescreenRequest $request): void
    {
        if (! is_string($result['prescreen_id'] ?? null) || ! Str::isUuid($result['prescreen_id'])
            || ($result['object_revision'] ?? null) !== $request->request['object_revision'] || ($result['current'] ?? null) !== true
            || ($result['status'] ?? null) !== 'active' || ! is_int($result['policy_version'] ?? null) || $result['policy_version'] < 1
            || ! is_int($result['revision'] ?? null) || $result['revision'] < 1) {
            throw $this->unavailable();
        }
    }

    private function confirmationId(string $requestId, array $metadata): string
    {
        $bytes = hash('sha1', hex2bin(str_replace('-', '', $requestId)).json_encode([
            'module.prescreen.confirm', $metadata['prescreen_id'], $metadata['revision'], $metadata['policy_version'],
        ], JSON_THROW_ON_ERROR), true);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex(substr($bytes, 0, 16));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    private function unavailable(string $reason = 'incomplete_stale_rejected_revoked_or_wrong_binding'): CapabilityUnavailable
    {
        return new CapabilityUnavailable('content.moderation.module_publication', 'content', $reason);
    }
}
