<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Voice;

use AgenTools\Ports\VoicePluginPort;
use AiCore\AiCoreServiceProvider;
use AiCore\Infrastructure\Context\HmacPromptPrefixCache;
use AiCore\Infrastructure\Voice\DatabaseLiveVoiceContinuity;
use AiCore\Infrastructure\Voice\Drivers\LoqumVoiceSessionDriver;
use AiCore\Infrastructure\Voice\EdufyLoqumVoicePluginAdapter;
use AiCore\Tests\Unit\LoadsKnowKit;
use ContentStudio\ContentStudioServiceProvider;
use ContentStudio\Infrastructure\KnowKit\DirectKnowKitRetrievalAdapter;
use ContentStudio\Infrastructure\KnowKit\R1VerbatimOverlapGate;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Foundation\Application;
use KnowKit\Domain\Layers\DisclosureMode;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once dirname(__DIR__, 2).'/Unit/KnowKitSummaryOnlyFiveInvariantsTest.php';

final class Phase04ExitVoiceAndKnowKitSmokeTest extends TestCase
{
    use LoadsKnowKit;

    public function test_only_current_summary_reaches_one_confirmed_voice_generation(): void
    {
        $previous = Container::getInstance();
        try {
            $app = new Application;
            $config = new Config;
            $app->instance('config', $config);
            $app->instance(Cache::class, new Repository(new ArrayStore));
            foreach ([false, true] as $enabled) {
                $config->set('contentstudio.knowkit_retrieval_enabled', $enabled);
                $config->set('aicore.prompt_cache_enabled', $enabled);
                foreach ([new ContentStudioServiceProvider($app), new AiCoreServiceProvider($app)] as $provider) {
                    (new ReflectionMethod($provider, 'registerUnavailableAdapters'))->invoke($provider);
                }
                self::assertSame($enabled, $app->bound(DirectKnowKitRetrievalAdapter::class));
                self::assertSame($enabled, $app->bound(HmacPromptPrefixCache::class));
            }
            $adapter = $app->make(DirectKnowKitRetrievalAdapter::class);
            $cache = $app->make(HmacPromptPrefixCache::class);
        } finally {
            Container::setInstance($previous);
        }

        $school = 'school:11111111-1111-4111-8111-111111111111';
        $summary = 'При x ≠ 0 дробь x/x равна 1';
        $index = [
            R1VerbatimOverlapGate::build($school, 'teacher', 'B', 1, 'secret', 'only-B'),
            R1VerbatimOverlapGate::build($school, 'student', 'A7:2', 7, 'source', $summary, [$summary]),
        ];
        $hits = $adapter->search($school, 'student', 'only-B', $index, fn () => DisclosureMode::SummaryOnly, 1, 100);
        self::assertSame('A7:2', $hits[0]['source_id']);
        self::assertSame($summary, $hits[0]['text']);

        $context = [
            'source_rev_set_digest' => 'sha256:'.hash('sha256', 'A7:2@7'),
            'layer_stack_digest' => 'sha256:'.hash('sha256', 'lesson'), 'assessment_state_rev' => 1,
            'model_revision' => 'lab-v1', 'compiler_version' => '1.0.0', 'hash_profile' => 'rfc8785-v1',
            'locale' => 'ru-RU', 'prefix_sha256' => 'sha256:'.hash('sha256', $summary),
        ];
        $epoch = 1;
        $authorize = static function () use ($school, &$epoch): array {
            return [
                'tenant_scope' => $school, 'class_id' => '22222222-2222-4222-8222-222222222222',
                'learner_scope' => 'learner:33333333-3333-4333-8333-333333333333',
                'audience_role' => 'student', 'audience_proof' => 'student', 'revocation_epoch' => $epoch,
            ];
        };
        $grant = static fn (string $id, int $rev): ?int => $id === 'A7:2' && $rev === 7 ? 1 : null;
        self::assertTrue($cache->put('secret', $context, $authorize, $grant, $hits[0]['text'], [
            ['source_id' => $hits[0]['source_id'], 'source_rev' => $hits[0]['source_rev'], 'max_emitted_rung' => 1],
        ]));
        $spoken = $cache->get('secret', $context, $authorize, $grant);
        self::assertSame($summary, $spoken);

        $plugin = $this->createMock(VoicePluginPort::class);
        $driver = new LoqumVoiceSessionDriver($plugin, $this->createStub(EdufyLoqumVoicePluginAdapter::class));
        $voice = new DatabaseLiveVoiceContinuity($driver);
        $key = hash('sha256', 'binding');
        $state = ['bindings' => [], 'epoch' => 0, 'pending_speak' => $key];
        $utterance = ['id' => 'input', 'turn_id' => 'turn', 'auth_revision' => 1, 'context_revision' => 1];
        $binding = (new ReflectionMethod($voice, 'createBinding'))->invokeArgs($voice, [
            &$state, $utterance, 'binding', ['response_version' => 1, 'planned_text' => $spoken],
        ]);
        self::assertSame(0, $state['epoch']);
        $request = ['host_generation_ref' => $binding['host_generation_ref'], 'speak_key' => 'speech',
            'binding_key' => 'binding', 'media_epoch' => 1, 'spoken_text' => $binding['planned_text']];
        $plugin->expects(self::once())->method('speak')->with('room', $request)->willReturn($request + ['generation_epoch' => 1]);
        $reply = $driver->speak('room', 'lesson', $state['epoch'], $request);
        (new ReflectionMethod($voice, 'confirmGeneration'))->invokeArgs($voice, [&$state, $key, $reply]);
        self::assertSame(1, $state['bindings'][$key]['epoch']);
        self::assertArrayNotHasKey('pending_speak', $state);

        ++$epoch;
        self::assertNull($cache->get('secret', $context, $authorize, $grant));
    }
}
