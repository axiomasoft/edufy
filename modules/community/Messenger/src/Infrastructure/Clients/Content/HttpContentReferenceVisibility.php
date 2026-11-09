<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Content;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Content\ContentReferenceVisibility;
use Messenger\Infrastructure\Chatom\ChatomHostAccess;
use Messenger\Infrastructure\Chatom\ContentSectionReference;
use Throwable;

final readonly class HttpContentReferenceVisibility implements ContentReferenceVisibility
{
    public function __construct(private TenantContext $tenant, private Request $request) {}

    public function read(string $accountId, array $references, string $purpose = 'transcript.display'): array
    {
        $references = array_values(array_unique($references));
        $denied = ['visible' => false, 'revision' => 0, 'section_hash' => null, 'passage' => null];
        $result = array_fill_keys($references, $denied);

        if ($references === [] || count($references) > 100 || DB::transactionLevel() !== 0
            || ! in_array($purpose, ['transcript.display', 'transcript.export'], true)) {
            return $result;
        }

        try {
            $scope = $this->tenant->key();
            $credential = $this->request->headers->get('X-Actor-Credential');
            $url = config('messenger.content.url');
            $secret = config('messenger.content.credential');

            if ($scope->type !== 'school' || $scope->id === null || ! is_string($credential) || $credential === ''
                || resolve(ChatomHostAccess::class)->actor()->id !== $accountId
                || ! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
                return $result;
            }
            $wire = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
                new OwnerEndpoint('community', 'content', $url, $secret, app()->environment('testing')));
            foreach ($references as $id) {
                $ref = ContentSectionReference::parse($id);
                $reply = $wire->call('content.visibility.check', ['object_type' => 'kb_entry', 'object_id' => $ref->entry,
                    'account_id' => $accountId, 'learner_id' => $ref->learner, 'class_id' => $ref->class,
                    'section_index' => $ref->section, 'requested_revision' => null, 'purpose' => $purpose],
                    new CallContext(CallContext::uuid(), CallContext::uuid(),
                        ['type' => 'school', 'owner' => 'content', 'id' => $scope->id, 'purpose' => 'visibility.check'],
                        actorCredential: $credential));
                $body = is_array($reply->data) ? ($reply->data['result'] ?? null) : null;

                if ($reply->ok() && ! $reply->pending() && is_array($body) && ($body['visible'] ?? null) === true
                    && is_int($body['revision'] ?? null) && $body['revision'] > 0
                    && is_string($body['section_hash'] ?? null) && preg_match('/\Asha-256:[0-9a-f]{64}\z/D', $body['section_hash']) === 1
                    && ($purpose !== 'transcript.export' || is_string($body['passage'] ?? null))) {
                    $result[$id] = ['visible' => true, 'revision' => $body['revision'], 'section_hash' => $body['section_hash'],
                        'passage' => $purpose === 'transcript.export' ? $body['passage'] : null];
                }
            }
            $this->tenant->assertKey($scope);

            if ($this->request->headers->get('X-Actor-Credential') !== $credential
                || resolve(ChatomHostAccess::class)->actor()->id !== $accountId) {
                return array_fill_keys($references, $denied);
            }
        } catch (Throwable) {
            return array_fill_keys($references, $denied);
        }

        return $result;
    }
}
