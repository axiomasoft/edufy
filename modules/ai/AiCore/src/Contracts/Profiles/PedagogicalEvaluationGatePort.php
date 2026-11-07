<?php

declare(strict_types=1);

namespace AiCore\Contracts\Profiles;

/**
 * RP2 & RP5: Candidate-bound pedagogy/safety evaluation and data/lifecycle qualification gate port.
 */
interface PedagogicalEvaluationGatePort
{
    /**
     * @return array{
     *     passed: bool,
     *     reason: ?string,
     *     evaluation_ref: string,
     *     candidate_digest: string,
     *     compiler_version: string,
     *     socratic_passed: bool,
     *     crisis_boundary_passed: bool,
     *     lifecycle_qualified: bool
     * }
     */
    public function verifyCandidateEvaluation(
        string $profileId,
        string $version,
        string $candidateDigest,
        string $compilerVersion,
        string $evaluationRef,
    ): array;
}
