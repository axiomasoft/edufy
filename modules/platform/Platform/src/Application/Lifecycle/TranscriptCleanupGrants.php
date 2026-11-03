<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Domain\Models\TranscriptCleanupGrant;

/** Execution authority only for exact registered technical copies. Never a read/key/backup/hold-release grant.
 * @phpstan-type CleanupPayload array{id:string,hash:string,classification:string,purpose:string,retention_until:string,copies_hash:string}
 * @phpstan-type CleanupJob array{tenant:string,session:string,source:string,watermark:positive-int,dependency:string,operation:string,hash:string,store:string,payloads:non-empty-list<CleanupPayload>}
 */
final readonly class TranscriptCleanupGrants
{
    public const string POLICY = 'chatom.technical-retention.v1';

    public function __construct(private TenantContext $tenant) {}

    /** Owning operator API, deliberately unavailable over HTTP. The caller must securely deliver the returned token.
     * @param array<array-key,mixed> $job
     * @return array{id:string,token:string,job_hash:string,expires_at:string} */
    public function issue(array $job, int $seconds = 300): array
    {
        $school = $this->school();
        $this->validate($job, $school);
        foreach ($job['payloads'] as &$payload) {
            $retainedUntil = new DateTimeImmutable($payload['retention_until']);
            $payload['retention_until'] = $retainedUntil->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        }
        unset($payload);

        if ($seconds < 1 || $seconds > 300) {
            throw new WireException(ErrorCode::Invalid);
        }
        $id = (string) Str::uuid7();
        $token = bin2hex(random_bytes(32));
        $hash = self::hash($job);
        $expires = now()->addSeconds($seconds);
        TranscriptCleanupGrant::query()->create(['id' => $id, 'school_id' => $school,
            'token_hash' => hash('sha256', $token), 'job_hash' => $hash, 'job' => $job,
            'policy' => self::POLICY, 'created_at' => now(), 'expires_at' => $expires]);

        return ['id' => $id, 'token' => $token, 'job_hash' => $hash, 'expires_at' => $expires->toIso8601String()];
    }

    /** Current owner decision. The service bearer, source ID and human membership cannot replace this token.
     * @return array{id:string,job_hash:string,policy:string,job:array<string,mixed>} */
    public function current(string $id, string $token, string $jobHash): array
    {
        $school = $this->school();

        if (! Str::isUuid($id) || strtolower($id) !== $id || preg_match('/\A[0-9a-f]{64}\z/D', $token) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/D', $jobHash) !== 1) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $row = TranscriptCleanupGrant::query()->where('school_id', $school)->whereKey($id)->first();

        if ($row === null || $row->revoked_at !== null || $row->expires_at <= new DateTimeImmutable
            || $row->policy !== self::POLICY || ! hash_equals($row->token_hash, hash('sha256', $token))
            || ! hash_equals($row->job_hash, $jobHash)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $job = $row->job;
        $this->validate($job, $school);

        if (! hash_equals($jobHash, self::hash($job))) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return ['id' => $id, 'job_hash' => $jobHash, 'policy' => self::POLICY, 'job' => $job];
    }

    /** Canonical metadata digest, stable across JSONB round trips.
     * @param array<string,mixed> $job */
    public static function hash(array $job): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }

            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($canonical, $value);
        };

        return hash('sha256', json_encode($canonical($job), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function revoke(string $id): void
    {
        $school = $this->school();
        TranscriptCleanupGrant::query()->where('school_id', $school)->whereKey($id)
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    private function school(): string
    {
        $scope = $this->tenant->key();

        if (config('platform.transcript_cleanup.enabled') !== true || DB::transactionLevel() !== 0
            || $scope->type !== 'school' || $scope->id === null || ! Str::isUuid($scope->id) || strtolower($scope->id) !== $scope->id) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $scope->id;
    }

    /** @param array<array-key,mixed> $job
     * @phpstan-assert CleanupJob $job */
    private function validate(array $job, string $school): void
    {
        $keys = ['tenant', 'session', 'source', 'watermark', 'dependency', 'operation', 'hash', 'store', 'payloads'];

        if (count($job) !== count($keys) || array_diff($keys, array_keys($job)) !== []
            || $job['tenant'] !== 'school-'.$school || ! is_string($job['session'])
            || ! str_starts_with($job['session'], 'edufy:chatom:channel:')
            || ! Str::isUuid(substr($job['session'], strlen('edufy:chatom:channel:')))
            || ! is_string($job['source']) || preg_match('/\Achatom:source:[0-9a-f]{64}\z/D', $job['source']) !== 1
            || ! is_int($job['watermark']) || $job['watermark'] < 1
            || ! in_array($job['dependency'], ['source', 'context', 'temporary-payloads'], true)
            || ! is_string($job['operation']) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/D', $job['operation']) !== 1
            || ! is_string($job['hash']) || preg_match('/\Asha-256:[0-9a-f]{64}\z/D', $job['hash']) !== 1
            || ! is_string($job['store']) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/D', $job['store']) !== 1
            || ! is_array($job['payloads']) || ! array_is_list($job['payloads']) || count($job['payloads']) < 1 || count($job['payloads']) > 1000) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $seen = [];
        foreach ($job['payloads'] as $payload) {
            if (! is_array($payload) || count($payload) !== 6
                || array_diff(['id', 'hash', 'classification', 'purpose', 'retention_until', 'copies_hash'], array_keys($payload)) !== []
                || ! is_string($payload['id']) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,255}\z/D', $payload['id']) !== 1
                || isset($seen[$payload['id']]) || ! is_string($payload['hash']) || preg_match('/\Asha-256:[0-9a-f]{64}\z/D', $payload['hash']) !== 1
                || ! in_array([$payload['classification'], $payload['purpose']],
                    [['private-invocation', 'chatom.intake'], ['visible-response', 'chatom.delivery']], true)
                || ! is_string($payload['retention_until']) || ! is_string($payload['copies_hash'])
                || preg_match('/\A[0-9a-f]{64}\z/D', $payload['copies_hash']) !== 1) {
                throw new WireException(ErrorCode::Forbidden);
            }
            new DateTimeImmutable($payload['retention_until']);
            $seen[$payload['id']] = true;
        }
    }
}
