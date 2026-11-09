<?php

declare(strict_types=1);

namespace AiCore\Application\Corpus;

use AiCore\Contracts\Corpus\CorpusRetrievalInvalidationPort;
use AiCore\Contracts\Corpus\CorpusRetrievalReceipt;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class RetrieveAndInvalidateCorpus
{
    public const int MAX_PASSAGE_BYTES = 4096;

    public function __construct(
        private CorpusRetrievalInvalidationPort $port,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     */
    public function retrieve(array $query): CorpusRetrievalReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('AiCore corpus retrieval must not run inside an active SQL transaction.');
        }

        if (($query['purpose'] ?? '') !== 'lesson.read') {
            throw new DomainException('AiCore passage retrieval requires purpose=lesson.read.');
        }

        $actorId = trim((string) ($query['actor_id'] ?? ''));
        $learnerId = trim((string) ($query['learner_id'] ?? ''));
        if ($actorId === '' || $learnerId === '' || $actorId !== $learnerId) {
            throw new DomainException('AiCore passage reader binds actor credential strictly to the current learner.');
        }

        if (($query['pre_top_k_eligibility_verified'] ?? false) !== true) {
            throw new DomainException('Educational eligibility (school scope, age, active enrollment/consent) must constrain retrieval before top-k.');
        }

        $sectionIndex = (int) ($query['section_index'] ?? -1);
        if ($sectionIndex < 0 || $sectionIndex > 255) {
            throw new InvalidArgumentException('section_index must be within 0..255.');
        }

        $receipt = $this->port->retrieveGroundedPassage($query);

        if ($receipt->outcome !== 'available' && $receipt->passageText !== null) {
            throw new DomainException("Unsuccessful or uncertain outcome [{$receipt->outcome}] must not carry plaintext passage data.");
        }

        if ($receipt->passageText !== null) {
            if (strlen($receipt->passageText) > self::MAX_PASSAGE_BYTES) {
                throw new DomainException('Emitted passage exceeds 4096 UTF-8 byte boundary.');
            }
            $expectedDigest = 'sha-256:'.hash('sha256', $receipt->passageText);
            if ($receipt->passageSha256 !== $expectedDigest) {
                throw new DomainException('Emitted passage SHA-256 digest mismatch.');
            }
        }

        return $receipt;
    }

    /**
     * @param  array<string, mixed>  $command
     */
    public function invalidate(array $command): CorpusRetrievalReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('AiCore corpus invalidation must not run inside an active SQL transaction.');
        }

        $reason = trim((string) ($command['reason'] ?? ''));
        if (! in_array($reason, ['rights_revoked', 'source_corrected', 'source_withdrawn', 'session_enrollment_revoked'], true)) {
            throw new InvalidArgumentException("Unsupported corpus invalidation reason [{$reason}].");
        }

        return $this->port->invalidateDerivativeAndCacheLineage($command);
    }
}
