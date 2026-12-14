<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit;

use AgenTools\Ports\VoicePluginPort;
use Closure;
use Edufy\Runtime\Auth\PrincipalUser;
use Illuminate\Auth\Access\Gate;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Messenger\Application\Voice\VoiceEventGapRecovery;
use Messenger\Presentation\Http\VoiceInteractiveAckController;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VoiceInteractiveAckAndGapTest extends TestCase
{
    private ?Closure $listener = null;

    private const array ACK = [
        'command_id' => 'cmd_1', 'ack_key' => 'ack_1', 'status' => 'applied',
        'command_revision' => 1, 'generation_epoch' => 2, 'observed_through_seq' => 41,
    ];

    private function controller(VoicePluginPort $voice): VoiceInteractiveAckController
    {
        $gate = new Gate(new Container, static fn () => null);
        $gate->define('messenger.voice.session-member',
            static fn (PrincipalUser $user, string $session): bool => $session === 'session_1');
        $gate->define('messenger.voice.interactive.ack',
            static fn (PrincipalUser $user, string $session): bool => $user->getAuthIdentifier() === 'student_1');

        return new VoiceInteractiveAckController($voice, $gate);
    }

    /** @param array<string, mixed> $body */
    private function request(?string $account = 'student_1', array $body = self::ACK): Request
    {
        $request = Request::create('/api/v1/messenger/voice/session_1/interactive/ack', 'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body + ['participant_identity' => 'impostor', 'image_version' => 'old'], JSON_THROW_ON_ERROR));
        $request->setUserResolver(static fn () => $account === null ? null :
            new PrincipalUser($account, 'community', 1, 1, gmdate('c', time() + 300)));

        return $request;
    }

    public function test_ack_uses_only_the_principal_and_returns_deduplication_sequence(): void
    {
        $voice = $this->createMock(VoicePluginPort::class);
        $voice->expects(self::once())->method('acknowledgeInteractiveCommand')
            ->with('session_1', self::identicalTo(self::ACK + ['participant_identity' => 'student_1']))
            ->willReturn(['event_seq' => 44]);
        $response = ($this->controller($voice))($this->request(), 'session_1');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['event_seq' => 44], $response->getData(true));
    }

    public function test_unauthenticated_nonmember_denied_and_invalid_ack_do_not_reach_gateway(): void
    {
        $voice = $this->createMock(VoicePluginPort::class);
        $voice->expects(self::never())->method('acknowledgeInteractiveCommand');
        $ack = $this->controller($voice);
        self::assertSame(401, $ack($this->request(null), 'session_1')->getStatusCode());
        self::assertSame(403, $ack($this->request(), 'other_session')->getStatusCode());
        self::assertSame(403, $ack($this->request('observer'), 'session_1')->getStatusCode());
        self::assertSame(422, $ack($this->request(body: ['command_revision' => -1] + self::ACK), 'session_1')->getStatusCode());
    }

    public function test_revocation_at_42_and_stale_image_clears_highlight_immediately(): void
    {
        $voice = $this->createMock(VoicePluginPort::class);
        $voice->expects(self::exactly(2))->method('acknowledgeInteractiveCommand')
            ->willReturnOnConsecutiveCalls(
                ['status' => 409, 'error' => 'command_revoked', 'seq' => 42],
                self::throwException(new RuntimeException('Loqum gateway error 409: {"detail":{"code":"command_revoked","reason":"image_version_changed"}}', 409)),
            );
        $ack = $this->controller($voice);
        foreach ([41, 43] as $seq) {
            $response = $ack($this->request(body: ['observed_through_seq' => $seq] + self::ACK), 'session_1');
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(['error' => 'command_revoked', 'action' => 'remove_highlight', 'command_id' => 'cmd_1'],
                $response->getData(true));
        }
    }

    public function test_subscribe_before_snapshot_discards_through_48_and_never_revives_command(): void
    {
        $state = new VoiceEventGapRecovery('session_1', 41, [['command_id' => 'absent']]);
        $stale = ['seq' => 43, 'type' => 'interactive.command', 'payload' => ['command_id' => 'cmd_1']];
        $new = ['generation_epoch' => 2, 'host_generation_ref' => 'gen_2',
            'command_id' => 'new', 'command_revision' => 1, 'payload' => []];
        $state->receive($stale);
        self::assertTrue($state->hasGap());
        self::assertSame(41, $state->cursor());
        $voice = $this->createMock(VoicePluginPort::class);
        $voice->expects(self::once())->method('pullEvents')->with('session_1', 41)
            ->willReturnCallback(function () use ($state, $stale, $new): array {
                $listener = $this->listener;
                self::assertNotNull($listener, 'pullEvents was called before subscribe');
                $listener(['seq' => 42, 'type' => 'interactive.revoke', 'payload' => ['command_id' => 'cmd_1']]);
                $listener($stale);
                $listener(['seq' => 48, 'type' => 'interactive.command', 'command_id' => 'obsolete']);
                $listener(['event_id' => 'evt_49', 'session_id' => 'session_1', 'seq' => 49,
                    'type' => 'interactive.command', 'source' => 'server', 'payload' => $new,
                    'ts_wall' => '2026-12-15T00:00:00+00:00']);
                self::assertSame(41, $state->cursor());
                self::assertSame([['command_id' => 'absent']], $state->activeCommands());

                return ['snapshot_seq' => 48, 'active_commands' => [['command_id' => 'kept']],
                    'tombstones' => [['command_id' => 'cmd_1', 'revoked_seq' => 42]]];
            });
        $state->recover($voice, function (string $sessionId, callable $receive): void {
            self::assertSame('session_1', $sessionId);
            $this->listener = $receive(...);
        });
        self::assertSame(49, $state->cursor());
        self::assertFalse($state->hasGap());
        self::assertSame([['command_id' => 'kept'], $new], $state->activeCommands());
        $state->receive(['seq' => 50] + $stale);
        self::assertSame(50, $state->cursor());
        self::assertSame(['kept', 'new'], array_column($state->activeCommands(), 'command_id'));
    }

    public function test_ordered_replay_fills_only_contiguous_gaps(): void
    {
        $state = new VoiceEventGapRecovery('s', 41, [['command_id' => 'cmd_1']]);
        $state->receive(['seq' => 43, 'type' => 'interactive.command', 'payload' => ['command_id' => 'cmd_1']]);
        $state->receive(['seq' => 45, 'type' => 'interactive.command', 'command' => ['command_id' => 'later']]);
        $voice = $this->createMock(VoicePluginPort::class);
        $voice->expects(self::once())->method('pullEvents')->with('s', 41)->willReturn([
            'events' => [['seq' => 42, 'type' => 'interactive.revoke', 'payload' => ['command_id' => 'cmd_1']]],
        ]);
        $state->recover($voice, static function (): void {});
        self::assertSame(43, $state->cursor());
        self::assertSame([], $state->activeCommands());
        self::assertTrue($state->hasGap());
        $state->receive(['seq' => 44, 'type' => 'interrupt_ack']);
        self::assertSame(45, $state->cursor());
        self::assertSame(['later'], array_column($state->activeCommands(), 'command_id'));
    }
}
