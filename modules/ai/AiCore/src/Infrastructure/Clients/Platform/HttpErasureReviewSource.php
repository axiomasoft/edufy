<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Platform;

use AiCore\Application\Ports\Platform\ErasureReviewSource;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A fresh owner read on every personal-artifact operation; absence is never inferred from an unavailable owner. */
final readonly class HttpErasureReviewSource implements ErasureReviewSource
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function requests(string $studentId): array
    {
        $scope = $this->tenant->key();
        if (DB::transactionLevel() !== 0 || ! in_array($scope->type, ['platform', 'school'], true) || ! Str::isUuid($studentId)) {
            throw new CapabilityUnavailable('ai.platform.erasure_review_source.requests', 'platform', 'unsupported_scope');
        }
        $reply = $this->client->call('platform.erasure_review_source.requests', ['student_id' => $studentId],
            new CallContext(operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                scope: ['type' => $scope->type, 'owner' => 'platform', 'id' => $scope->id, 'purpose' => 'erasure_review_source.requests']));
        $this->tenant->assertKey($scope);
        $rows = is_array($reply->data) ? ($reply->data['result'] ?? null) : null;
        if (! $reply->ok() || $reply->pending() || ! is_array($rows) || ! array_is_list($rows) || count($rows) > 1000) {
            throw new CapabilityUnavailable('ai.platform.erasure_review_source.requests', 'platform', 'current_read_unavailable');
        }
        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || ! Str::isUuid($row['id'])
                || ! is_string($row['requested_at'] ?? null) || isset($seen[$row['id']])) {
                throw new CapabilityUnavailable('ai.platform.erasure_review_source.requests', 'platform', 'invalid_owner_reply');
            }
            $seen[$row['id']] = true;
            $result[] = ['id' => $row['id'], 'requested_at' => $row['requested_at']];
        }

        return $result;
    }
}
