<?php

declare(strict_types=1);

namespace Edufy\Runtime\Auth;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Resolves a principal from an actor credential. With no directory, or when the owner
 * cannot be reached, this fails closed. It never falls back to a guest.
 */
final class OnlinePrincipalResolver implements PrincipalResolver
{
    public function __construct(private readonly Application $app) {}

    public function resolve(): ?PrincipalUser
    {
        if (! $this->app->bound(PrincipalDirectory::class)) {
            throw new CapabilityUnavailable('identity.principal.validate', 'identity', 'identity_unreachable');
        }
        $credential = $this->credential();
        if ($credential === null) {
            return null;
        }
        $audience = (string) $this->app->make('config')->get('auth.principal_audience', $this->app->make(ServiceIdentity::class)->id);
        try {
            $facts = $this->app->make(PrincipalDirectory::class)->validate($credential, $audience);
        } catch (CapabilityUnavailable $e) {
            throw $e;
        } catch (Throwable) {
            throw new CapabilityUnavailable('identity.principal.validate', 'identity', 'identity_unreachable');
        }
        if ($facts === null) {
            return null;
        }

        return new PrincipalUser(
            id: $facts['account_id'],
            audience: $facts['audience'],
            sessionRevision: $facts['session_revision'],
            principalRevision: $facts['principal_revision'],
            expiresAt: $facts['expires_at'],
            scope: [
                'type' => 'audience',
                'owner' => $facts['audience'],
                'id' => null,
                'purpose' => 'principal',
            ],
        );
    }

    private function credential(): ?string
    {
        if (! $this->app->bound('request')) {
            return null;
        }
        $header = $this->app->make('request')->headers->get('X-Actor-Credential');

        return is_string($header) && $header !== '' ? $header : null;
    }
}
