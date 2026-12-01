<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\DeferredIntent;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use SchoolOrg\Application\Ports\Files\SchoolCrmVaultPort;
use SchoolOrg\Application\Processes\CrmDocumentBridge;
use SchoolOrg\Application\Processes\SchoolCrmWorkspaceCoordinator;
use SchoolOrg\Domain\Models\ProcessInstance;
use SchoolOrg\Infrastructure\Clients\Files\HttpSchoolCrmVaultClient;

require_once dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';

final class SchoolCrmDocumentBridgeAndVaulterSuiteTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string ACTOR = '01920000-0000-7000-8000-000000000301';

    private const string OTHER_ACTOR = '01920000-0000-7000-8000-000000000302';

    private const string FILES_FIXTURE = 'modules/files/Files/tests/Fixtures/school-crm.php';

    private const string COMMERCE_FIXTURE = 'modules/commerce/Billing/tests/Fixtures/school-crm-tariffler.php';

    private const string AI_FIXTURE = 'modules/ai/AiCore/tests/Fixtures/school-crm-controllm.php';

    public function test_deferred_activation_creates_one_process_and_provisions_its_folder_outside_delivery(): void
    {
        $schoolId = (string) Str::uuid7();
        $actorId = (string) Str::uuid7();
        $payload = $this->activationPayload($schoolId);
        $folder = (string) Str::uuid7();
        $vault = $this->createMock(SchoolCrmVaultPort::class);
        $vault->expects(self::once())->method('allowsCrm')->with($schoolId, $actorId)->willReturn(true);
        $vault->expects(self::once())->method('ensureProcessFolder')->willReturnCallback(
            static function (string $school, string $process, string $operation, string $actor) use ($schoolId, $actorId, $folder): string {
                self::assertSame($schoolId, $school);
                self::assertSame($actorId, $actor);
                self::assertSame(0, DB::transactionLevel());
                self::assertTrue(Str::isUuid($process));
                self::assertTrue(Str::isUuid($operation));

                return $folder;
            },
        );
        $this->app->instance(SchoolCrmVaultPort::class, $vault);
        $event = $this->activationEvent($schoolId, $actorId, $payload);
        $handle = app(EventRegistry::class)->subscriber(CrmDocumentBridge::CONSUMER_KEY);

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($handle, $event, $folder): void {
            $deferred = DB::transaction(fn () => $handle($event));
            self::assertInstanceOf(DeferredIntent::class, $deferred);
            self::assertSame('workspace_pending', ProcessInstance::query()->sole()->status);
            $handle($event);
            $handle($event);
            $process = ProcessInstance::query()->sole();
            self::assertSame('draft', $process->status);
            self::assertSame($folder, $process->source_bindings['process_folder_node_id']);
            self::assertSame($event->payload['vault_folder_node_id'], $process->source_bindings['lead_folder_node_id']);
        });
    }

    public function test_s4_rejects_mismatched_event_scope_and_sensitive_input(): void
    {
        $schoolId = (string) Str::uuid7();
        $actorId = (string) Str::uuid7();
        $payload = $this->activationPayload($schoolId);
        $bridge = app(CrmDocumentBridge::class);
        app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $actorId, $payload, $bridge): void {
            $this->assertThrows(
                fn () => $bridge->handle($this->activationEvent((string) Str::uuid7(), $actorId, $payload)),
                LogicException::class,
            );
            $this->assertThrows(
                fn () => $bridge->handle($this->activationEvent($schoolId, $actorId, $payload + ['consent_text' => 'private'])),
                LogicException::class,
            );
            self::assertSame(0, ProcessInstance::query()->count());
        });
    }

    public function test_s4_folder_uuid_goes_through_file_authorization_and_entitlement_denial_stops_files_call(): void
    {
        $schoolId = (string) Str::uuid7();
        $actorId = (string) Str::uuid7();
        $folderId = (string) Str::uuid7();
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $calls = [];
        $fixture = static function (RequestInterface $request) use (&$calls, $schoolId, $folderId): Response {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $calls[] = $request->getUri()->getPath();
            self::assertSame($schoolId, $body['scope']['id']);
            self::assertSame($folderId, $body['payload']['file_id']);

            return new Response(200, [], json_encode([
                'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => null],
            ], JSON_THROW_ON_ERROR));
        };
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([$fixture]))]);
        $wire = new WireClient($catalog, new OwnerEndpoint('school', 'files', 'http://localhost', str_repeat('x', 32), true), http: $http);
        $tenant = app(TenantContext::class);
        $workspace = new SchoolCrmWorkspaceCoordinator(
            new HttpSchoolCrmVaultClient(fn () => $wire, $tenant, fn () => 'test-actor-credential', static function () use (&$calls): bool {
                return $calls === [];
            }),
            $tenant,
        );
        $tenant->runFor(new TenantKey('school', $schoolId), function () use ($workspace, $schoolId, $actorId, $folderId): void {
            self::assertNull($workspace->authorizeAttachment($schoolId, $folderId, $actorId));
            $this->assertThrows(fn () => $workspace->authorizeAttachment($schoolId, $folderId, $actorId), AuthorizationException::class);
        });
        self::assertSame(['/internal/v1/downloads/authorize'], $calls);
    }

    #[\PHPUnit\Framework\Attributes\Group('k1-real')]
    public function test_s4_k2_binding_reads_a_real_attachment_and_enforces_file_level_acl(): void
    {
        $owners = new OwnerApplications;
        $this->beforeApplicationDestroyed(static fn () => $owners->stop());
        $school = CallContext::uuid();
        $otherSchool = CallContext::uuid();
        $object = CallContext::uuid();
        $operation = CallContext::uuid();
        $bytes = 'Enrollment agreement fixture';
        $secret = bin2hex(random_bytes(24));
        $actorCredential = bin2hex(random_bytes(24));
        $otherCredential = bin2hex(random_bytes(24));
        $url = $owners->serve('files', [[
            'caller' => 'school', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['files.crm_vault.ensure_folder', 'files.downloads.authorize'],
        ]], ['P93_FILES_ACTORS' => json_encode([
            'credentials' => [$actorCredential => self::ACTOR, $otherCredential => self::OTHER_ACTOR],
            'acl' => [$school => [$object => [self::ACTOR, 1]]],
        ], JSON_THROW_ON_ERROR)], router: self::FILES_FIXTURE);
        $file = $owners->run('files', self::FILES_FIXTURE, [
            'action' => 'prepare_attachment', 'school' => $school, 'actor' => self::ACTOR,
            'object' => $object, 'operation' => $operation, 'bytes' => $bytes,
        ])['file'];

        OwnerRuntimeFixture::connect();
        $this->beforeApplicationDestroyed(static fn () => OwnerRuntimeFixture::restore());
        self::assertSame('school_runtime', DB::scalar('SELECT session_user'));
        DB::transaction(static function () use ($school, $object, $operation): void {
            foreach (['actor' => self::ACTOR, 'object_type' => 'document', 'object_id' => $object, 'scope_type' => 'school',
                'scope_id' => $school, 'request_hash' => hash('sha256', $operation)] as $key => $value) {
                DB::select('SELECT set_config(?, ?, true)', ['edufy.k2_'.$key, $value]);
            }
            DB::select('SELECT files.commit_binding_v1(?::uuid, 1)', [$operation]);
        });
        self::assertSame([['object_id' => $object, 'object_revision' => 1, 'file_version_id' => $file]],
            $owners->run('files', self::FILES_FIXTURE, ['action' => 'bindings', 'school' => $school, 'file' => $file]));

        $wire = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('school', 'files', $url, $secret, true));
        $tenant = app(TenantContext::class);
        $workspace = new SchoolCrmWorkspaceCoordinator(new HttpSchoolCrmVaultClient(
            fn () => $wire, $tenant, fn ($schoolId, $actor) => $actor === self::ACTOR ? $actorCredential : $otherCredential,
            static fn () => true,
        ), $tenant);
        $provision = new HttpSchoolCrmVaultClient(fn () => $wire, $tenant, static fn () => null, static fn () => true);
        $folder = $tenant->runFor(new TenantKey('school', $school), function () use ($workspace, $provision, $school, $object, $file, $url, $secret, $actorCredential, $bytes): string {
            $folderOperation = CallContext::uuid();
            $folder = $provision->ensureProcessFolder($school, $object, $folderOperation, self::ACTOR);
            self::assertSame($folder, $provision->ensureProcessFolder($school, $object, $folderOperation, self::ACTOR));
            self::assertSame($folder, $workspace->provision($school, $object, $folderOperation, self::ACTOR));
            $nextProcess = CallContext::uuid();
            $nextOperation = CallContext::uuid();
            $interactiveFolder = $workspace->provision($school, $nextProcess, $nextOperation, self::OTHER_ACTOR);
            self::assertSame($interactiveFolder, $provision->ensureProcessFolder($school, $nextProcess, $nextOperation, self::OTHER_ACTOR));
            self::assertNull($workspace->authorizeAttachment($school, $folder, self::ACTOR));
            self::assertNull($workspace->authorizeAttachment($school, $file, self::OTHER_ACTOR));
            $receipt = $workspace->authorizeAttachment($school, $file, self::ACTOR);
            self::assertSame($file, $receipt['id'] ?? null);
            $download = (new Client)->get($url.'/internal/v1/downloads/'.$receipt['storage_key'], ['headers' => [
                'Authorization' => 'Bearer '.$secret, 'X-Actor-Credential' => $actorCredential,
            ]]);
            self::assertSame($bytes, (string) $download->getBody());

            return $folder;
        });
        $tenant->runFor(new TenantKey('school', $otherSchool), static function () use ($workspace, $otherSchool, $file, $folder): void {
            self::assertNull($workspace->authorizeAttachment($otherSchool, $folder, self::ACTOR));
            self::assertNull($workspace->authorizeAttachment($otherSchool, $file, self::ACTOR));
        });
    }

    public function test_e2e21_redlining_revision_pin_docx_export_s11_hold_and_s12_infected_denial(): void
    {
        [$owners, $wire, $school, $credential, $folder] = $this->crmVault();
        $editor = $owners->run('files', self::FILES_FIXTURE, [
            'action' => 'editor', 'school' => $school, 'actor' => self::ACTOR,
            'folder' => $folder['node_id'], 'drive' => $folder['drive_id'],
        ]);
        self::assertGreaterThan(0, $editor['redlines']);
        self::assertSame($editor['redlines'], $editor['exported_redlines']);
        self::assertContains($editor['revision'], $editor['protected']);
        $bytes = base64_decode($editor['docx'], true);
        self::assertStringStartsWith('PK', $bytes);
        $store = function (string $content, string $filename) use ($wire, $school, $credential, $folder) {
            return $wire->call('files.documents.store_immutable', [
                'drive_profile' => 'crm-school-vault', 'folder_path' => $folder['folder_path'], 'filename' => $filename,
                'content_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'document_category' => 'crm_contract', 'legal_hold' => ['reason' => 'enrollment_agreement_review'],
                'properties' => ['owner_ref' => 'school_crm:'.$school, 'environment' => 'live'],
                'content_base64' => base64_encode($content), 'expected_sha256' => hash('sha256', $content),
            ], $this->filesContext($school, 'documents.store_immutable', $credential));
        };
        $stored = $store($bytes, 'retained-redline.docx');
        self::assertTrue($stored->ok(), json_encode($stored->details, JSON_THROW_ON_ERROR));
        $retained = $stored->data['result'];
        self::assertTrue(Str::isUuid($retained['legal_hold_id']));
        self::assertSame('clean', $retained['scan_status']);
        self::assertSame(hash('sha256', $bytes), $retained['sha256']);
        $hold = $owners->run('files', self::FILES_FIXTURE, ['action' => 'inspect_docx_hold', 'school' => $school,
            'drive' => $folder['drive_id'], 'revision' => $retained['revision_id'], 'node' => $retained['node_id'], 'folder' => $folder['node_id']]);
        self::assertSame(['id' => $retained['legal_hold_id'], 'status' => 'active', 'hold_until' => null, 'blocked' => [
            'file' => 'enrollment_agreement_review', 'folder' => 'enrollment_agreement_review',
        ]], $hold);

        $infected = $store($this->infectedDocx($bytes), 'infected-redline.docx');
        self::assertSame(ErrorCode::Invalid, $infected->error);
        self::assertContains(['reason' => 'virus_detected'], $infected->details);
        self::assertSame(['exists' => false], $owners->run('files', self::FILES_FIXTURE, [
            'action' => 'node_exists', 'school' => $school, 'folder' => $folder['node_id'], 'name' => 'infected-redline.docx',
        ]));
    }

    public function test_e2e22_s25_workbook_uuid_custody_is_school_scoped_and_csv_formulas_are_neutralized(): void
    {
        [$owners, , $school, , $folder] = $this->crmVault();
        $cells = ['=CMD()', '+1+1', '-2+3', '@SUM(A1:A2)'];
        $workbook = $owners->run('files', self::FILES_FIXTURE, [
            'action' => 'sheets', 'school' => $school, 'actor' => self::ACTOR,
            'folder' => $folder['node_id'], 'drive' => $folder['drive_id'], 'csv' => '"'.implode('","', $cells).'"'."\r\n",
        ]);
        $neutralized = array_map(static fn (string $cell): string => "'".$cell, $cells);
        self::assertSame($neutralized, $workbook['imported']);
        self::assertSame($neutralized, $workbook['exported']);
        self::assertSame('committed', $workbook['state']);
        self::assertSame(['tenant_id' => $school, 'subject_id' => self::ACTOR], $workbook['custody']);
        self::assertTrue(Str::isUuid($workbook['custody']['tenant_id']));
        self::assertTrue(Str::isUuid($workbook['custody']['subject_id']));
        self::assertSame(['drive_visible' => false, 'workbook_visible' => false, 'command_visible' => false], $owners->run('files', self::FILES_FIXTURE, [
            'action' => 'sheets_other_school', 'school' => CallContext::uuid(),
            'drive' => $folder['drive_id'], 'workbook' => $workbook['workbook'], 'command' => $workbook['command'],
        ]));
    }

    public function test_e2e23_s25_strict_yjs_and_univer_sheets_rooms_revoke_existing_tokens_on_acl_change(): void
    {
        [$owners, , $school, , $folder] = $this->crmVault();
        $commerceSecret = bin2hex(random_bytes(24));
        [$commerce] = $this->startCommerce($owners, ['rooms' => $school], $commerceSecret, 'gpt-4.1-mini', 'ru-school-standard-2026');
        $rooms = $owners->run('files', self::FILES_FIXTURE, [
            'action' => 'collaboration', 'school' => $school, 'actor' => self::ACTOR, 'guest' => self::OTHER_ACTOR,
            'folder' => $folder['node_id'], 'drive' => $folder['drive_id'],
        ], [
            'FILES_WIRE_COMMERCE_URL' => $commerce, 'FILES_WIRE_COMMERCE_CREDENTIAL' => $commerceSecret,
            'VAULTER_COLLAB_JWT_KEYS' => 'p93:'.bin2hex(random_bytes(32)), 'VAULTER_COLLAB_JWT_ACTIVE_KID' => 'p93',
            'VAULTER_COLLAB_WEBHOOK_SECRET' => bin2hex(random_bytes(32)), 'VAULTER_COLLAB_ISSUER' => 'https://files.p93.test',
        ]);
        self::assertTrue(Str::isUuid($school));
        foreach (['yjs', 'univer-sheets'] as $protocol) {
            self::assertSame(['protocol' => $protocol, 'strict' => true, 'tenant_id' => $school,
                'subject_id' => self::OTHER_ACTOR, 'writable' => true, 'current_before_revoke' => true,
                'current_after_revoke' => false, 'authorized_after_revoke' => false], $rooms[$protocol]);
        }
    }

    public function test_live_e2e24_s26_vaulter_ai_uses_live_aicore_and_tariffler_before_provider_dispatch(): void
    {
        $owners = new OwnerApplications;
        $this->beforeApplicationDestroyed(static fn () => $owners->stop());
        $schools = ['funded' => CallContext::uuid(), 'exhausted' => CallContext::uuid(), 'disabled' => CallContext::uuid()];
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $reserve = $catalog->operation('commerce.reservations.reserve_v2')->examples['request'];
        $card = json_decode($reserve->payload->rate_card_snapshot_signed->canonical_snapshot_json, true, flags: JSON_THROW_ON_ERROR);
        $card['valid_from'] = now()->subDay()->toIso8601ZuluString();
        $card['valid_until'] = now()->addDay()->toIso8601ZuluString();
        $card['entry']['input_per_million_micros'] = 1_000_000;
        $card['entry']['output_per_million_micros'] = 1_000_000;
        $card['entry']['thinking_included_in_output'] = true;
        $model = $card['entry']['model'];
        $signing = sodium_crypto_sign_keypair();
        $attestation = sodium_crypto_sign_keypair();
        $keyEnv = ['CONTROLLM_ISSUER_KEY_ID' => $card['issuer_key_id'],
            'CONTROLLM_ED25519_PUBLIC_CREDENTIAL' => base64_encode(sodium_crypto_sign_publickey($signing)),
            'CONTROLLM_RECEIPT_PUBLIC_CREDENTIAL' => base64_encode(sodium_crypto_sign_publickey($attestation))];
        $commerceSecret = bin2hex(random_bytes(24));
        [$commerce, $commerceTrace] = $this->startCommerce($owners, $schools, $commerceSecret, $model, $card['slug'], $keyEnv);
        $delegationKey = bin2hex(random_bytes(32));
        $aiTrace = storage_path('p93-ai-'.CallContext::uuid().'.jsonl');
        $aiEnv = $keyEnv + [
            'CONTROLLM_ED25519_SIGNING_CREDENTIAL' => base64_encode(sodium_crypto_sign_secretkey($signing)),
            'CONTROLLM_RECEIPT_SIGNING_CREDENTIAL' => base64_encode(sodium_crypto_sign_secretkey($attestation)),
            'AICORE_LLM_DRIVER' => 'openai', 'AICORE_OPENAI_MODEL' => $model,
            'AICORE_OPENAI_URL' => 'https://provider.test/v1/chat/completions', 'AICORE_OPENAI_CREDENTIAL' => 'fixture-provider',
            'AICORE_MODEL_BOUNDS' => json_encode(['openai' => ['model' => $model, 'context_tokens' => 8192,
                'output_tokens' => 64, 'reasoning_tokens' => 0, 'prompt_overhead_tokens' => 1]], JSON_THROW_ON_ERROR),
            'AI_COMMERCE_URL' => $commerce, 'AI_COMMERCE_CREDENTIAL' => $commerceSecret.'-ai',
            'P93_ACTOR' => self::ACTOR, 'P93_SCHOOLS' => json_encode($schools, JSON_THROW_ON_ERROR),
            'P93_DELEGATION_KEY' => $delegationKey, 'P93_AI_TRACE' => $aiTrace,
        ];
        $signed = $owners->run('ai', self::AI_FIXTURE, ['card' => $card, 'schools' => array_values($schools), 'actor' => self::ACTOR], $aiEnv);
        $snapshot = storage_path('p93-rate-'.CallContext::uuid().'.json');
        file_put_contents($snapshot, json_encode($signed, JSON_THROW_ON_ERROR));
        $aiSecret = bin2hex(random_bytes(24));
        $ai = $owners->serve('ai', [$this->credential('files', $aiSecret, ['ai.runs.request', 'ai.runs.events.read'])],
            $aiEnv, router: self::AI_FIXTURE);
        $filesEnv = [
            'FILES_WIRE_COMMERCE_URL' => $commerce, 'FILES_WIRE_COMMERCE_CREDENTIAL' => $commerceSecret,
            'FILES_WIRE_AI_URL' => $ai, 'FILES_WIRE_AI_CREDENTIAL' => $aiSecret, 'P93_DELEGATION_KEY' => $delegationKey,
            'VAULTER_AI_RATE_CARD_FILE' => $snapshot, 'VAULTER_AI_RATE_CARD_ISSUER' => 'edufy-ai-core',
            'VAULTER_AI_RATE_CARD_KEY_ID' => $card['issuer_key_id'], 'VAULTER_AI_RATE_CARD_CURRENCY' => $card['currency'],
            'VAULTER_AI_RATE_CARD_CREDIT_SCALE' => (string) $card['credit_policy']['credit_scale'],
            'VAULTER_AI_RATE_CARD_PUBLIC_KEY' => $keyEnv['CONTROLLM_ED25519_PUBLIC_CREDENTIAL'],
        ];
        $run = fn (string $school, string $profile) => $owners->run('files', self::FILES_FIXTURE, [
            'action' => 'office_ai', 'school' => $school, 'actor' => self::ACTOR, 'profile' => $profile, 'model' => $model,
        ], $filesEnv);
        foreach (['documents', 'sheets'] as $profile) {
            self::assertSame(['dispatch' => 'queued', 'state' => 'completed', 'executor' => 'edufy-controllm', 'verified_tokens' => 15],
                $run($schools['funded'], $profile));
        }
        $exhausted = $run($schools['exhausted'], 'documents');
        self::assertSame('rejected', $exhausted['state']);
        self::assertSame(0, $exhausted['verified_tokens']);
        self::assertSame(['dispatch' => 'precondition_failed'], $run($schools['disabled'], 'sheets'));

        $aiCalls = $this->readTrace($aiTrace);
        $successful = array_values(array_filter($aiCalls, static fn (array $call): bool => ($call['school_id'] ?? null) === $schools['funded']));
        self::assertSame(['ai.runs.request', 'ai.runs.events.read', 'ai.runs.request', 'ai.runs.events.read'], array_column($successful, 'operation'));
        self::assertSame([202, 200, 202, 200], array_column($successful, 'status'));
        self::assertCount(2, array_filter($aiCalls, static fn (array $call): bool => $call['operation'] === 'model.generate'));
        $denied = array_values(array_filter($aiCalls, static fn (array $call): bool => ($call['school_id'] ?? null) === $schools['exhausted']));
        self::assertSame(['ai.runs.request'], array_column($denied, 'operation'));
        self::assertSame([422], array_column($denied, 'status'));
        self::assertNotContains($schools['disabled'], array_column($aiCalls, 'school_id'));

        $commerceCalls = $this->readTrace($commerceTrace);
        $entitlements = array_filter($commerceCalls, static fn (array $call): bool => $call['operation'] === 'commerce.entitlements.check_many');
        self::assertContains(['vaulter.ai.documents'], array_column($entitlements, 'feature_keys'));
        self::assertContains(['vaulter.ai.sheets'], array_column($entitlements, 'feature_keys'));
        $exhaustedPreviews = array_filter($commerceCalls, static fn (array $call): bool => $call['operation'] === 'commerce.reservations.budget_preview'
            && $call['beneficiary_ref'] === 'school:'.$schools['exhausted']);
        self::assertSame([200], array_column($exhaustedPreviews, 'status'));
        self::assertSame(['0'], array_column($exhaustedPreviews, 'budget_minor'));
        $steps = ['commerce.reservations.reserve_v2', 'commerce.reservations.authorize_dispatch', 'commerce.reservations.capture_v2'];
        $paidCalls = array_filter($commerceCalls, static fn (array $call): bool => in_array($call['operation'], $steps, true));
        self::assertSame([...$steps, ...$steps], array_column($paidCalls, 'operation'));
        self::assertSame(array_fill(0, 6, 200), array_column($paidCalls, 'status'));
        $settled = $owners->run('commerce', self::COMMERCE_FIXTURE, ['action' => 'settlements', 'school' => $schools['funded']]);
        self::assertCount(2, $settled);
        self::assertSame(['settled', 'settled'], array_column($settled, 'state'));
        self::assertSame([], $owners->run('commerce', self::COMMERCE_FIXTURE, ['action' => 'settlements', 'school' => $schools['exhausted']]));
        self::assertSame([], $owners->run('commerce', self::COMMERCE_FIXTURE, ['action' => 'settlements', 'school' => $schools['disabled']]));

        // The scheduled SchoolOrg path uses its machine identity for the same live policy read.
        $this->setTestEnv('SCHOOL_COMMERCE_URL', $commerce);
        $this->setTestEnv('SCHOOL_COMMERCE_CREDENTIAL', $commerceSecret.'-school');
        $tenant = app(TenantContext::class);
        self::assertTrue($tenant->runFor(new TenantKey('school', $schools['funded']),
            fn () => app(SchoolCrmVaultPort::class)->allowsCrm($schools['funded'], self::ACTOR)));
        $crmCalls = array_values(array_filter($this->readTrace($commerceTrace),
            static fn (array $call): bool => $call['feature_keys'] === ['platform.school_crm']));
        self::assertSame(['service:school'], array_column($crmCalls, 'actor_ref'));
        self::assertSame([200], array_column($crmCalls, 'status'));
        $check = new WireClient($catalog, new OwnerEndpoint('school', 'commerce', $commerce, $commerceSecret.'-school', true));
        $scope = ['type' => 'school', 'owner' => 'commerce', 'id' => $schools['funded'], 'purpose' => 'entitlements.check_many'];
        $payload = ['actor_ref' => 'service:school', 'beneficiary_ref' => 'school:'.$schools['funded'],
            'service_contexts' => ['school_lesson'], 'feature_keys' => ['platform.school_crm'], 'include_wallets' => false];
        foreach ([
            ['include_wallets' => true], ['feature_keys' => ['vaulter.ai.documents']], ['beneficiary_ref' => 'school:'.$schools['disabled']],
        ] as $outsideMachineGrant) {
            $denied = $check->call('commerce.entitlements.check_many', array_replace($payload, $outsideMachineGrant),
                new CallContext(CallContext::uuid(), CallContext::uuid(), $scope));
            self::assertSame(ErrorCode::Forbidden, $denied->error);
        }
    }

    private function startCommerce(OwnerApplications $owners, array $schools, string $secret, string $model, string $slug, array $keyEnv = []): array
    {
        $filesScopes = ['commerce.entitlements.check_many'];
        $aiScopes = ['commerce.entitlements.check', 'commerce.reservations.budget_preview', 'commerce.reservations.reserve_v2',
            'commerce.reservations.status_v2', 'commerce.reservations.authorize_dispatch', 'commerce.reservations.capture_v2'];
        self::assertSame(array_values($schools), $owners->run('commerce', self::COMMERCE_FIXTURE, [
            'action' => 'seed', 'actor' => self::ACTOR, 'schools' => $schools, 'model' => $model, 'rate_card_slug' => $slug,
        ])['seeded']);
        $trace = storage_path('p93-commerce-'.CallContext::uuid().'.jsonl');
        $url = $owners->serve('commerce', [
            $this->credential('files', $secret, $filesScopes),
            $this->credential('school', $secret.'-school', $filesScopes),
            $this->credential('ai', $secret.'-ai', $aiScopes),
        ], $keyEnv + ['P93_ACTOR' => self::ACTOR, 'P93_GUEST' => self::OTHER_ACTOR,
            'P93_SCHOOLS' => json_encode(array_values($schools), JSON_THROW_ON_ERROR), 'P93_COMMERCE_TRACE' => $trace],
            router: self::COMMERCE_FIXTURE);

        return [$url, $trace];
    }

    private function credential(string $caller, string $secret, array $operations): array
    {
        return ['caller' => $caller, 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => $operations];
    }

    private function readTrace(string $path): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    private function setTestEnv(string $name, string $value): void
    {
        $previous = getenv($name);
        putenv($name.'='.$value);
        $this->beforeApplicationDestroyed(static fn () => putenv($previous === false ? $name : $name.'='.$previous));
    }

    /** @return array{OwnerApplications, WireClient, string, string, array<string, mixed>} */
    private function crmVault(): array
    {
        $owners = new OwnerApplications;
        $this->beforeApplicationDestroyed(static fn () => $owners->stop());
        $secret = bin2hex(random_bytes(24));
        $actorCredential = bin2hex(random_bytes(24));
        $school = CallContext::uuid();
        $process = CallContext::uuid();
        $url = $owners->serve('files', [[
            'caller' => 'school', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['files.crm_vault.ensure_folder', 'files.documents.store_immutable'],
        ]], ['P93_FILES_ACTORS' => json_encode(['credentials' => [$actorCredential => self::ACTOR]], JSON_THROW_ON_ERROR)], router: self::FILES_FIXTURE);
        $wire = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('school', 'files', $url, $secret, true));
        $folder = $wire->call('files.crm_vault.ensure_folder', [
            'drive_profile' => 'crm-school-vault', 'owner_ref' => 'school_crm:'.$school, 'folder_path' => '/processes/'.$process,
            'properties' => ['crm_entity_type' => 'process_instance', 'crm_entity_id' => $process, 'school_id' => $school],
        ], $this->filesContext($school, 'crm_vault.ensure_folder', $actorCredential));
        self::assertTrue($folder->ok(), json_encode($folder->details, JSON_THROW_ON_ERROR));
        $owners->run('files', self::FILES_FIXTURE, [
            'action' => 'grant_office_owner', 'school' => $school, 'actor' => self::ACTOR, 'drive' => $folder->data['result']['drive_id'],
        ]);

        return [$owners, $wire, $school, $actorCredential, $folder->data['result']];
    }

    private function filesContext(string $school, string $purpose, ?string $credential): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'files', 'id' => $school, 'purpose' => $purpose,
        ], actorCredential: $credential);
    }

    private function infectedDocx(string $bytes): string
    {
        $path = tempnam(storage_path(), 'p93-docx-');
        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive;
            self::assertTrue($zip->open($path));
            $entry = 'customXml/p93-scanner.xml';
            $zip->addFromString($entry, '<fixture>EICAR-STANDARD-ANTIVIRUS-TEST-FILE</fixture>');
            $zip->setCompressionName($entry, ZipArchive::CM_STORE);
            self::assertTrue($zip->close());

            return file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    /** @return array<string, string|null> */
    private function activationPayload(string $schoolId): array
    {
        $payload = ['school_id' => $schoolId, 'paid_service_ref' => null];
        foreach (['enrollment_request_id', 'enrollment_id', 'student_id', 'vault_folder_node_id', 'order_operation_id', 'invoice_operation_id'] as $key) {
            $payload[$key] = (string) Str::uuid7();
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function activationEvent(string $schoolId, string $actorId, array $payload): EventEnvelopeData
    {
        return new EventEnvelopeData((string) Str::uuid7(), CrmDocumentBridge::EVENT, 1, new DateTimeImmutable,
            $schoolId, ['type' => 'user', 'id' => $actorId], $payload);
    }
}
