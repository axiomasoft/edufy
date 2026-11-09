<?php

declare(strict_types=1);

namespace AiCore\Application\AssistedProcess;

use AiCore\Contracts\AssistedProcess\AssistedProcessProposalPort;
use AiCore\Contracts\AssistedProcess\AssistedProcessViewReceipt;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * P10 (I45): Package-assisted parent and school process proposals, explanations, and actions
 * preserving native owner facts, current permissions, and data minimization.
 */
final readonly class AssistedProcessProposalService
{
    private const ALLOWED_AUDIENCES = ['parent', 'school_staff', 'student'];

    private const FORBIDDEN_SENSITIVE_KEYS = [
        'internal_teacher_note',
        'peer_comparison_ranking',
        'raw_prompt_telemetry',
        'unapproved_psychological_diagnosis',
        'other_students_grades',
    ];

    public function __construct(
        private AssistedProcessProposalPort $proposalPort,
        private ?TenantContext $tenant = null,
    ) {}

    /**
     * @param  array<string, mixed>  $nativeFacts
     */
    public function composeView(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        array $nativeFacts,
    ): AssistedProcessViewReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertTenantScope($schoolId);

        if (! in_array($audience, self::ALLOWED_AUDIENCES, true)) {
            throw new DomainException('ASSISTED_PROCESS_INVALID_AUDIENCE');
        }
        if ($audience === 'parent' && ($studentId === null || $studentId === '')) {
            throw new DomainException('PARENT_ASSISTED_PROCESS_REQUIRES_STUDENT_ID');
        }
        if ($processId === '' || $processKind === '' || $actorId === '' || $operationId === '' || $factRevision === '') {
            throw new DomainException('ASSISTED_PROCESS_ENVELOPE_INCOMPLETE');
        }

        // Strip forbidden non-minimized fields before composing parent/student view
        $stripped = [];
        $sanitizedFacts = $nativeFacts;
        foreach (self::FORBIDDEN_SENSITIVE_KEYS as $forbiddenKey) {
            if (array_key_exists($forbiddenKey, $sanitizedFacts)) {
                $stripped[] = $forbiddenKey;
                unset($sanitizedFacts[$forbiddenKey]);
            }
        }

        $receipt = $this->proposalPort->composeAssistedProcessView(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $audience,
            actorId: $actorId,
            studentId: $studentId,
            operationId: $operationId,
            factRevision: $factRevision,
            nativeFacts: $sanitizedFacts,
        );

        if ($stripped !== []) {
            $mergedStripped = array_values(array_unique([...$receipt->strippedSensitiveFields, ...$stripped]));

            return new AssistedProcessViewReceipt(
                schoolId: $receipt->schoolId,
                processId: $receipt->processId,
                processKind: $receipt->processKind,
                audience: $receipt->audience,
                actorId: $receipt->actorId,
                studentId: $receipt->studentId,
                operationId: $receipt->operationId,
                factRevision: $receipt->factRevision,
                status: $receipt->status,
                confirmable: $receipt->confirmable,
                dataMinimized: true,
                minimizedFields: $receipt->minimizedFields,
                strippedSensitiveFields: $mergedStripped,
                proposalPayload: $receipt->proposalPayload,
                explanationText: $receipt->explanationText,
                reason: $receipt->reason,
                replayed: $receipt->replayed,
                metadata: $receipt->metadata,
            );
        }

        return $receipt;
    }

    /**
     * @param  array<string, mixed>  $actionPayload
     */
    public function confirmAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        string $proposalDigest,
        array $actionPayload,
    ): AssistedProcessViewReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertTenantScope($schoolId);

        if (! in_array($audience, self::ALLOWED_AUDIENCES, true)) {
            throw new DomainException('ASSISTED_PROCESS_INVALID_AUDIENCE');
        }
        if ($proposalDigest === '' || $operationId === '' || $factRevision === '') {
            throw new DomainException('ASSISTED_PROCESS_CONFIRM_ENVELOPE_INCOMPLETE');
        }
        if (($actionPayload['infer_official_grade'] ?? false) === true) {
            throw new DomainException('H07_ASSISTED_PROCESS_CANNOT_INFER_OFFICIAL_GRADE');
        }

        return $this->proposalPort->confirmAssistedProcessAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $audience,
            actorId: $actorId,
            studentId: $studentId,
            operationId: $operationId,
            factRevision: $factRevision,
            proposalDigest: $proposalDigest,
            actionPayload: $actionPayload,
        );
    }

    private function assertNoEnclosingTransaction(): void
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('ASSISTED_PROCESS_REQUIRES_NO_ENCLOSING_TRANSACTION');
        }
    }

    private function assertTenantScope(string $schoolId): void
    {
        $stored = $this->tenant?->key()->storedId();
        if ($stored !== null && $stored !== $schoolId) {
            throw new DomainException('ASSISTED_PROCESS_SCHOOL_SCOPE_MISMATCH');
        }
    }
}
