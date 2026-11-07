<?php

declare(strict_types=1);

namespace AiCore\Contracts\Observations;

/**
 * OH2 & OH8: External chatom / knowkit native message and material source custody port.
 */
interface ObservationSourceCustodyPort
{
    /**
     * @return array{
     *     status: 'available'|'viewer_deleted'|'globally_deleted'|'moderation_hidden'|'material_withdrawn'|'not_found',
     *     source_id: string,
     *     source_kind: 'message'|'material',
     *     source_content_revision: string,
     *     observed_at: string,
     *     superseded_by_revision: ?string
     * }
     */
    public function inspectSourceState(
        string $sourceKind,
        string $sourceId,
        ?string $viewerId = null,
    ): array;
}
