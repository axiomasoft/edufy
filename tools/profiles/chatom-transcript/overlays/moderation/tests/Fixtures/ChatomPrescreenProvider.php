<?php

declare(strict_types=1);

namespace Moderation\Tests\Fixtures;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Moderation\Application\Ports\Ai\AgentRunHandle;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Prescreen\PrescreenVerdictExtractor;
use RuntimeException;

/** Explicit upstream AI/Commerce boundaries. The public prescreen, mapping and owning SQL are real. */
final class ChatomPrescreenProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(EntitlementPort::class, static fn () => new class implements EntitlementPort
        {
            public function isAgentEnabled(string $schoolId, string $agentCode): bool
            {
                $scenario = ChatomPrescreenScenario::read();
                if (($scenario['mode'] ?? null) === 'provider_unavailable') {
                    throw new CapabilityUnavailable('commerce.entitlements.check', 'commerce', 'synthetic_upstream_unavailable');
                }

                return true;
            }

            public function creditGrant(string $schoolId): ?string
            {
                return null;
            }
        });
        $this->app->bind(AgentRunner::class, static fn () => new class implements AgentRunner
        {
            public function run(AgentRunRequest $request): AgentRunHandle
            {
                $scenario = ChatomPrescreenScenario::read();
                file_put_contents(ChatomPrescreenScenario::path().'.effects', json_encode([
                    'prescreen_id' => $request->subjectId, 'school_id' => $request->schoolId,
                    'input_hash' => hash('sha256', json_encode($request->input, JSON_THROW_ON_ERROR)),
                ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
                if (($scenario['mode'] ?? null) === 'agent_exception') {
                    throw new RuntimeException('SYNTHETIC-UPSTREAM-ERROR-TEXT');
                }
                $output = ['verdict' => match ($scenario['mode']) {
                    'held' => 'hold',
                    'rejected' => 'reject',
                    default => 'allow',
                }];
                if (($scenario['mode'] ?? null) === 'rewrite') {
                    $output['content_out'] = $scenario['published_body'];
                }
                if (($scenario['mode'] ?? null) === 'rejected') {
                    $output['reasons'] = ['SYNTHETIC-REJECTION'];
                }
                $task = (string) Str::uuid7();
                app(PrescreenVerdictExtractor::class)->remember($task, $output);

                return new AgentRunHandle($task, 'completed');
            }
        });
    }
}

final class ChatomPrescreenScenario
{
    public static function path(): string
    {
        $root = dirname(__DIR__, 5);
        $expected = $root.'/apps/community/storage/framework/testing/runs/'.TestResourceGuard::runId().'/prescreen-scenario.json';
        $path = getenv('EDUFY_CHATOM_PRESCREEN_SCENARIO');
        if (getenv('APP_ENV') !== 'testing' || $path !== $expected || ! is_file($expected) || is_link($expected)) {
            throw new RuntimeException('Prescreen upstream fixtures require this run\'s regular scenario file.');
        }

        return $expected;
    }

    public static function read(): array
    {
        if (DB::transactionLevel() !== 0 || DB::selectOne('SELECT session_user AS login')->login !== 'moderation_runtime') {
            throw new RuntimeException('Synthetic upstream IO requires moderation_runtime outside SQL locks.');
        }

        return json_decode(file_get_contents(self::path()), true, flags: JSON_THROW_ON_ERROR);
    }
}
