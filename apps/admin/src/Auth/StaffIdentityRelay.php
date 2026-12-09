<?php

declare(strict_types=1);

namespace App\Auth;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireConfigurationError;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Str;
use SensitiveParameter;

final readonly class StaffIdentityRelay
{
    public function __construct(private ContractCatalog $catalog, private ?ClientInterface $transport = null) {}

    public function sessionAccount(#[SensitiveParameter] string $cookie): string
    {
        try {
            $response = ($this->transport ?? new Client)->request('GET', $this->url('identity').'/identity/session', [
                'headers' => ['Accept' => 'application/json', 'Cookie' => $this->cookie($cookie)],
                'connect_timeout' => 0.5,
                'timeout' => 2.0,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException) {
            abort(503);
        }
        abort_if($response->getStatusCode() === 401, 401);
        abort_unless($response->getStatusCode() === 200, 503);
        $account = json_decode((string) $response->getBody(), true)['account_id'] ?? null;
        abort_unless(is_string($account) && Str::isUuid($account), 401);

        return $account;
    }

    /** @param list<string> $permissions */
    public function credential(
        Request $request,
        string $audience,
        ?string $schoolId,
        array $permissions,
    ): string {
        [$cookie, $csrf] = $request->attributes->get('admin.session');
        $correlation = $request->attributes->get('admin.correlation');
        $payload = ['audience' => $audience];
        if ($schoolId !== null) {
            $payload += ['school_id' => $schoolId, 'permissions' => $permissions];
        }

        // WireClient has no browser-session headers. Add just these two for this Identity call.
        $transport = new Client(['handler' => function ($outbound, array $options) use ($cookie, $csrf) {
            unset($options['handler']);

            return ($this->transport ?? new Client)->sendAsync(
                $outbound->withHeader('Cookie', $this->cookie($cookie))->withHeader('X-CSRF-TOKEN', $csrf),
                $options,
            );
        }]);
        $exchange = $this->client('identity', $transport)->call('identity.principals.exchange', $payload, new CallContext(
            CallContext::uuid(), $correlation,
            ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $schoolId, 'purpose' => 'principals.exchange'],
        ));
        abort_if(in_array($exchange->httpStatus, [401, 419], true), 401);
        if ($exchange->httpStatus === 403) {
            // Distinguish a session expiring during the exchange from a role denial.
            $this->sessionAccount($cookie);
            abort(403);
        }
        $issued = $this->facts($exchange);
        $credential = $issued['actor_credential'] ?? null;
        abort_unless(is_string($credential) && $credential !== '', 502);

        // Exchange and validation are live. A credential is used only for this downstream call.
        unset($payload['permissions']);
        $principal = $this->facts($this->call('identity.principals.validate', $payload, $correlation, 'platform', null, $credential));
        abort_unless(($principal['account_id'] ?? null) === $request->attributes->get('admin.account'), 403);
        if ($schoolId !== null) {
            abort_unless(($principal['credential_type'] ?? null) === 'school_source' && ($principal['school_id'] ?? null) === $schoolId, 403);
        }

        return $credential;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function call(
        string $operation, array $payload, string $correlation, string $type, ?string $id,
        #[SensitiveParameter] ?string $credential = null, ?string $operationId = null, ?int $revision = null,
    ): WireResult {
        [$owner, $purpose] = explode('.', $operation, 2);

        return $this->client($owner)->call($operation, $payload, new CallContext(
            $operationId ?? CallContext::uuid(), $correlation,
            ['type' => $type, 'owner' => $owner, 'id' => $id, 'purpose' => $purpose],
            actorCredential: $credential, expectedRevision: $revision,
        ));
    }

    /** @return array<string, mixed> */
    public function facts(WireResult $result): array
    {
        abort_unless($result->ok(), $this->status($result));
        $facts = $result->data['result'] ?? null;
        abort_if($result->pending() || ! is_array($facts), 502);

        return $facts;
    }

    public function forward(Request $request): JsonResponse
    {
        [$operation, $payload, $type, $id, $credential, $operationId, $revision] = $request->attributes->get('admin.call');
        $result = $this->call($operation, $payload, $request->attributes->get('admin.correlation'), $type, $id, $credential, $operationId, $revision);
        $headers = ['Cache-Control' => 'no-store'];
        if ($result->retryAfterSeconds !== null) {
            $headers['Retry-After'] = (string) $result->retryAfterSeconds;
        }

        return new JsonResponse($result->ok()
            ? ['operation_id' => $result->operationId, 'status' => $result->status, 'revision' => $result->revision, 'data' => $result->data]
            : ['operation_id' => $result->operationId, 'code' => $result->error?->value, 'outcome' => $result->outcome->value, 'retryable' => $result->retryable],
            $this->status($result), $headers);
    }

    private function status(WireResult $result): int
    {
        return $result->ok() ? ($result->httpStatus ?? 200) : ($result->error?->http() ?? ($result->error === ErrorCode::Timeout ? 504 : 502));
    }

    private function client(string $owner, ?ClientInterface $transport = null): WireClient
    {
        $secret = Env::get('ADMIN_'.strtoupper($owner).'_SERVICE_CREDENTIAL');
        abort_unless(is_string($secret) && preg_match('/^[!-~]{32,}$/D', $secret) === 1, 503);
        try {
            return new WireClient($this->catalog, new OwnerEndpoint('admin', $owner, $this->url($owner), $secret, app()->environment('testing')),
                http: $transport ?? $this->transport);
        } catch (WireConfigurationError) {
            abort(503);
        }
    }

    private function url(string $owner): string
    {
        $url = Env::get('ADMIN_'.strtoupper($owner).'_URL');
        $parts = is_string($url) ? parse_url($url) : false;
        abort_unless(is_array($parts) && isset($parts['host'])
            && ! isset($parts['query']) && ! isset($parts['fragment']) && ! isset($parts['user']) && ! isset($parts['pass'])
            && in_array($parts['path'] ?? '', ['', '/'], true)
            && (($parts['scheme'] ?? null) === 'https' || (app()->environment('testing')
                && ($parts['scheme'] ?? null) === 'http' && ($parts['host'] ?? null) === '127.0.0.1')), 503);

        return rtrim((string) $url, '/');
    }

    private function cookie(#[SensitiveParameter] string $cookie): string
    {
        return 'identity_session='.rawurlencode($cookie);
    }
}
