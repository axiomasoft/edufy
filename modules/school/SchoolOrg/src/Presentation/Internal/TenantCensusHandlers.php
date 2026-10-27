<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\School;

/** A generation is a point-in-time census, never permission to execute lifecycle effects. */
final readonly class TenantCensusHandlers
{
    private const string DOMAIN = 'school.tenants.census:v1';

    public function __construct(private TenantContext $tenant) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $grants = config('school.wire.tenant_census_machine_grants.platform', []);
        if ($request->caller->service !== 'platform' || $request->actorCredential !== null
            || $request->scope['type'] !== 'platform' || $request->scope['owner'] !== 'school'
            || $request->scope['id'] !== null || $request->scope['purpose'] !== 'tenants.census'
            || ! is_array($grants) || ! in_array('school', $grants, true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        // An outer snapshot could hide a committed school mutation, even on final-proof validation.
        if (DB::transactionLevel() !== 0) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'school.census_outer_transaction']]);
        }
        $key = config('app.key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'school.census_signing_unavailable']]);
        }
        $cursor = $request->payload['cursor'];
        $state = $cursor === null ? null : $this->decode($cursor, $key);
        if ($state !== null && ($state['caller'] !== $request->caller->service || $state['limit'] !== $request->payload['limit'])) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'school.census_cursor_binding']]);
        }

        return $this->tenant->runFor(TenantKey::platform(), fn (): HandlerResult => DB::transaction(function () use ($request, $key, $state): HandlerResult {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            DB::statement("SET LOCAL lock_timeout = '1s'");
            DB::statement("SET LOCAL statement_timeout = '3s'");
            // Writers take the conflicting row lock before changing org_schools and keep it until commit.
            $generation = DB::selectOne('SELECT generation FROM org_school_census_generation WHERE singleton FOR SHARE NOWAIT')?->generation;
            if (! is_string($generation)) {
                throw new WireException(ErrorCode::Unavailable, [['reason' => 'school.census_generation_unavailable']]);
            }
            if ($state !== null && $state['generation'] !== $generation) {
                throw new WireException(ErrorCode::Conflict, [['reason' => 'school.census_stale_restart']]);
            }
            $state ??= [
                'v' => 1, 'caller' => $request->caller->service, 'census_id' => $request->operationId,
                'generation' => $generation, 'limit' => $request->payload['limit'], 'after_id' => null,
                'count' => 0, 'digest' => hash('sha256', self::DOMAIN), 'complete' => false,
            ];
            $page = [];
            if ($state['complete']) {
                // A retained proof cannot turn an unavailable owner source into a successful validation.
                School::query()->limit(1)->exists();
            } else {
                $rows = School::query()->when($state['after_id'] !== null, fn ($query) => $query->where('id', '>', $state['after_id']))
                    ->orderBy('id')->limit($state['limit'] + 1)->get(['id', 'is_active']);
                $state['complete'] = $rows->count() <= $state['limit'];
                foreach ($rows->take($state['limit']) as $row) {
                    $page[] = ['id' => $row->id, 'is_active' => $row->is_active];
                    $state['after_id'] = $row->id;
                    $state['count']++;
                    $state['digest'] = hash('sha256', $state['digest'].':'.$row->id.':'.($row->is_active ? '1' : '0'));
                }
            }
            $proof = $this->encode($state, $key);

            return new HandlerResult(['result' => [
                'tenants' => $page, 'census_id' => $state['census_id'], 'generation' => $generation,
                'count' => $state['count'], 'digest' => $state['digest'], 'complete' => $state['complete'],
                'next_cursor' => $state['complete'] ? null : $proof, 'proof' => $proof,
            ]]);
        }));
    }

    private function encode(array $state, string $key): string
    {
        $body = rtrim(strtr(base64_encode(json_encode($state, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $body.'.'.hash_hmac('sha256', self::DOMAIN.':'.$body, $key);
    }

    private function decode(string $cursor, string $key): array
    {
        $parts = explode('.', $cursor);
        if (count($parts) !== 2 || ! hash_equals(hash_hmac('sha256', self::DOMAIN.':'.$parts[0], $key), $parts[1])) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'school.census_cursor_invalid']]);
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $state = $json === false ? null : json_decode($json, true);
        if (! is_array($state) || ($state['v'] ?? null) !== 1) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'school.census_cursor_invalid']]);
        }

        return $state;
    }
}
