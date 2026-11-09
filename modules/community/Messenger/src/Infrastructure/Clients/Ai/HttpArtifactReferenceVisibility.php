<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Ai;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Ai\ArtifactReferenceVisibility;
use Messenger\Infrastructure\Chatom\ChatomHostAccess;
use Throwable;

/** Only current, authenticated account references cross this port. No bytes, URLs or download receipts are returned. */
final readonly class HttpArtifactReferenceVisibility implements ArtifactReferenceVisibility
{
    public function __construct(private TenantContext $tenant, private Request $request) {}

    public function visible(string $accountId, array $artifactIds): array
    {
        $artifactIds = array_values(array_unique($artifactIds));
        $grants = array_fill_keys($artifactIds, false);

        if ($artifactIds === [] || DB::transactionLevel() !== 0) {
            return $grants;
        }

        try {
            $scope = $this->tenant->key();
            $credential = $this->request->headers->get('X-Actor-Credential');
            $url = config('messenger.ai.url');
            $secret = config('messenger.ai.credential');

            if ($scope->type !== 'school' || $scope->id === null || ! is_string($credential) || $credential === ''
                || resolve(ChatomHostAccess::class)->actor()->id !== $accountId
                || ! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return $grants;
            }
            $wire = new WireClient(catalog: new ContractCatalog(dirname(base_path(), 2).'/contracts'),
                endpoint: new OwnerEndpoint('community', 'ai', $url, $secret, app()->environment('testing')));
            foreach (array_chunk($artifactIds, 100) as $batch) {
                $reply = $wire->call('ai.artifacts.visibility', ['actor_id' => $accountId, 'artifact_ids' => $batch],
                    new CallContext(operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                        scope: ['type' => 'school', 'owner' => 'ai', 'id' => $scope->id, 'purpose' => 'artifacts.visibility'],
                        actorCredential: $credential));
                $this->tenant->assertKey($scope);
                $data = $reply->data;
                $body = is_array($data) ? ($data['result'] ?? null) : null;
                $rows = is_array($body) ? ($body['grants'] ?? null) : null;

                if (! $reply->ok() || $reply->pending() || ! is_array($rows) || count($rows) !== count($batch)) {
                    continue;
                }
                $checked = [];
                foreach ($rows as $row) {
                    if (! is_array($row) || ! is_string($row['artifact_id'] ?? null) || ! in_array($row['artifact_id'], $batch, true)
                        || isset($checked[$row['artifact_id']]) || ! is_bool($row['visible'] ?? null)) {
                        $checked = [];

                        break;
                    }
                    $checked[$row['artifact_id']] = $row['visible'];
                }

                if (count($checked) === count($batch)) {
                    $grants = array_replace($grants, $checked);
                }
            }
            $this->tenant->assertKey($scope);
            if ($this->request->headers->get('X-Actor-Credential') !== $credential
                || resolve(ChatomHostAccess::class)->actor()->id !== $accountId) {
                return array_fill_keys($artifactIds, false);
            }
        } catch (Throwable) {
            return array_fill_keys($artifactIds, false);
        }

        return $grants;
    }
}
