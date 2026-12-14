<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AgenTools\Ports\VoicePluginPort;
use AiCore\AiCoreServiceProvider;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Contracts\VoiceSessionHandle;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Contracts\VoiceSessionRequest;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Run\UnmeteredPaymentGuard;
use AiCore\Infrastructure\Voice\Drivers\LoqumVoiceSessionDriver;
use AiCore\Infrastructure\Voice\EdufyLoqumVoicePluginAdapter;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use LogicException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class LoqumVoiceV1DriverTest extends TestCase
{
    private const string PIN = 'sha-256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private VoicePluginPort&MockObject $plugin;
    private EdufyLoqumVoicePluginAdapter&MockObject $host;
    private LoqumVoiceSessionDriver $driver;
    private VoiceSessionRequest $request;

    private function prepareDriver(): void
    {
        $this->plugin = $this->createMock(VoicePluginPort::class);
        $this->host = $this->createMock(EdufyLoqumVoicePluginAdapter::class);
        $this->driver = new LoqumVoiceSessionDriver($this->plugin, $this->host);
        $this->request = new VoiceSessionRequest('ref', 'learner');
    }

    private function lostOpen(bool $closed): void
    {
        $this->host->expects(self::once())->method('authorize')->with($this->request)
            ->willReturn(['pricing_decision' => 'free', 'profile' => 'lab', 'state' => []]);
        $this->plugin->expects(self::once())->method('capabilities')->willReturn([
            'contract' => 'voice-capabilities/1', 'capabilities_digest' => self::PIN, 'features' => ['live_audio' => 'ready'],
        ]);
        $this->plugin->expects(self::once())->method('openSession')
            ->with(['host' => ['session_ref' => 'ref'], 'host_capabilities_digest' => self::PIN])
            ->willThrowException(new RuntimeException('lost response'));
        $view = ['session_id' => 'room', 'media_epoch' => 1, 'capabilities_digest' => self::PIN,
            'request_digest' => 'sha-256:'.str_repeat('b', 64), 'status' => $closed ? 'closed' : 'active'];
        $this->plugin->expects(self::once())->method('findSessionByRef')->with('ref')->willReturn($view);
        $this->host->expects(self::once())->method('pin')->with(new VoiceSessionHandle('room', $this->request->hostContext()),
            'school_lesson', $view);
    }

    public function test_lost_open_recovers_the_pinned_session_without_reopening(): void
    {
        $this->prepareDriver();
        $this->lostOpen(false);
        self::assertSame('room', $this->driver->open($this->request)->externalSessionId);
    }

    public function test_closed_recovery_reads_usage_and_never_resurrects_the_room(): void
    {
        $this->prepareDriver();
        $this->lostOpen(true);
        $this->host->expects(self::once())->method('closeMedia')->willReturn('attempt');
        $this->plugin->expects(self::once())->method('readUsageReceipt')->with('room', 'attempt')->willReturn(null);
        $this->expectExceptionMessage('session_closed');
        $this->driver->open($this->request);
    }

    public function test_paid_voice_is_rejected_before_any_transport(): void
    {
        $this->prepareDriver();
        $this->host->expects(self::once())->method('authorize')->willReturn(['pricing_decision' => 'paid', 'profile' => 'lab']);
        $this->plugin->expects(self::never())->method('capabilities');
        $this->plugin->expects(self::never())->method('openSession');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('PAID_VOICE_DISABLED_V1');
        $this->driver->open($this->request);
    }

    public function test_stale_media_can_retry_once_with_the_same_generation_and_host_reference(): void
    {
        $this->prepareDriver();
        $this->host->expects(self::never())->method('pin');
        $request = ['host_generation_ref' => 'opaque', 'media_epoch' => 1, 'speak_key' => 's', 'binding_key' => 'b',
            'response_ref' => 'r', 'response_version' => 1, 'response_hash' => self::PIN, 'display_text' => '½', 'spoken_text' => 'half'];
        $calls = [];
        $this->plugin->expects(self::exactly(2))->method('speak')->willReturnCallback(
            static function (string $room, array $payload) use (&$calls): array {
                self::assertSame('room', $room);
                $calls[] = $payload;
                if (count($calls) === 1) {
                    throw new RuntimeException('stale_media_epoch', 409);
                }

                return ['host_generation_ref' => 'opaque', 'generation_epoch' => 1, 'speak_key' => 's'];
            });
        $this->plugin->expects(self::once())->method('findSessionByRef')->with('ref')
            ->willReturn(['session_id' => 'room', 'media_epoch' => 2, 'generation_epoch' => 0]);
        $reply = $this->driver->speak('room', 'ref', 0, $request);
        self::assertSame([$request, array_replace($request, ['media_epoch' => 2])], $calls);
        self::assertSame('opaque', $reply['host_generation_ref']);
        self::assertSame(2, $reply['media_epoch']);
    }

    public function test_changed_generation_blocks_stale_media_retry(): void
    {
        $this->prepareDriver();
        $this->host->expects(self::never())->method('pin');
        $this->plugin->expects(self::once())->method('speak')->willThrowException(new RuntimeException('stale_media_epoch', 409));
        $this->plugin->expects(self::once())->method('findSessionByRef')
            ->willReturn(['session_id' => 'room', 'media_epoch' => 2, 'generation_epoch' => 1]);
        $this->expectExceptionMessage('stale_media_epoch');
        $this->driver->speak('room', 'ref', 0, ['media_epoch' => 1]);
    }

    public function test_lost_speak_cannot_accept_another_generations_echo(): void
    {
        $this->prepareDriver();
        $this->host->expects(self::never())->method('pin');
        $this->plugin->expects(self::once())->method('speak')->willThrowException(new RuntimeException('lost'));
        $this->plugin->expects(self::once())->method('findSpeak')->with('room', 's')
            ->willReturn(['host_generation_ref' => 'other', 'generation_epoch' => 1, 'speak_key' => 's']);
        $this->expectExceptionMessage('voice_generation_conflict');
        $this->driver->speak('room', 'ref', 0, ['host_generation_ref' => 'opaque', 'speak_key' => 's', 'media_epoch' => 1]);
    }

    public function test_withdrawal_closes_both_media_and_transport_even_if_interrupt_fails(): void
    {
        $this->prepareDriver();
        $handle = new VoiceSessionHandle('room', $this->request->hostContext());
        $this->plugin->expects(self::once())->method('interrupt')->with('room', [
            'generation_epoch' => 3, 'media_epoch' => 2, 'reason' => 'consent_withdrawn',
        ])->willThrowException(new RuntimeException('interrupt lost'));
        $this->host->expects(self::once())->method('closeMedia')->with($handle, 'consent_withdrawn')->willReturn('attempt');
        $this->plugin->expects(self::once())->method('closeSession')->with('room', 'consent_withdrawn')->willReturn([]);
        $this->plugin->expects(self::once())->method('readUsageReceipt')->with('room', 'attempt')->willReturn(null);
        $this->expectExceptionMessage('interrupt lost');
        $this->driver->closeSession($handle, 'consent_withdrawn', 3, 2);
    }

    public function test_enabled_voice_resolves_the_pinned_driver_and_uses_worker_finalization(): void
    {
        $previous = Container::getInstance();
        try {
            $app = new Application();
            $app->instance('config', new Repository(['aicore' => ['voice' => ['loqum_enabled' => true, 'driver' => 'loqum']]]));
            $plugin = $this->createMock(VoicePluginPort::class);
            $app->instance(VoicePluginPort::class, $plugin);
            $provider = new AiCoreServiceProvider($app);
            (new ReflectionMethod($provider, 'registerVoice'))->invoke($provider);
            $driver = $app->make(VoiceSessionPort::class);
            self::assertInstanceOf(LoqumVoiceSessionDriver::class, $driver);
            $plugin->expects(self::never())->method('finalizeUtterance');
            $plugin->expects(self::once())->method('openUtterance')
                ->with('room', 'input', ['mode' => 'live_stream', 'media_epoch' => 1])->willReturn(['status' => 'open']);
            self::assertSame(['status' => 'open'], $driver->openLiveStream('room', 'input', ['media_epoch' => 1]));
        } finally {
            Container::setInstance($previous);
        }
    }

    public function test_disabled_plugin_is_not_resolved_by_text_lessons(): void
    {
        $previous = Container::getInstance();
        try {
            $app = new Application();
            $app->instance('config', new Repository(['aicore' => ['voice' => ['loqum_enabled' => false, 'driver' => 'loqum']]]));
            $provider = new AiCoreServiceProvider($app);
            (new ReflectionMethod($provider, 'registerVoice'))->invoke($provider);
            self::assertFalse($app->bound(VoicePluginPort::class));
            ReserveRunIntent::assertTextOnly('tutor_chat_text');
            (new UnmeteredPaymentGuard())->assertAdmittedForPublication(
                new AiTask(['agent_code' => 'tutor_chat_text', 'pricing_decision' => 'free']), null,
            );
            self::assertFalse($app->resolved(LoqumVoiceSessionDriver::class));
            $this->expectExceptionMessage('VOICE_LOQUM_DISABLED');
            $app->make(LoqumVoiceSessionDriver::class)->open(new VoiceSessionRequest('ref', 'learner'));
        } finally {
            Container::setInstance($previous);
        }
    }
}
