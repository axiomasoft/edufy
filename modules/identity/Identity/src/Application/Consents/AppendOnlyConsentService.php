<?php

declare(strict_types=1);

namespace Identity\Application\Consents;

use Closure;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Identity\Contracts\CanonicalAccountResolver;
use Identity\Contracts\ConsentHistory;
use Identity\Contracts\ConsentRecord;
use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Contracts\ConsentWriteAuthorizer;
use Identity\Domain\Enums\ConsentType;
use Identity\Domain\Events\BiometricConsentRevoked;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use InvalidArgumentException;

final readonly class AppendOnlyConsentService implements ConsentService
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private ConsentWriteAuthorizer|Closure|null $authorizer = null,
        private AuditPort|Closure|null $audit = null,
        private TenantContext|Closure|null $tenant = null,
        private ConsentHistory|Closure|null $history = null,
    ) {}

    public function grant(ConsentRequest $request): ConsentRecord
    {
        ServiceCatalog::requireCapability('identity.consent_audit');

        return $this->record(request: $request, granted: true);
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        ServiceCatalog::requireCapability('identity.consent_audit');

        return $this->record(request: $request, granted: false);
    }

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        $this->assertScope(scope: $scope, schoolId: $schoolId);
        TenantKey::assertColumn($this->tenant(), $schoolId);

        if (User::query()->whereKey($studentId)->whereNotNull('merged_into_id')->exists()) {
            return null;
        }

        $consent = Consent::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'type', operator: '=', value: $type)
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereNull('scope_type')
            ->orderByDesc(column: 'granted_at')
            ->orderByDesc(column: 'id')
            ->first();

        // A merge invalidates pre-merge security evidence; a fresh canonical consent
        // must be explicitly recorded. Alias grants and denials never get unioned.
        if ($consent !== null && User::withTrashed()->where('merged_into_id', $studentId)
            ->where('merged_at', '>=', $consent->granted_at)->exists()) {
            return null;
        }

        return $consent === null ? null : $this->recordFrom(model: $consent);
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        $scope = $schoolId === null ? ConsentScope::Platform : ConsentScope::School;
        $current = $this->current(studentId: $studentId, type: $type, scope: $scope, schoolId: $schoolId);

        return $current !== null && $current->granted;
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        if (User::query()->whereKey($studentId)->whereNotNull('merged_into_id')->exists()) {
            return null;
        }

        $consent = Consent::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'type', operator: '=', value: $type)
            ->where(column: 'scope_type', operator: '=', value: $scopeType)
            ->where(column: 'scope_id', operator: '=', value: $scopeId)
            ->orderByDesc(column: 'granted_at')
            ->orderByDesc(column: 'id')
            ->first();

        // A merge invalidates pre-merge security evidence; a fresh canonical consent
        // must be explicitly recorded. Alias grants and denials never get unioned.
        if ($consent !== null && User::withTrashed()->where('merged_into_id', $studentId)
            ->where('merged_at', '>=', $consent->granted_at)->exists()) {
            return null;
        }

        return $consent === null ? null : $this->recordFrom(model: $consent);
    }

    private function record(ConsentRequest $request, bool $granted): ConsentRecord
    {
        $this->assertScope(scope: $request->scope, schoolId: $request->schoolId);
        TenantKey::assertColumn($this->tenant(), $request->schoolId);
        $this->authorizer()->authorize(request: $request);

        return $this->history()->synchronized(studentId: $request->studentId, operation: function () use ($request, $granted): ConsentRecord {
            foreach (array_unique([$request->actorId, $request->studentId]) as $userId) {
                app(CanonicalAccountResolver::class)->assertWritable($userId);
            }

            $consent = Consent::query()->create(attributes: [
                'parent_id' => $request->actorId,
                'student_id' => $request->studentId,
                'school_id' => $request->schoolId,
                'type' => $request->type,
                'scope_type' => $request->scopeType,
                'scope_id' => $request->scopeId,
                'policy_version' => $request->policyVersion,
                'granted' => $granted,
                'granted_at' => now(),
                'ip' => $request->ip,
                'user_agent' => $request->userAgent,
                'evidence_hash' => $request->evidenceHash,
            ]);

            $this->audit()->write(record: new AuditRecord(
                action: $granted ? 'identity.consent.granted' : 'identity.consent.revoked',
                actorId: $request->actorId,
                schoolId: $request->schoolId,
                objectType: 'idt_consent',
                objectId: $consent->id,
                scopeType: $request->scope->value,
                scopeId: $request->schoolId,
                payload: ['student_id' => $request->studentId, 'type' => $request->type, 'policy_version' => $request->policyVersion],
                ip: $request->ip,
            ));

            if (! $granted && $request->type === ConsentType::AiVideoBiometric->value && $request->scope === ConsentScope::Platform) {
                app(EventBus::class)->publish(new BiometricConsentRevoked(
                    tenant: $this->tenant(), registry: app(EventRegistry::class),
                    payload: ['consent_id' => $consent->id, 'student_id' => $request->studentId],
                    actor: ['type' => 'user', 'id' => $request->actorId],
                ));
            }

            return $this->recordFrom(model: $consent);
        });
    }

    private function assertScope(ConsentScope $scope, ?string $schoolId): void
    {
        if ($scope === ConsentScope::School && $schoolId === null) {
            throw new InvalidArgumentException('school-scoped-consent-requires-school');
        }

        if ($scope === ConsentScope::Platform && $schoolId !== null) {
            throw new InvalidArgumentException('platform-consent-must-not-have-school');
        }
    }

    private function recordFrom(Consent $model): ConsentRecord
    {
        return new ConsentRecord(
            id: $model->id,
            actorId: $model->parent_id,
            studentId: $model->student_id,
            type: $model->type,
            schoolId: $model->school_id,
            policyVersion: $model->policy_version,
            granted: $model->granted,
            grantedAt: $model->granted_at->toAtomString(),
        );
    }

    private function authorizer(): ConsentWriteAuthorizer
    {
        $dependency = $this->authorizer;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ConsentWriteAuthorizer::class));
    }

    private function audit(): AuditPort
    {
        $dependency = $this->audit;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuditPort::class));
    }

    private function tenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function history(): ConsentHistory
    {
        $dependency = $this->history;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ConsentHistory::class));
    }
}
