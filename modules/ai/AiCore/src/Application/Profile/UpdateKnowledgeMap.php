<?php

declare(strict_types=1);

namespace AiCore\Application\Profile;

use AiCore\Contracts\KnowledgeMapEntryData;
use AiCore\Contracts\KnowledgeProfile;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Contracts\PreparedKnowledgeRun;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Infrastructure\Persistence\KnowledgeMapStoreRepository;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class UpdateKnowledgeMap implements KnowledgeProfile
{
    public function __construct(
        private KnowledgeMapStoreRepository|false|null $store = null,
        private TopicResolutionPort|false|null $topics = null,
    ) {}

    public function applyRunResult(string $studentId, string $disciplineId, KnowledgeRunDelta $delta): KnowledgeMapEntryData
    {
        return $this->applyPrepared($this->prepare($studentId, $disciplineId, $delta));
    }

    public function prepare(string $studentId, string $disciplineId, KnowledgeRunDelta $delta): PreparedKnowledgeRun
    {
        DB::transactionLevel() === 0 || throw new LogicException('Knowledge context must be prepared outside a local transaction.');
        $schoolId = app(TenantContext::class)->key()->storedId();
        $kbTopicId = null;
        if ($delta->catalogTopicKey !== null) {
            $kbTopicId = RuntimeOwnerAdmission::resolveCollaborator($this->topics, TopicResolutionPort::class)->resolveByKey(topicKey: $delta->catalogTopicKey)?->id;
        }

        return new PreparedKnowledgeRun($studentId, $disciplineId, $delta, $kbTopicId, $schoolId);
    }

    public function applyPrepared(PreparedKnowledgeRun $prepared): KnowledgeMapEntryData
    {
        app(TenantContext::class)->key()->storedId() === $prepared->schoolId || throw new LogicException('Prepared knowledge scope changed.');

        return RuntimeOwnerAdmission::resolveCollaborator($this->store, KnowledgeMapStoreRepository::class)->upsert(
            studentId: $prepared->studentId,
            disciplineId: $prepared->disciplineId,
            delta: $prepared->delta,
            kbTopicId: $prepared->kbTopicId,
        )->toData();
    }
}
