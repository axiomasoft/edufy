<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Clients\Commerce\HttpAgentEntitlements;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
use AiCore\Infrastructure\Unavailable\CommerceEntitlementPort;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(ServiceTestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'commerce', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-entitlements-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->tenant = app(TenantContext::class);
    $this->reader = new HttpAgentEntitlements(new WireClient($catalog, $this->double->endpoint()), $this->tenant);
    $this->school = '01920000-0000-7000-8000-000000000001';
    $this->read = fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->isAgentEnabled($this->school, 'homework_check'));
});

afterEach(function (): void {
    $this->double->stop();
    putenv('AI_COMMERCE_URL');
    putenv('AI_COMMERCE_CREDENTIAL');
});

it('uses current Commerce decisions without a local positive cache', function (): void {
    foreach ([true, false] as $enabled) {
        $this->double->plan(['commerce.entitlements.check' => ['scenario' => 'success', 'data' => ['result' => $enabled]]]);
        expect(($this->read)())->toBe($enabled);
    }
});

it('keeps owner failures distinct from an answered disabled agent', function (string $scenario): void {
    $this->double->plan(['commerce.entitlements.check' => ['scenario' => $scenario]]);
    expect($this->read)->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'unavailable']);

it('refuses a malformed positive decision', function (): void {
    $this->double->plan(['commerce.entitlements.check' => ['scenario' => 'success', 'data' => ['result' => 'true']]]);
    expect($this->read)->toThrow(CapabilityUnavailable::class);
});

it('rejects foreign and non-school contexts before asking Commerce', function (): void {
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->isAgentEnabled('01920000-0000-7000-8000-000000000002', 'homework_check')))->toThrow(LogicException::class)
        ->and(fn () => $this->tenant->runFor(TenantKey::platform(), fn () => $this->reader->isAgentEnabled($this->school, 'homework_check')))->toThrow(LogicException::class);
});

it('uses the configured binding and names missing configuration', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_COMMERCE_URL='.$endpoint->baseUrl);
    putenv('AI_COMMERCE_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(EntitlementPort::class))->toBeInstanceOf(HttpBillingClient::class);
    putenv('AI_COMMERCE_URL');
    putenv('AI_COMMERCE_CREDENTIAL');
    expect(app(EntitlementPort::class))->toBeInstanceOf(CommerceEntitlementPort::class)
        ->and(fn () => app(EntitlementPort::class)->isAgentEnabled($this->school, 'homework_check'))->toThrow(CapabilityUnavailable::class, 'wire_not_configured');
});

it('blocks actual run admission before tasks or reservations on disabled or unanswered entitlement', function (bool $answered): void {
    $this->double->plan(['commerce.entitlements.check' => $answered ? ['scenario' => 'success', 'data' => ['result' => false]] : ['scenario' => 'unavailable']]);
    app()->instance(EntitlementPort::class, $this->reader);
    $this->tenant->runFor(new TenantKey('school', $this->school), function () use ($answered): void {
        expect(fn () => app(AgentRunner::class)->run(new AgentRunRequest('homework_check', $this->school, [])))
            ->toThrow($answered ? ValidationException::class : CapabilityUnavailable::class);
        expect(AiTask::query()->count())->toBe(0)->and(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count())->toBe(0);
    });
})->with([true, false]);
