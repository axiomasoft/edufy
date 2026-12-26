<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit;

use AgenTools\Ports\VoicePluginPort;
use AgenTools\Schema\Canonicalizer;
use AgenTools\Schema\CanonProfile;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use Messenger\Application\Voice\ProjectVoiceTranscriptPlayout;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Infrastructure\Unavailable\Domain\UnavailableVoiceTranscriptPlayout;
use Messenger\MessengerServiceProvider;
use Messenger\Presentation\Http\VoiceInteractiveAckController;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VoicePlayoutIntervalMathTest extends TestCase
{
    // Frozen voice-playout-intervals.vectors.json is outside the service test image.
    private const array PORTIONS = [['start' => 0, 'end' => 200], ['start' => 500, 'end' => 730]];

    private const string DISPLAY = 'Сравни ½ и ⅓ 🔎';

    private const array WORDS = [
        ['word' => 'Сравни', 'start' => 0, 'end' => 190],
        ['word' => 'одну', 'start' => 210, 'end' => 490],
        ['word' => 'вторую', 'start' => 510, 'end' => 720],
    ];

    public function test_finalize_preserves_repeated_segments_and_rfc8785_digest(): void
    {
        $segments = [['seg_01', 0, 'да'], ['seg_02', 1, 'да']];
        $text = implode(' ', array_column($segments, 2));
        self::assertSame('да да', $text);
        self::assertSame(9, strlen($text));
        self::assertSame(5, mb_strlen($text, 'UTF-8'));
        self::assertSame('rfc8785-v1', CanonProfile::Rfc8785V1->value);
        $bytes = (new Canonicalizer)->canonicalize($segments);
        self::assertSame('[["seg_01",0,"да"],["seg_02",1,"да"]]', $bytes);
        self::assertSame('sha-256:aea308e9b05f5f897bd34af6e1499514a7eeb9a3b5e78f6251eb734bbbf5c76e',
            'sha-256:'.hash('sha256', $bytes));
    }

    public function test_interruption_known_duration_confirms_only_complete_prefix_words(): void
    {
        self::assertSame(27, strlen(self::DISPLAY));
        self::assertSame(14, mb_strlen(self::DISPLAY, 'UTF-8'));
        self::assertSame(15, intdiv(strlen(mb_convert_encoding(self::DISPLAY, 'UTF-16LE', 'UTF-8')), 2));

        $raw = [...self::PORTIONS, self::PORTIONS[0]];
        $unknown = ProjectVoiceTranscriptPlayout::summarize($raw, 730, 1200);
        self::assertSame([
            'portions' => self::PORTIONS, 'union_played_ms' => 430, 'contiguous_prefix_ms' => 200,
            'unknown_gap_ms' => 300, 'unplayed_tail_ms' => 470, 'heard_transcript' => null,
            'heard_certainty' => 'unknown', 'possibly_heard' => [],
        ], $unknown);
        $mapped = ProjectVoiceTranscriptPlayout::summarize($raw, 730, 1200, self::WORDS);
        self::assertSame('Сравни', $mapped['heard_transcript']);
        self::assertSame('confirmed_prefix', $mapped['heard_certainty']);
        self::assertSame([['word' => 'вторую', 'start' => 510, 'end' => 720, 'certainty' => 'partial']], $mapped['possibly_heard']);
    }

    public function test_streaming_has_no_inferred_tail(): void
    {
        $summary = ProjectVoiceTranscriptPlayout::summarize(self::PORTIONS, 730, null);
        self::assertSame(430, $summary['union_played_ms']);
        self::assertSame(200, $summary['contiguous_prefix_ms']);
        self::assertSame(300, $summary['unknown_gap_ms']);
        self::assertNull($summary['unplayed_tail_ms']);
    }

    public function test_overlaps_adjacency_and_half_open_edges(): void
    {
        $result = ProjectVoiceTranscriptPlayout::summarize([
            ['start' => 300, 'end' => 400], ['start' => 90, 'end' => 180],
            ['start' => 180, 'end' => 200], ['start' => 0, 'end' => 100],
        ], 410, null, [
            ['word' => 'yes', 'start' => 0, 'end' => 200],
            ['word' => 'straddles', 'start' => 200, 'end' => 301],
            ['word' => 'maybe', 'start' => 301, 'end' => 400],
        ]);
        self::assertSame(300, $result['union_played_ms']);
        self::assertSame(110, $result['unknown_gap_ms']);
        self::assertSame('yes', $result['heard_transcript']);
        self::assertSame(['maybe'], array_column($result['possibly_heard'], 'word'));
        self::assertSame(0, ProjectVoiceTranscriptPlayout::summarize([self::PORTIONS[1]])['contiguous_prefix_ms']);
        $this->expectException(InvalidArgumentException::class);
        ProjectVoiceTranscriptPlayout::summarize(self::PORTIONS, 729);
    }

    private function projector(Repository $cache, bool $enabled = true): ProjectVoiceTranscriptPlayout
    {
        $original = Container::getInstance();
        try {
            $app = new Application;
            $app->instance('config', new Config(['messenger' => [
                'voice_playout_enabled' => $enabled, 'chatom' => ['enabled' => false],
            ]]));
            $app->instance('cache.store', $cache);
            (new MessengerServiceProvider($app))->register();
            self::assertSame($enabled, $app->bound(VoicePluginPort::class));
            self::assertSame(! $enabled, $app->make(VoiceTranscriptPlayoutPort::class) instanceof UnavailableVoiceTranscriptPlayout);

            return $app->make(ProjectVoiceTranscriptPlayout::class);
        } finally {
            Container::setInstance($original);
        }
    }

    public function test_enabled_proxy_route_requires_principal_authentication(): void
    {
        $original = Container::getInstance();
        $facades = Facade::getFacadeApplication();
        try {
            $app = new class(dirname(__DIR__, 5).'/apps/community') extends Application
            {
                public function runningInConsole(): bool
                {
                    return false;
                }
            };
            $app->instance('config', new Config(['messenger' => ['voice_playout_enabled' => true, 'chatom' => ['enabled' => false]]]));
            $app->instance('files', new Filesystem);
            $app->instance('env', 'testing');
            $app->instance(TenantSqlCarrierPolicies::class, new TenantSqlCarrierPolicies(
                static fn (string $owner): bool => $owner === MessengerServiceProvider::class));
            foreach ([TenantSqlOwnerExemptions::class, LifecycleRegistrar::class, RetentionReaderRegistrar::class] as $contract) {
                $app->instance($contract, $this->createStub($contract));
            }
            Facade::setFacadeApplication($app);
            Facade::clearResolvedInstance('router');
            $provider = new MessengerServiceProvider($app);
            $provider->register();
            $provider->boot();
            $route = $app->make(Router::class)->getRoutes()->match(
                Request::create('/api/v1/messenger/voice/session_1/interactive/ack', 'POST'));
            self::assertSame(VoiceInteractiveAckController::class, $route->getControllerClass());
            self::assertContains('auth:principal', $route->middleware());
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($facades);
            Container::setInstance($original);
        }
    }

    public function test_voice_disabled_preserves_unavailable_adapter(): void
    {
        $this->projector(new Repository(new ArrayStore), false);
    }

    public function test_projection_normalizes_before_writing_and_fences_revocation(): void
    {
        $cache = new Repository(new ArrayStore);
        $projector = $this->projector($cache);
        $receipt = $projector->project('school', 'channel', 'session', 'u', 'turn', self::DISPLAY,
            [['start' => 0, 'end' => 14]], [...self::PORTIONS, self::PORTIONS[0]], 730,
            totalDurationMs: 1200, wordTimingMap: self::WORDS);
        self::assertSame(self::PORTIONS, $receipt->playedMsRanges);
        self::assertSame('Сравни', $receipt->heardText);
        self::assertSame('confirmed_prefix', $receipt->heardCertainty);

        $next = $this->projector($cache);
        $cut = $next->cutOrRevoke('school', 'channel', 'session', 'u', 'barge_in_interrupted', 200, 0);
        self::assertSame([self::PORTIONS[0]], $cut->playedMsRanges);
        $revoked = $next->cutOrRevoke('school', 'channel', 'session', 'u', 'consent_revoked', null, 1);
        self::assertTrue($revoked->revoked);
        self::assertSame('', $revoked->plannedText);
        $this->expectException(RuntimeException::class);
        $projector->project('school', 'channel', 'session', 'u', 'turn', self::DISPLAY);
    }
}
