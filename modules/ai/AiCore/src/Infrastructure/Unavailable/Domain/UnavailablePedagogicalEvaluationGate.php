<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Profiles\PedagogicalEvaluationGatePort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailablePedagogicalEvaluationGate implements PedagogicalEvaluationGatePort
{
    public function verifyCandidateEvaluation(
        string $profileId,
        string $version,
        string $candidateDigest,
        string $compilerVersion,
        string $evaluationRef,
    ): array {
        throw new CapabilityUnavailable(
            'ai.profiles.evaluation_gate',
            'ai',
            'rp2_pedagogical_evaluation_gate_unavailable',
        );
    }
}
