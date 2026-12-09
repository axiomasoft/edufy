<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Auth\StaffIdentityRelay;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;

final class AdminBffAuthorizationAndRelayTest extends ServiceTestCase
{
    private const ACTOR = '01920000-0000-7000-8000-000000000001';

    private const SCHOOL = '01920000-0000-7000-8000-000000000002';

    private const FOREIGN = '01920000-0000-7000-8000-000000000003';

    private const MINISTRY = '01920000-0000-7000-8000-000000000004';

    private const CSRF = 'strictBrowserCsrf';

    private const COOKIE = 'encryptedIdentitySession';

    private ContractCatalog $catalog;

    private array $exchanges = [];

    private array $owners = [];

    private array $credentials = [];

    private array $priorEnvironment = [];

    private bool $session = true;

    private bool $platform = true;

    private bool $schoolStaff = true;

    private ?array $schoolPermissions = null;

    private bool $jurisdiction = true;

    private ?string $substituteCredential = null;

    private bool $revokeBeforeOwner = false;

    private array $ownerRequest = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['identity', 'commerce', 'files', 'ai', 'moderation', 'community', 'government'] as $owner) {
            $name = 'ADMIN_'.strtoupper($owner);
            foreach (['_URL' => 'https://'.$owner.'.test', '_SERVICE_CREDENTIAL' => str_repeat($owner, 16)] as $suffix => $value) {
                $key = $name.$suffix;
                $this->priorEnvironment[$key] = getenv($key);
                putenv($key.'='.$value);
            }
        }
        $this->catalog = $this->app->make(ContractCatalog::class);
        $this->app->instance(StaffIdentityRelay::class, new StaffIdentityRelay($this->catalog, new Client(['handler' => $this->ownerDouble(...)])));
        $this->withCredentials()->withUnencryptedCookie('identity_session', self::COOKIE)->withHeader('X-CSRF-TOKEN', self::CSRF);
    }

    protected function tearDown(): void
    {
        foreach ($this->priorEnvironment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        parent::tearDown();
    }

    public function test_platform_operations_use_separately_exchanged_and_validated_owner_credentials(): void
    {
        $cases = [
            ['GET', 'controllm/rate-cards', 'ai.controllm.rate_cards.list'],
            ['POST', 'controllm/rate-cards', 'ai.controllm.rate_cards.upsert'],
            ['POST', 'controllm/credit-policies', 'commerce.credit_policies.manage'],
            ['GET', 'ai/reconciliations', 'ai.controllm.reconciliations.list'],
            ['POST', 'controllm/reconciliations', 'ai.controllm.reconciliations.resolve'],
            ['GET', 'vault/nodes', 'files.drive.nodes.list'],
            ['POST', 'vault/documents', 'files.documents.store_immutable'],
            ['POST', 'vault/read-grant', 'files.documents.issue_read_grant'],
            ['POST', 'vault/legal-holds', 'files.documents.apply_legal_hold'],
            ['GET', 'vault/verify', 'files.documents.verify_integrity'],
            ['POST', 'vault/crm-folder', 'files.crm_vault.ensure_folder'],
            ['POST', 'realtime/auth', 'community.realtime.authorize_channel'],
            ['GET', 'community/moderation-queue', 'moderation.queue.list'],
        ];
        foreach ($cases as [$method, $path, $operation]) {
            $this->relay($method, $path, $operation)->assertOk();
            $owner = explode('.', $operation, 2)[0];
            self::assertSame(['audience' => $owner], end($this->exchanges)['payload']);
            self::assertSame($operation, end($this->owners));
        }

        $this->platform = false;
        $this->relay('GET', 'controllm/rate-cards', 'ai.controllm.rate_cards.list')->assertForbidden();
        self::assertCount(count($cases), $this->owners);
    }

    public function test_consent_and_credit_policy_get_routes_only_relay_reads(): void
    {
        $base = '/admin-api/v1/';
        $consent = 'tariffs/overage-consents?scope_type=school&scope_id='.self::SCHOOL;
        $policy = 'controllm/credit-policies?plan_version_id='.self::FOREIGN;
        $this->getJson($base.$consent)->assertOk();
        self::assertSame(['action' => 'read', 'feature_key' => 'ai.credits'], $this->ownerRequest['payload']);
        self::assertSame(['app.admin.tariffs.read'], end($this->exchanges)['payload']['permissions']);
        $this->getJson($base.$policy)->assertOk();
        self::assertSame('read', $this->ownerRequest['payload']['action']);
        self::assertSame(self::FOREIGN, $this->ownerRequest['payload']['plan_version_id']);
        $this->getJson($base.$consent.'&action=revoke')->assertUnprocessable();
        $this->getJson($base.$policy.'&action=set_rate_card')->assertUnprocessable();
        $this->platform = false;
        $this->getJson($base.$policy)->assertForbidden();
        self::assertSame(['commerce.overage_consents.manage', 'commerce.credit_policies.manage'], $this->owners);
    }

    public function test_session_and_csrf_fail_before_forwarding(): void
    {
        $path = '/admin-api/v1/controllm/rate-cards?limit=1';
        $this->withUnencryptedCookie('identity_session', '')->getJson($path)->assertUnauthorized();
        $this->withUnencryptedCookie('identity_session', self::COOKIE);
        $this->session = false;
        $this->getJson($path)->assertUnauthorized();
        $this->session = true;
        $this->withHeader('X-CSRF-TOKEN', 'wrong')->getJson($path)->assertUnauthorized();
        self::assertSame([], $this->owners);
    }

    public function test_cross_audience_substitution_is_rejected_by_the_receiving_owner_double(): void
    {
        $this->relay('POST', 'controllm/credit-policies', 'commerce.credit_policies.manage')->assertOk();
        $this->substituteCredential = array_key_last($this->credentials);
        foreach ([
            ['vault/nodes', 'files.drive.nodes.list'], ['community/moderation-queue', 'moderation.queue.list'],
            ['controllm/rate-cards', 'ai.controllm.rate_cards.list'],
        ] as [$path, $operation]) {
            $this->relay('GET', $path, $operation)->assertForbidden();
        }
    }

    public function test_school_permission_and_jurisdiction_are_checked_again_on_each_request(): void
    {
        $this->platform = false;
        $this->relay('GET', 'vault/nodes', 'files.drive.nodes.list', 'school', self::SCHOOL)->assertOk();
        self::assertSame(['audience' => 'files', 'school_id' => self::SCHOOL, 'permissions' => ['app.admin.documents.read']], end($this->exchanges)['payload']);
        self::assertSame(['type' => 'school', 'owner' => 'identity', 'id' => self::SCHOOL, 'purpose' => 'principals.exchange'], end($this->exchanges)['scope']);
        foreach ([
            ['GET', 'vault/nodes', 'files.drive.nodes.list'], ['POST', 'vault/crm-folder', 'files.crm_vault.ensure_folder'],
            ['GET', 'commerz/school-portal', 'commerce.storefront.catalog'], ['POST', 'tariffs/sublimits', 'commerce.quota.delegations.sublimit'],
        ] as [$method, $path, $operation]) {
            $this->relay($method, $path, $operation, 'school', self::FOREIGN)->assertForbidden();
        }
        $this->schoolStaff = false;
        $this->relay('GET', 'vault/nodes', 'files.drive.nodes.list', 'school', self::SCHOOL)->assertForbidden();

        config()->set('admin.ministry_grants', [self::ACTOR => [self::MINISTRY]]);
        $this->relay('POST', 'tariffs/sublimits', 'commerce.quota.delegations.sublimit', 'ministry', self::MINISTRY)->assertOk();
        $response = $this->relay('GET', 'controllm/spend-analytics', 'ai.controllm.spend.read', 'ministry', self::MINISTRY)->assertOk();
        self::assertSame(['school_id', 'settled_credits_minor'], array_keys($response->json('data.result')));
        self::assertSame(['type' => 'ministry', 'owner' => 'ai', 'id' => self::MINISTRY, 'purpose' => 'controllm.spend.read'], $this->ownerRequest['scope']);
        self::assertSame(self::SCHOOL, $this->ownerRequest['payload']['school_id']);
        $this->relay('GET', 'controllm/spend-analytics', 'ai.controllm.spend.read', 'ministry', self::MINISTRY, ['school_id' => null])->assertUnprocessable();
        $this->relay('POST', 'tariffs/sublimits', 'commerce.quota.delegations.sublimit', 'ministry', self::FOREIGN)->assertForbidden();
        $this->relay('POST', 'controllm/rate-cards', 'ai.controllm.rate_cards.upsert', 'platform')->assertForbidden();
        $this->jurisdiction = false;
        $this->relay('GET', 'controllm/spend-analytics', 'ai.controllm.spend.read', 'ministry', self::MINISTRY)->assertForbidden();
        $this->relay('POST', 'tariffs/sublimits', 'commerce.quota.delegations.sublimit', 'ministry', self::MINISTRY)->assertForbidden();
        config()->set('admin.ministry_grants', []);
        $this->relay('POST', 'tariffs/sublimits', 'commerce.quota.delegations.sublimit', 'ministry', self::MINISTRY)->assertForbidden();
    }

    public function test_school_ai_reconciliation_reads_bind_the_school_and_keep_commands_platform_only(): void
    {
        $this->platform = false;
        foreach (['ai/reconciliations', 'controllm/reconciliations'] as $path) {
            $this->relay('GET', $path, 'ai.controllm.reconciliations.list', 'school', self::SCHOOL, ['school_id' => null])->assertOk();
            self::assertSame(self::SCHOOL, $this->ownerRequest['payload']['school_id']);
            self::assertSame(['audience' => 'ai', 'school_id' => self::SCHOOL, 'permissions' => ['app.admin.ai.read']], end($this->exchanges)['payload']);
            $this->relay('GET', $path, 'ai.controllm.reconciliations.list', 'school', self::SCHOOL, ['school_id' => self::FOREIGN])->assertForbidden();
            $this->relay('POST', $path, 'ai.controllm.reconciliations.resolve', 'school', self::SCHOOL)->assertForbidden();
        }
    }

    public function test_school_ledger_rejects_cross_audience_and_revoked_credentials_at_the_owner(): void
    {
        $this->relay('GET', 'vault/nodes', 'files.drive.nodes.list', 'school', self::SCHOOL)->assertOk();
        $otherAudience = array_key_last($this->credentials);
        $operation = 'commerce.ledger.read';
        $this->relay('GET', 'billing/payments', $operation, 'school', self::SCHOOL)->assertOk();
        self::assertSame(['audience' => 'commerce', 'school_id' => self::SCHOOL, 'permissions' => ['app.admin.billing.read']], end($this->exchanges)['payload']);
        self::assertNotSame(self::ACTOR, $this->ownerRequest['payload']['account_id']);

        $this->substituteCredential = $otherAudience;
        $this->relay('GET', 'billing/payments', $operation, 'school', self::SCHOOL)->assertForbidden();
        $this->substituteCredential = null;
        $this->revokeBeforeOwner = true;
        $this->relay('GET', 'billing/reconciliations', $operation, 'school', self::SCHOOL)->assertForbidden();
        self::assertSame($operation, end($this->owners));
    }

    public function test_crm_vault_aliases_require_crm_read_and_use_the_canonical_wire_profile(): void
    {
        $operation = 'files.drive.nodes.list';
        foreach (['crm-school-vault', 'crm_school_vault'] as $profile) {
            $this->schoolPermissions = ['app.admin.documents.read'];
            $this->relay('GET', 'vault/nodes', $operation, 'school', self::SCHOOL, ['drive_profile' => $profile])->assertForbidden();
            $this->schoolPermissions = ['app.admin.crm.read'];
            $this->relay('GET', 'vault/nodes', $operation, 'school', self::SCHOOL, ['drive_profile' => $profile])->assertOk();
            self::assertSame(['app.admin.crm.read'], end($this->exchanges)['payload']['permissions']);
            self::assertSame('crm-school-vault', $this->ownerRequest['payload']['drive_profile']);
        }
        $this->schoolPermissions = ['app.admin.crm.manage'];
        $this->relay('POST', 'vault/crm-folder', 'files.crm_vault.ensure_folder', 'school', self::SCHOOL)->assertOk();
        self::assertSame(['app.admin.crm.manage'], end($this->exchanges)['payload']['permissions']);
    }

    public function test_payment_reconciliation_relays_school_and_ministry_scope(): void
    {
        config()->set('admin.ministry_grants', [self::ACTOR => [self::MINISTRY]]);
        $operation = 'commerce.payments.reconcile';
        foreach (['school' => self::SCHOOL, 'ministry' => self::MINISTRY] as $scope => $id) {
            $this->relay('POST', 'billing/reconciliations', $operation, $scope, $id)->assertOk();
            self::assertSame(['type' => $scope, 'owner' => 'commerce', 'id' => $id, 'purpose' => 'payments.reconcile'], $this->ownerRequest['scope']);
        }
        $this->relay('POST', 'billing/reconciliations', $operation)->assertForbidden();
        $this->platform = false;
        foreach (['school' => self::SCHOOL, 'ministry' => self::MINISTRY] as $scope => $id) {
            $this->relay('POST', 'billing/reconciliations', $operation, $scope, $id)->assertForbidden();
        }
        self::assertCount(2, $this->owners);
    }

    public function test_community_visibility_relays_the_authenticated_viewer_and_school_scope(): void
    {
        $operation = 'community.visibility.check';
        foreach (['community/visibility', 'community/surfaces'] as $path) {
            $this->relay('POST', $path, $operation, 'school', self::SCHOOL)->assertOk()->assertJsonPath('data.result.visible', true);
            self::assertSame(['audience' => 'community', 'school_id' => self::SCHOOL, 'permissions' => ['app.admin.moderation.manage']], end($this->exchanges)['payload']);
            self::assertSame(self::ACTOR, $this->ownerRequest['payload']['account_id']);
            self::assertSame('visibility.check', $this->ownerRequest['scope']['purpose']);
            $this->relay('POST', $path, $operation, 'school', self::SCHOOL, ['account_id' => self::FOREIGN])->assertForbidden();
        }
        $this->relay('POST', 'community/visibility', $operation)->assertOk();
        self::assertSame(self::SCHOOL, $this->ownerRequest['scope']['id']);
    }

    private function relay(string $method, string $path, string $operation, string $type = 'platform', ?string $id = null, array $overrides = []): TestResponse
    {
        $example = $this->catalog->operation($operation)->examples['request'];
        $payload = (array) $example->payload;
        foreach (['actor_id', 'viewer_id', 'account_id'] as $field) {
            if (isset($payload[$field]) && $operation !== 'commerce.ledger.read') {
                $payload[$field] = self::ACTOR;
            }
        }
        if (array_key_exists('school_id', $payload)) {
            if ($operation === 'moderation.queue.list') {
                $payload['school_id'] = $type === 'school' ? $id : null;
            } elseif ($type !== 'platform') {
                $payload['school_id'] = $type === 'school' ? $id : self::SCHOOL;
            }
        }
        $targetSchool = $type === 'platform' && (str_starts_with($operation, 'files.') || $operation === 'community.visibility.check') ? self::SCHOOL : null;
        $payload = array_replace($payload, $overrides);
        $input = ['scope_type' => $type, 'scope_id' => $id, 'target_school_id' => $targetSchool,
            'payload' => $payload, 'expected_revision' => $example->expected_revision ?? null];

        return $method === 'GET'
            ? $this->getJson('/admin-api/v1/'.$path.'?'.http_build_query(['scope_type' => $type, 'scope_id' => $id, 'target_school_id' => $targetSchool, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR)]))
            : $this->json($method, '/admin-api/v1/'.$path, $input);
    }

    private function ownerDouble(RequestInterface $request): PromiseInterface
    {
        $owner = explode('.', $request->getUri()->getHost(), 2)[0];
        $path = $request->getUri()->getPath();
        if ($path === '/identity/session') {
            self::assertSame('identity_session='.self::COOKIE, $request->getHeaderLine('Cookie'));

            return Create::promiseFor(new Response($this->session ? 200 : 401, [], json_encode(['account_id' => self::ACTOR], JSON_THROW_ON_ERROR)));
        }

        $operation = $this->catalog->byPath($owner, $path);
        self::assertNotNull($operation);
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $payload = $body['payload'];
        $result = match ($operation->id) {
            'identity.principals.exchange' => $this->exchangeDouble($request, $body),
            'identity.principals.validate' => $this->validateDouble($body),
            'identity.global_grants.evaluate' => ['allowed' => $this->platform, 'basis' => $this->platform ? 'platform_admin' : null, 'decision_version' => '1'],
            'government.jurisdictions.read' => ['authority_id' => $this->jurisdiction && $payload['school_id'] === self::SCHOOL ? self::MINISTRY : null, 'revision' => 1],
            default => null,
        };
        if (is_int($result)) {
            return Create::promiseFor(new Response($result));
        }
        $reply = clone $operation->examples['response'];
        $reply->operation_id = $body['operation_id'];
        if ($result !== null) {
            $reply->data = ['result' => $result];
        } else {
            self::assertFalse($request->hasHeader('Cookie'));
            self::assertFalse($request->hasHeader('X-CSRF-TOKEN'));
            $this->owners[] = $operation->id;
            $this->ownerRequest = $body;
            if ($owner === 'files') {
                self::assertSame('school', $body['scope']['type']);
                self::assertSame(self::SCHOOL, $body['scope']['id']);
            }
            $credential = $this->substituteCredential ?? $body['actor_credential'];
            if ($this->revokeBeforeOwner) {
                unset($this->credentials[$credential]);
            }
            $facts = $this->validateDouble(['payload' => ['audience' => $owner], 'actor_credential' => $credential]);
            if ($facts === 403) {
                return Create::promiseFor(new Response(403));
            }
        }

        return Create::promiseFor(new Response($operation->successStatus, [], json_encode($reply, JSON_THROW_ON_ERROR)));
    }

    private function exchangeDouble(RequestInterface $request, array $body): array|int
    {
        self::assertSame('identity_session='.self::COOKIE, $request->getHeaderLine('Cookie'));
        self::assertSame('Bearer '.str_repeat('identity', 16), $request->getHeaderLine('Authorization'));
        if ($request->getHeaderLine('X-CSRF-TOKEN') !== self::CSRF) {
            return 419;
        }
        $payload = $body['payload'];
        self::assertIsString($payload['audience']);
        self::assertNull($body['actor_credential']);
        self::assertSame('principals.exchange', $body['scope']['purpose']);
        if (isset($payload['school_id']) && (! $this->schoolStaff || $payload['school_id'] !== self::SCHOOL
            || ($this->schoolPermissions !== null && array_diff($payload['permissions'], $this->schoolPermissions) !== []))) {
            return 403;
        }
        $this->exchanges[] = $body;
        $credential = 'issued-for-'.$payload['audience'].'-'.count($this->exchanges);
        $this->credentials[$credential] = $payload;

        return ['actor_credential' => $credential, 'expires_at' => '2030-01-01T00:00:00Z'];
    }

    private function validateDouble(array $body): array|int
    {
        $payload = $body['payload'];
        $issued = $this->credentials[$body['actor_credential']] ?? [];
        if (($issued['audience'] ?? null) !== $payload['audience']
            || (isset($payload['school_id']) && ($issued['school_id'] ?? null) !== $payload['school_id'])) {
            return 403;
        }
        $result = ['account_id' => self::ACTOR, 'session_revision' => 1, 'principal_revision' => 1, 'expires_at' => '2030-01-01T00:00:00Z'];
        if (isset($issued['school_id'])) {
            $result += ['credential_type' => 'school_source', 'school_id' => $issued['school_id'], 'operation' => null];
        }

        return $result;
    }
}
