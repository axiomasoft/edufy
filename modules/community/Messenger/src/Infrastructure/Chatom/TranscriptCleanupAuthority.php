<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenToolsPlatform\Core\Security\HostIdentity;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Platform\TranscriptCleanupGrantReader;

/** Separate Platform-issued execution identity. It never authenticates a transcript reader or assistant.
 * @phpstan-type CleanupPayload array{id:string,hash:string,classification:string,purpose:string,retention_until:string,copies_hash:string}
 * @phpstan-type CleanupJob array{tenant:string,session:string,source:string,watermark:positive-int,dependency:string,operation:string,hash:string,store:string,payloads:non-empty-list<CleanupPayload>}
 */
final readonly class TranscriptCleanupAuthority implements HostAuthorization
{
    public function __construct(private TenantContext $tenant, private TranscriptCleanupGrantReader $platform,
        private string $school, private string $grant, private string $token, private string $jobHash) {}

    /** @return CleanupJob Current exact grant metadata, no copy bytes or decryption keys. */
    public function current(): array
    {
        $scope = $this->tenant->key();

        if (DB::transactionLevel() !== 0 || $scope->type !== 'school' || $scope->id !== $this->school
            || config('messenger.chatom.cleanup.enabled') !== true) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        $result = $this->platform->current($this->grant, $this->token, $this->jobHash);
        $job = $result['job'] ?? null;
        $this->tenant->assertKey($scope);

        if (! is_array($job)
            || ($result['id'] ?? null) !== $this->grant || ($result['job_hash'] ?? null) !== $this->jobHash
            || ($result['policy'] ?? null) !== 'chatom.technical-retention.v1'
            || ($job['tenant'] ?? null) !== 'school-'.$this->school || BridgeKeys::hash($job) !== $this->jobHash) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        $this->validate($job);

        return $job;
    }

    /** Defense at the owner protocol boundary.
     * @param  array<array-key,mixed>  $job
     *
     * @phpstan-assert CleanupJob $job */
    private function validate(array $job): void
    {
        foreach (['tenant', 'session', 'source', 'dependency', 'operation', 'hash', 'store'] as $key) {
            if (! is_string($job[$key] ?? null) || $job[$key] === '') {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
        }

        if (! is_int($job['watermark'] ?? null) || $job['watermark'] < 1 || ! is_array($job['payloads'] ?? null)
            || ! array_is_list($job['payloads']) || $job['payloads'] === [] || count($job['payloads']) > 1000
            || ! in_array($job['dependency'], ['source', 'context', 'temporary-payloads'], true)) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        foreach ($job['payloads'] as $payload) {
            if (! is_array($payload)) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
            foreach (['id', 'hash', 'classification', 'purpose', 'retention_until', 'copies_hash'] as $key) {
                if (! is_string($payload[$key] ?? null) || $payload[$key] === '') {
                    throw new ContractViolation(ErrorCode::AccessDenied);
                }
            }

            if (! in_array([$payload['classification'], $payload['purpose']],
                [['private-invocation', 'chatom.intake'], ['visible-response', 'chatom.delivery']], true)) {
                throw new ContractViolation(ErrorCode::AccessDenied);
            }
        }
    }

    public function authorize(SessionId $session, string $purpose): HostIdentity
    {
        $job = $this->current();

        if ($session->tenant->value !== $job['tenant'] || $session->value !== $job['session']
            || ! in_array($purpose, array_column($job['payloads'], 'purpose'), true)) {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }
        $tenant = new TenantId($job['tenant']);

        return new HostIdentity($tenant, new Ref($tenant, 'job:platform:'.$this->grant), null,
            new Ref($tenant, 'chatom:cleanup:grant:'.$this->grant), 'chatom.technical-retention.v1');
    }
}
