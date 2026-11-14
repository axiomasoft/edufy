<?php

declare(strict_types=1);

namespace Files\Presentation\Internal;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Files\Application\Downloads\DownloadAuthorization;
use Files\Application\ScopeTenant;
use Files\Domain\Models\File;
use Files\Infrastructure\Clients\WireCaller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** A current display check. It reads metadata and owner ACLs, never bytes or a persisted download receipt. */
final readonly class ReferenceVisibilityHandler
{
    /** A school id that is not a uuid must not fall through to platform (school_id null) rows. */
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(private ScopeTenant $scopes, private DownloadAuthorization $downloads, private WireCaller $wire) {}

    public function check(OperationRequest $request): HandlerResult
    {
        $rawIds = $request->payload['file_ids'] ?? null;
        $ids = [];

        if (! is_array($rawIds) || ! array_is_list($rawIds) || count($rawIds) > 200) {
            return $this->result([]);
        }
        foreach ($rawIds as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                return $this->result([]);
            }
            $ids[] = $id;
        }
        $grants = array_fill_keys($ids, false);
        $denied = fn (): HandlerResult => $this->result($grants);
        $account = $request->payload['actor_id'] ?? null;

        $scopeId = $request->scope['id'] ?? null;
        if (DB::transactionLevel() !== 0 || $request->caller->service !== 'community'
            || $request->scope['owner'] !== 'files' || $request->scope['type'] !== 'school'
            || ! is_string($scopeId) || preg_match(self::UUID, $scopeId) !== 1
            || $request->scope['purpose'] !== 'references.visibility'
            || $request->actorCredential === null || ! is_string($account)) {
            return $denied();
        }

        try {
            if (! $this->authenticated($request, $account)) {
                return $denied();
            }

            $result = $this->scopes->run(scopeType: 'school', scopeId: $scopeId, operation: function () use ($request, $ids, $grants, $account, $scopeId): HandlerResult {
                $files = File::query()->whereIn('id', $ids)->where('school_id', $scopeId)->get();
                $byId = [];
                foreach ($files as $file) {
                    if ($this->sameUuid($file->school_id, $scopeId)) {
                        $byId[strtolower((string) $file->id)] = $file;
                    }
                }
                foreach ($ids as $id) {
                    $file = $byId[strtolower($id)] ?? null;
                    if (! $file instanceof File) {
                        continue;
                    }
                    try {
                        $this->downloads->assertAllowed(file: $file, callerService: $request->caller->service,
                            accountId: $account, purpose: 'downloads.authorize',
                            expectedRevision: $file->version_number, scopeId: $scopeId);
                        $grants[$id] = true;
                    } catch (Throwable) {
                        // Missing, revoked, expired, unbound and unavailable references have the same public result.
                    }
                }

                return $this->result($grants);
            });

            return $this->authenticated($request, $account) ? $result : $denied();
        } catch (Throwable) {
            return $denied();
        }
    }

    /**
     * A fresh remote observation can change between calls.
     *
     * @phpstan-impure
     */
    private function authenticated(OperationRequest $request, string $account): bool
    {
        $identity = $this->wire->client('identity');

        if ($identity === null) {
            return false;
        }
        // Authenticate the caller's audience credential again at disclosure. No exchange or bytes grant is issued.
        $reply = $identity->call('identity.principals.validate', ['audience' => $request->caller->service], new CallContext(
            operationId: CallContext::uuid(), correlationId: CallContext::uuid(),
            scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
            actorCredential: $request->actorCredential,
        ));
        $data = $reply->data;
        $body = is_array($data) ? ($data['result'] ?? null) : null;

        return $reply->ok() && ! $reply->pending() && is_array($body) && ($body['account_id'] ?? null) === $account;
    }

    /** @param array<string, bool> $grants */
    private function result(array $grants): HandlerResult
    {
        $rows = [];
        foreach ($grants as $id => $visible) {
            $rows[] = ['file_id' => $id, 'visible' => $visible];
        }

        return new HandlerResult(['result' => ['grants' => $rows]]);
    }

    private function sameUuid(mixed $left, mixed $right): bool
    {
        return is_string($left) && is_string($right) && strtolower($left) === strtolower($right);
    }
}
