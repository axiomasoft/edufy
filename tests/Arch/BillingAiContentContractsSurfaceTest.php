<?php

declare(strict_types=1);

namespace Tests\Arch;

use AiCore\Contracts\CrisisDetectionParser;
use AiCore\Contracts\CrisisDetectionResult;
use AiCore\Contracts\KnowledgeMapEntryData;
use AiCore\Contracts\KnowledgeProfile;
use Billing\Contracts\BalanceCheckpointData;
use Billing\Contracts\CreditEntryData;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\CreditLedgerQuery;
use ContentStudio\Contracts\ProviderDispatchJobRef;
use ContentStudio\Contracts\ProviderDispatchOutcome;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use Edufy\Kernel\Support\ModulePath;
use Illuminate\Support\Facades\File;
use ReflectionNamedType;
use Tests\TestCase;

final class BillingAiContentContractsSurfaceTest extends TestCase
{
    /** @var list<string> */
    private const CONTRACT_MODULES = ['Billing', 'AiCore', 'ContentStudio'];

    public function test_billing_ai_content_contracts_do_not_expose_owner_models(): void
    {
        $leaks = [];
        foreach (self::CONTRACT_MODULES as $module) {
            $contractsPath = ModulePath::resolve(base_path(), "{$module}/src/Contracts");
            if (! is_dir($contractsPath)) {
                continue;
            }
            foreach (File::allFiles($contractsPath) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                $path = str_replace(base_path().'/', '', $file->getPathname());
                if (preg_match('/\\\\Domain\\\\Models\\\\/', $source) === 1) {
                    $leaks[] = $path.': Domain\\Models';
                }
                if (preg_match('/Illuminate\\\\Database\\\\Eloquent\\\\/', $source) === 1) {
                    $leaks[] = $path.': Eloquent';
                }
            }
        }

        self::assertSame([], $leaks);
    }

    public function test_public_ledger_and_profile_methods_return_contract_facts(): void
    {
        self::assertSame(CreditEntryData::class, $this->namedReturn(CreditLedger::class, 'consume'));
        self::assertSame(BalanceCheckpointData::class, $this->namedReturn(CreditLedgerQuery::class, 'lastCheckpoint'));
        self::assertSame(KnowledgeMapEntryData::class, $this->namedReturn(KnowledgeProfile::class, 'applyRunResult'));

        $outcome = ProviderDispatchOutcome::dispatched(job: new ProviderDispatchJobRef(
            jobId: '00000000-0000-4000-8000-000000000001',
            aiTaskId: '00000000-0000-4000-8000-000000000002',
            providerAdapter: 'fake',
            jobType: 'video_gen',
        ));
        self::assertInstanceOf(ProviderDispatchJobRef::class, $outcome->job);
        self::assertNotInstanceOf(VidGenerationJob::class, $outcome->job);
    }

    public function test_moderation_does_not_import_aicore_crisis_agent(): void
    {
        $leaks = [];
        foreach (File::allFiles(base_path('modules/moderation/Moderation/src')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            $path = str_replace(base_path().'/', '', $file->getPathname());
            if (preg_match('/AiCore\\\\Infrastructure\\\\Agents\\\\CrisisAgent/', $source) === 1) {
                $leaks[] = $path;
            }
        }

        self::assertSame([], $leaks);
    }

    public function test_crisis_detection_parser_is_public_contract(): void
    {
        self::assertTrue(interface_exists(CrisisDetectionParser::class));
        self::assertTrue(class_exists(CrisisDetectionResult::class));
    }

    private function namedReturn(string $class, string $method): string
    {
        $type = (new \ReflectionMethod($class, $method))->getReturnType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);

        return $type->getName();
    }
}
