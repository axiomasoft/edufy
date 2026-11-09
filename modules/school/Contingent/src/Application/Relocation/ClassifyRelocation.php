<?php

declare(strict_types=1);

namespace Contingent\Application\Relocation;

use Contingent\Contracts\RelocationRouter;
use Contingent\Domain\Fsm\Guards\TransferGuard;
use Contingent\Domain\Fsm\Policies\TransferPolicy;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use LogicException;

final readonly class ClassifyRelocation implements RelocationRouter
{
    public function __construct(private TransferGuard $guard, private TransferPolicy $policy, private TenantContext $tenant, private AuditPort $audit) {}

    public function classify(string $studentId, string $schoolId, string $route, string $actorId): string
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if (! in_array($route, ['resolved_via_transfer', 'resolved_via_remote_form', 'resolved_via_no_action'], true)
            || $this->guard->activeId(studentId: $studentId, schoolId: $schoolId) === null) {
            $this->denied(studentId: $studentId, schoolId: $schoolId, actorId: $actorId);
            throw new LogicException('Guard отклонил классификацию переезда.');
        }
        if (! $this->policy->staff(actorId: $actorId, schoolId: $schoolId)) {
            $this->denied(studentId: $studentId, schoolId: $schoolId, actorId: $actorId);
            throw new LogicException('Policy отклонила классификацию переезда.');
        }
        $this->audit->write(new AuditRecord(action: 'relocation.classify', actorId: $actorId, schoolId: $schoolId, objectType: 'student', objectId: $studentId, payload: ['category' => 'enrollment', 'route' => $route]));

        return $route;
    }

    private function denied(string $studentId, string $schoolId, string $actorId): void
    {
        $this->audit->write(new AuditRecord(action: 'relocation.classify.denied', actorId: $actorId, schoolId: $schoolId, objectType: 'student', objectId: $studentId, payload: ['category' => 'enrollment', 'result' => 'denied']));
    }
}
