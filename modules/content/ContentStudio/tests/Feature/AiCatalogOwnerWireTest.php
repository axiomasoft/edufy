<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Application\Ports\Ai\AgentRunRequest;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;

require_once dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';

/** Real AI app over HTTP with its runtime LOGIN, service bearer and one explicit catalog grant. No provider IO. */
final class AiCatalogOwnerWireTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const BEARER = 'ai-catalog-owner-consumer-test-000001';

    public function test_provider_binding_reads_real_owner_catalog_and_denies_ungranted_runs(): void
    {
        $owners = new OwnerApplications;
        $savedUrl = getenv('CONTENT_AI_URL');
        $savedSecret = getenv('CONTENT_AI_CREDENTIAL');
        try {
            putenv('CONTENT_AI_URL='.$owners->serve('ai', [[
                'caller' => 'content', 'sha256' => hash('sha256', self::BEARER), 'testing' => true,
                'operations' => ['ai.agents.read'],
            ]]));
            putenv('CONTENT_AI_CREDENTIAL='.self::BEARER);
            app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function (): void {
                $prices = app()->makeWith(ProductionProvenance::class, ['context' => $this->context('agents.read')]);
                // The independently migrated owner catalog is empty: explicit absence stays null, never a free price.
                self::assertNull($prices->agentCreditPrice('not_configured_agent'));
                $reader = app()->makeWith(AgentTaskReader::class, ['context' => $this->context('runs.read', 'opaque-actor')]);
                $this->denied(fn () => $reader->status(self::SCHOOL));
                $runner = app()->makeWith(AgentRunner::class, ['context' => $this->context('runs.request', 'opaque-actor')]);
                $this->denied(fn () => $runner->run(new AgentRunRequest('content_script_writer', self::SCHOOL, [])));
                putenv('CONTENT_AI_CREDENTIAL='.str_repeat('wrong', 8));
                $bad = app()->makeWith(ProductionProvenance::class, ['context' => $this->context('agents.read')]);
                $this->expectException(CapabilityUnavailable::class);
                $this->expectExceptionMessage('wire:unauthenticated:not_applied');
                $bad->agentCreditPrice('not_configured_agent');
            });
        } finally {
            $owners->stop();
            putenv($savedUrl === false ? 'CONTENT_AI_URL' : 'CONTENT_AI_URL='.$savedUrl);
            putenv($savedSecret === false ? 'CONTENT_AI_CREDENTIAL' : 'CONTENT_AI_CREDENTIAL='.$savedSecret);
        }
    }

    private function context(string $purpose, ?string $credential = null): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'ai', 'id' => self::SCHOOL, 'purpose' => $purpose], $credential);
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            self::fail('A catalog grant must not authorize AI run operations.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('wire:forbidden:not_applied', $error->reason);
        }
    }
}
