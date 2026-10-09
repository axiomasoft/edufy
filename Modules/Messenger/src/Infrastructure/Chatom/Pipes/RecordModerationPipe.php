<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Pipeline\SendContext;
use Closure;
use Messenger\Domain\Enums\ModerationVerdict;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository;
use Platform\Domain\Models\ModelSnapshot;

final readonly class RecordModerationPipe implements MessagePipe
{
    public function __construct(
        private SendContext $context,
        private ModerationRecordStoreRepository|false|null $records = null,
        private ChannelMetaStoreRepository|false|null $channelMeta = null,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $response = $next($data);

        $prescreen = $data->extraData['edufy_prescreen'] ?? null;

        if (! is_array($prescreen) || ($prescreen['state'] ?? '') !== 'published') {
            return $response;
        }

        $verdict = $prescreen['moderation_verdict'] ?? null;

        if (! is_string($verdict)) {
            return $response;
        }

        $mapped = match ($verdict) {
            'warn' => ModerationVerdict::Warn,
            'queue_to_human' => ModerationVerdict::QueueToHuman,
            default => null,
        };

        if ($mapped === null) {
            return $response;
        }

        $meta = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->channelMeta, \Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository::class)->findByChatomRef(chatomChannelRef: $data->channelId);

        \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->records, \Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository::class)->createForMessage(
            chatomMessageRef: ModelSnapshot::scalarKeyString(model: $this->context->message()),
            verdict: $mapped,
            schoolId: $meta?->school_id,
            aiTaskId: is_string($prescreen['ai_task_id'] ?? null) ? $prescreen['ai_task_id'] : null,
            reportId: is_string($prescreen['report_id'] ?? null) ? $prescreen['report_id'] : null,
        );

        return $response;
    }
}
