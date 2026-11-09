<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Platform;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Platform\TranscriptCleanupGrantReader;

final readonly class HttpTranscriptCleanupGrantReader implements TranscriptCleanupGrantReader
{
    public function __construct(private TenantContext $tenant, private WireClient $platform) {}

    public function current(string $grant, string $token, string $jobHash): array
    {
        $scope = $this->tenant->key();

        if ($scope->type !== 'school' || $scope->id === null || DB::transactionLevel() !== 0) {
            return [];
        }
        $reply = $this->platform->call('platform.transcript_cleanup.authorize',
            ['grant_id' => $grant, 'token' => $token, 'job_hash' => $jobHash],
            new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'platform', 'id' => $scope->id, 'purpose' => 'transcript_cleanup.authorize']));
        $result = is_array($reply->data) ? ($reply->data['result'] ?? null) : null;
        $this->tenant->assertKey($scope);

        if (! $reply->ok() || $reply->pending() || ! is_array($result)) {
            return [];
        }

        /** @var array<string,mixed> $result */
        return $result;
    }
}
