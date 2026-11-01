<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Files;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Messenger\Infrastructure\Chatom\ChatomHostAccess;
use Throwable;

/** Only current, authenticated account references cross this port. No bytes, URLs or download receipts are returned. */
final readonly class HttpFileReferenceVisibility implements FileReferenceVisibility
{
    public function __construct(private TenantContext $tenant, private Request $request) {}

    public function visible(string $accountId, array $fileIds): array
    {
        $fileIds = array_values(array_unique($fileIds));
        $grants = array_fill_keys($fileIds, false);

        if ($fileIds === [] || DB::transactionLevel() !== 0) {
            return $grants;
        }

        try {
            $scope = $this->tenant->key();
            $credential = $this->request->headers->get('X-Actor-Credential');
            $url = config('messenger.files.url');
            $secret = config('messenger.files.credential');

            if ($scope->type !== 'school' || $scope->id === null || ! is_string($credential) || $credential === ''
                || app(ChatomHostAccess::class)->actor()->id !== $accountId
                || ! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return $grants;
            }
            $wire = new WireClient(catalog: new ContractCatalog(dirname(base_path(), 2).'/contracts'),
                endpoint: new OwnerEndpoint('community', 'files', $url, $secret, app()->environment('testing')));
            foreach (array_chunk($fileIds, 200) as $batch) {
                $reply = $wire->call('files.references.visibility', ['actor_id' => $accountId, 'file_ids' => $batch],
                    new CallContext(operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
                        scope: ['type' => 'school', 'owner' => 'files', 'id' => $scope->id, 'purpose' => 'references.visibility'],
                        actorCredential: $credential));
                $data = $reply->data;
                $body = is_array($data) ? ($data['result'] ?? null) : null;
                $rows = is_array($body) ? ($body['grants'] ?? null) : null;

                if (! $reply->ok() || $reply->pending() || ! is_array($rows) || count($rows) !== count($batch)) {
                    continue;
                }
                $checked = [];
                foreach ($rows as $row) {
                    if (! is_array($row) || ! is_string($row['file_id'] ?? null) || ! in_array($row['file_id'], $batch, true)
                        || isset($checked[$row['file_id']]) || ! is_bool($row['visible'] ?? null)) {
                        $checked = [];

                        break;
                    }
                    $checked[$row['file_id']] = $row['visible'];
                }

                if (count($checked) === count($batch)) {
                    $grants = array_replace($grants, $checked);
                }
            }
        } catch (Throwable) {
            return array_fill_keys($fileIds, false);
        }

        return $grants;
    }
}
