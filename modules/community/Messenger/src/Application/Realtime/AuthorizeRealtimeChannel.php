<?php

declare(strict_types=1);

namespace Messenger\Application\Realtime;

use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use Messenger\Application\Ports\School\SchoolMembershipReader;

final readonly class AuthorizeRealtimeChannel
{
    public function __construct(
        private PrincipalDirectory $principals,
        private TenantContext $tenant,
        private SchoolMembershipReader $schools,
    ) {}

    /**
     * @param  Closure(string, ?string): bool  $canSubscribe
     * @return array{auth: string, channel_data?: string}
     */
    public function authorize(TenantKey $scope, string $tenantKey, string $credential, string $socketId, string $channel, Closure $canSubscribe): array
    {
        $tenantName = $scope->type.':'.($scope->id ?? 'installation');
        if ($tenantKey !== $tenantName) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $principal = $this->principals->validate($credential, 'community');
        if ($principal === null || ($principal['audience'] ?? null) !== 'community'
            || ! Str::isUuid($principal['account_id'] ?? '') || new DateTimeImmutable($principal['expires_at']) <= now()) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $accountId = $principal['account_id'];
        $allowed = $this->tenant->runFor($scope, fn (): bool => ($scope->id === null || $this->schools->inSchool($accountId, $scope->id)->hasMembership())
            && $canSubscribe($accountId, $scope->id));
        if (! $allowed) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $key = config('broadcasting.connections.reverb.key');
        $secret = config('broadcasting.connections.reverb.secret');
        if (! is_string($key) || $key === '' || ! is_string($secret) || $secret === '') {
            throw new WireException(ErrorCode::Unavailable);
        }

        $presence = str_starts_with($channel, 'presence-');
        $data = $presence ? json_encode(['user_id' => $accountId], JSON_THROW_ON_ERROR) : null;
        $signed = $socketId.':'.$channel.($data === null ? '' : ':'.$data);
        $auth = ['auth' => $key.':'.hash_hmac('sha256', $signed, $secret)];

        return $data === null ? $auth : $auth + ['channel_data' => $data];
    }
}
