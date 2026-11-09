<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Data\AssistantActor;
use Edufy\Kernel\Tenancy\TenantContext;
use Messenger\Domain\Models\ChannelMeta;

/** Local identity/label mapping only. Membership, source access and response authority grant capabilities separately. */
final readonly class TranscriptAssistantDirectory implements AssistantDirectory
{
    public function __construct(private TenantContext $tenant) {}

    public function resolveMany(array $ids): array
    {
        if (config('messenger.chatom.text.enabled') !== true || $this->tenant->key()->type !== 'school') {
            return [];
        }
        $actors = [];
        foreach (ChannelMeta::query()->whereNotNull('agentools_binding')->get() as $meta) {
            $binding = $meta->agentools_binding;
            if (is_array($binding) && ($binding['tenant'] ?? null) === 'school:'.$this->tenant->key()->id
                && is_string($binding['assistant_ref'] ?? null) && in_array($binding['assistant_ref'], $ids, true)) {
                $actors[$binding['assistant_ref']] = new AssistantActor($binding['assistant_ref'], 'ИИ-ассистент');
            }
        }

        return $actors;
    }
}
