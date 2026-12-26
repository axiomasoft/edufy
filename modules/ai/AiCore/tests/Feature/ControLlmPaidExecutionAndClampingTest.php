<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature;

use AiCore\Application\Ports\ControLLM\QuotaEffectResult;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Infrastructure\ControLLM\Ed25519SnapshotSigner;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\RateCardAdminService;
use AiCore\Infrastructure\Llm\LlmDriverManager;
use AiCore\Infrastructure\Registry\AgentDefinitions;
use AiCore\Infrastructure\Voice\VoiceDriverManager;
use AiCore\Presentation\Internal\ControLlmHandlers;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\SchoolRef;
use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Application\Metering\Normalizers\LoqumVoiceUsageNormalizer;
use ControLlm\Application\Metering\OutputClampingCalculator;
use ControLlm\Domain\Dto\Metering\ModelCapabilities;
use ControLlm\Domain\Dto\Metering\UpperBoundRequest;
use ControLlm\Domain\Enums\Modality;
use ControLlm\Errors\UnprovableUpperBoundException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\InMemoryIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ControLlmPaidExecutionAndClampingTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_paid_intent_pins_clamped_amount_and_tiny_budget_stops_before_reserve(): void
    {
        AiPolicy::forPlatform();
        $school = SchoolRef::create()->id;
        $actor = (string) Str::uuid7();
        $fixtures = json_decode(file_get_contents(dirname(base_path(), 2).'/plan/packs-int/examples/contracts/commerce_reservations_v2.json'), true, flags: JSON_THROW_ON_ERROR);
        $card = json_decode($fixtures['operations'][1]['examples']['request']['payload']['rate_card_snapshot_signed']['canonical_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $card['valid_from'] = now()->subDay()->toIso8601ZuluString();
        $card['valid_until'] = now()->addDay()->toIso8601ZuluString();
        $card['entry']['thinking_included_in_output'] = true;
        $card['entry']['input_per_million_micros'] = 1000000;
        $card['entry']['cached_input_per_million_micros'] = 0;
        $card['entry']['output_per_million_micros'] = 1000000;
        $key = sodium_crypto_sign_keypair();
        $issuer = 'edufy-ai-core';
        $model = $card['entry']['model'];
        config(['aicore.llm.driver' => 'openai', 'aicore.providers.openai.model' => $model,
            'aicore.model_bounds.openai' => ['model' => $model, 'context_tokens' => 8192, 'output_tokens' => 4096,
                'reasoning_tokens' => 0, 'prompt_overhead_tokens' => 1],
            'aicore.rate_cards' => ['issuer' => $issuer, 'key_id' => $card['issuer_key_id'], 'secret' => base64_encode(sodium_crypto_sign_secretkey($key))],
            'aicore.controllm.signature.issuers' => [$issuer => [$card['issuer_key_id'] => base64_encode(sodium_crypto_sign_publickey($key))]]]);
        $signed = app(Ed25519SnapshotSigner::class)->sign($card, $issuer, $card['issuer_key_id'], new \DateTimeImmutable);
        app(RateCardAdminService::class)->upsert($signed, $actor);
        DB::table('cllm_policy_accounts')->insert(['account_key' => 'tenant:'.$school.':scale:4',
            'scope_kind' => 'tenant', 'dimension_key' => 'scale:4', 'unit_kind' => 'credit_minor']);
        $wire = $this->mock(EdufyTarifflerQuotaDebitAdapter::class);
        $available = '2500';
        $reservation = (string) Str::uuid7();
        $wire->shouldReceive('budgetPreview')->twice()->andReturnUsing(static function ($id) use (&$available, $model, $card) {
            self::assertSame(0, DB::transactionLevel());

            return WireResult::success($id, 200, 'done', null, ['result' => ['max_allowed_credits_minor' => $available,
                'allowed_models' => [$model], 'hard_stop' => true, 'rate_card_slug' => $card['slug']]], false);
        });
        $wire->shouldReceive('reserve')->once()->andReturnUsing(static function ($key, $request) use ($reservation) {
            self::assertSame(0, DB::transactionLevel());
            self::assertLessThanOrEqual(0, bccomp($request['reserved_credits_minor'], '2500', 0));

            return new QuotaEffectResult('reserved', $reservation, 1);
        });
        $wire->shouldReceive('statusV2')->once()->andReturn(WireResult::success($reservation, 200, 'done', null,
            ['result' => ['lease_expires_at' => now()->addMinutes(10)->toIso8601ZuluString()]], false));
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $actor, &$available, $reservation) {
            $run = static fn () => new AgentRunRequest('student_tutor_turn', $school, ['prompt' => 'x'], initiatedBy: $actor,
                operationId: (string) Str::uuid7());
            $reserve = app(ReserveRunIntent::class);
            $admitted = $reserve->admitMetered($run(), 'x', null, null);
            self::assertSame($reservation, $admitted->reservation_id);
            $plan = json_decode($admitted->controllm_plan, true, flags: JSON_THROW_ON_ERROR);
            self::assertGreaterThan(0, $plan['max_output']);
            self::assertLessThan(4096, $plan['max_output']);
            $available = '1';
            $this->expectException(ValidationException::class);
            $reserve->admitMetered($run(), 'x', null, null);
        });
    }

    public function test_clamps_joint_output_to_the_owner_budget_and_refuses_an_unproven_modality(): void
    {
        $fixtures = json_decode(file_get_contents(dirname(base_path(), 2).'/plan/packs-int/examples/contracts/commerce_reservations_v2.json'), true, flags: JSON_THROW_ON_ERROR);
        $signed = $fixtures['operations'][1]['examples']['request']['payload']['rate_card_snapshot_signed'];
        $entry = json_decode($signed['canonical_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        $entry['entry']['thinking_included_in_output'] = true;
        $signed['canonical_snapshot_json'] = json_encode($entry, JSON_THROW_ON_ERROR);
        $card = RateCardAdminService::snapshot($signed);
        $request = static fn ($modalities) => new UpperBoundRequest(inputTokensUpper: 1, requestedMaxOutputTokens: 4096,
            requestedMaxReasoningTokens: 4096, requestedCombinedCap: 4096, hardStop: true,
            capabilities: new ModelCapabilities(8192, 4096, supportsReasoning: true, maxReasoningTokens: 4096, jointOutputAndReasoningCap: true),
            provenModalities: $modalities);
        $calculator = new OutputClampingCalculator;
        $limits = $request([Modality::Text, Modality::Reasoning]);
        $cap = $calculator->clamp($card, $card->creditPolicy, $limits, '2500');
        self::assertTrue($cap->admitted);
        self::assertGreaterThan(0, $cap->maxOutputTokens);
        self::assertLessThan(4096, $cap->maxOutputTokens + $cap->maxReasoningTokens);
        self::assertLessThanOrEqual(0, bccomp($cap->estimatedCreditsMinor, '2500', 0));
        self::assertFalse($calculator->clamp($card, $card->creditPolicy, $limits, '1')->admitted);
        $this->expectException(UnprovableUpperBoundException::class);
        $calculator->clamp($card, $card->creditPolicy, $request([Modality::Text]), '2500');
    }

    public function test_real_drivers_send_limits_and_normalize_disjoint_usage(): void
    {
        Http::preventStrayRequests();
        $model = 'qualified-model';
        foreach (['openai', 'gemini'] as $driver) {
            config(['aicore.providers.'.$driver => ['url' => 'https://model.test/'.$driver, 'model' => $model, 'credential' => 'test']]);
        }
        Http::fake([
            'https://model.test/openai' => Http::response(['choices' => [['message' => ['content' => '{}']]],
                'usage' => ['prompt_tokens' => 1000000000000, 'completion_tokens' => 9, 'completion_tokens_details' => ['reasoning_tokens' => 3]]]),
            'https://model.test/gemini' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{}']]]]],
                'usageMetadata' => ['promptTokenCount' => 12, 'cachedContentTokenCount' => 3, 'candidatesTokenCount' => 4, 'thoughtsTokenCount' => 2]]),
        ]);
        config(['aicore.llm.driver' => 'openai']);
        $result = app(LlmDriverManager::class)->complete('test', ['max_tokens' => 9]);
        self::assertSame(1000000000000, $result->tokensIn);
        self::assertSame(9, $result->tokensOut);
        config(['aicore.llm.driver' => 'gemini']);
        $result = app(LlmDriverManager::class)->complete('test', ['provider_output_cap' => 4, 'max_reasoning_tokens' => 2]);
        self::assertSame(12, $result->tokensIn);
        self::assertSame(6, $result->tokensOut);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://model.test/gemini'
            && $request['generationConfig'] === ['maxOutputTokens' => 4, 'thinkingConfig' => ['thinkingBudget' => 2]]);
        self::assertSame('1', MeteringMath::ceilMs('0.0001'));
    }

    public function test_loqum_normalizes_partial_seconds_without_rounding_down(): void
    {
        $usage = (new LoqumVoiceUsageNormalizer)->normalize('loqum',
            ['input_duration_seconds' => '0.0001', 'output_duration_seconds' => '12.00001']);
        self::assertSame(1, $usage->audioInputMs);
        self::assertSame(12001, $usage->audioOutputMs);
    }

    public function test_controllm_owner_operations_require_an_authenticated_administrator(): void
    {
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $operations = ['rate_cards.list', 'rate_cards.upsert', 'reconciliations.list', 'reconciliations.resolve', 'spend.read'];
        $token = 'ai-test-platform-admin-service-credential';
        config(['aicore.wire.credentials' => [['caller' => 'admin', 'testing' => true, 'sha256' => hash('sha256', $token),
            'operations' => array_map(static fn ($id) => 'ai.controllm.'.$id, $operations)]]]);
        $this->app->forgetInstance(WireKernel::class);
        $manifest = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/ai/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($operations as $suffix) {
            $operation = 'ai.controllm.'.$suffix;
            $op = $catalog->operation($operation);
            $entry = collect($manifest['operations'])->firstWhere('id', $operation);
            $request = $entry['examples']['request'];
            $request['actor_credential'] = null;
            $response = app(WireKernel::class)->handle('POST', $op->path,
                ['authorization' => 'Bearer '.$token], json_encode($request, JSON_THROW_ON_ERROR));
            self::assertContains($response->status, [401, 403, 422], $operation.' '.$response->json());
        }
    }

    public function test_ministry_spend_rechecks_the_actor_grant_and_current_school_jurisdiction_at_ai(): void
    {
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $school = CallContext::uuid();
        $ministry = CallContext::uuid();
        $authority = $ministry;
        $actor = CallContext::uuid();
        $operation = 'ai.controllm.spend.read';
        $token = 'ai-ministry-spend-test-service-credential';
        $transport = new Client(['handler' => static function ($request) use ($actor, $school, &$authority) {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            if ($request->getUri()->getHost() === 'identity.test') {
                self::assertSame(['audience' => 'ai'], $body['payload']);
                $facts = ['account_id' => $actor, 'session_revision' => 1, 'principal_revision' => 1, 'expires_at' => '2030-01-01T00:00:00Z'];
            } else {
                self::assertSame('/internal/v1/jurisdictions/read', $request->getUri()->getPath());
                self::assertSame(['school_id' => $school], $body['payload']);
                self::assertSame(['type' => 'school', 'owner' => 'government', 'id' => $school, 'purpose' => 'jurisdictions.read'], $body['scope']);
                self::assertNull($body['actor_credential']);
                $facts = ['authority_id' => $authority, 'revision' => 1];
            }

            return Create::promiseFor(new Response(200, [], json_encode(['operation_id' => $body['operation_id'],
                'status' => 'done', 'revision' => null, 'data' => ['result' => $facts]], JSON_THROW_ON_ERROR)));
        }]);
        $client = static fn (string $owner) => new WireClient($catalog,
            new OwnerEndpoint('ai', $owner, 'https://'.$owner.'.test', str_repeat('x', 32)), http: $transport);
        $handlers = new HandlerRegistry($catalog, 'ai');
        (new ControLlmHandlers($client('identity'), government: $client('government')))->bind($handlers);
        $credentials = new CredentialStore('ai', [['caller' => 'admin', 'sha256' => hash('sha256', $token),
            'operations' => [$operation], 'testing' => true]], production: false);
        $kernel = new WireKernel($catalog, 'ai', $credentials, $handlers, new InMemoryIdempotencyRegistry);
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'ministry', 'owner' => 'ai', 'id' => $ministry, 'purpose' => 'controllm.spend.read'], actorCredential: 'ai-viewer');
        $read = fn () => $kernel->handle('POST', $catalog->operation($operation)->path, ['authorization' => 'Bearer '.$token],
            json_encode($context->envelope(['school_id' => $school], false), JSON_THROW_ON_ERROR));

        config(['aicore.ministry_grants' => [$actor => [$ministry]]]);
        self::assertSame(200, $read()->status);
        $authority = CallContext::uuid();
        self::assertSame(403, $read()->status);
        $authority = $ministry;
        config(['aicore.ministry_grants' => []]);
        self::assertSame(403, $read()->status);
    }

    public function test_registered_agents_and_production_fake_guards(): void
    {
        $agents = array_column(AgentDefinitions::definitions(), 'capabilitySlug', 'code');
        self::assertSame('api.tutor.student_turn', $agents['student_tutor_turn']);
        self::assertSame('api.vaulter.documents.assist', $agents['vaulter_document_assistant']);
        config(['aicore.llm.driver' => 'fake', 'aicore.voice.driver' => 'fake']);
        $this->app->detectEnvironment(static fn () => 'production');
        try {
            app(LlmDriverManager::class)->complete('test');
            self::fail('Production accepted a fake LLM');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('production_fake_forbidden', $e->reason);
        }
        $this->expectException(CapabilityUnavailable::class);
        app(VoiceDriverManager::class)->open(new VoiceSessionRequest('session', 'student'));
    }
}
