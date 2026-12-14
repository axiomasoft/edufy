<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AgenTools\Ports\VoicePluginPort;
use AiCore\Contracts\VoiceSessionPort;
use AiCore\Infrastructure\Voice\DatabaseLiveVoiceContinuity;
use AiCore\Infrastructure\Voice\Drivers\LoqumVoiceSessionDriver;
use AiCore\Infrastructure\Voice\EdufyLoqumVoicePluginAdapter;
use Edufy\Wire\WireException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class DatabaseLiveVoiceEpochFixTest extends TestCase
{
    private const array VIEW = [
        'input_key' => 'in_7',
        'hash_profile' => 'rfc8785-v1',
        'segments' => [
            ['segment_id' => 'seg_01', 'position' => 0, 'text' => 'да', 'start_ms' => 0, 'end_ms' => 210],
            ['segment_id' => 'seg_02', 'position' => 1, 'text' => 'да', 'start_ms' => 260, 'end_ms' => 480],
        ],
        'segments_digest' => 'sha-256:aea308e9b05f5f897bd34af6e1499514a7eeb9a3b5e78f6251eb734bbbf5c76e',
    ];

    public function test_reservation_does_not_consume_first_generation(): void
    {
        $continuity = new DatabaseLiveVoiceContinuity($this->createStub(VoiceSessionPort::class));
        $state = ['epoch' => 0, 'bindings' => []];
        $utterance = ['id' => 'u', 'turn_id' => 't', 'auth_revision' => 1, 'context_revision' => 2];
        $create = new ReflectionMethod($continuity, 'createBinding');
        $reserved = $create->invokeArgs($continuity, [&$state, $utterance, 'bind_u', ['response_version' => 0]]);
        self::assertSame(0, $state['epoch']);
        self::assertSame(0, $reserved['epoch']);
        self::assertNull($reserved['host_generation_ref']);
        $first = $create->invokeArgs($continuity, [&$state, $utterance, 'speech', ['response_version' => 1]]);
        self::assertSame(1, $first['epoch']);
        self::assertSame(1, $state['epoch']);
        $create->invokeArgs($continuity, [&$state, $utterance, 'next', ['response_version' => 0]]);
        self::assertSame(1, $state['epoch']);
    }

    public function test_remote_epoch_is_committed_only_after_speak_echo(): void
    {
        $plugin = $this->createMock(VoicePluginPort::class);
        $driver = new LoqumVoiceSessionDriver($plugin, $this->createStub(EdufyLoqumVoicePluginAdapter::class));
        $continuity = new DatabaseLiveVoiceContinuity($driver);
        $state = ['epoch' => 0, 'bindings' => [], 'pending_speak' => hash('sha256', 'binding')];
        $utterance = ['id' => 'u', 'turn_id' => 't', 'auth_revision' => 1, 'context_revision' => 2];
        $create = new ReflectionMethod($continuity, 'createBinding');
        $create->invokeArgs($continuity, [&$state, $utterance, 'bind_u', ['response_version' => 0]]);
        $binding = $create->invokeArgs($continuity, [&$state, $utterance, 'binding', ['response_version' => 1]]);
        self::assertSame(0, $state['epoch']);
        self::assertNotEmpty($binding['host_generation_ref']);
        $request = ['host_generation_ref' => $binding['host_generation_ref'], 'speak_key' => 's', 'media_epoch' => 1];
        $plugin->expects(self::once())->method('speak')->with('room', $request)->willReturn($request + ['generation_epoch' => 1]);
        $reply = $driver->speak('room', 'session', $state['epoch'], $request);
        (new ReflectionMethod($continuity, 'confirmGeneration'))->invokeArgs($continuity, [&$state, $state['pending_speak'], $reply]);
        self::assertSame(1, $state['epoch']);
        self::assertSame(1, $state['bindings'][hash('sha256', 'binding')]['epoch']);
        self::assertArrayNotHasKey('pending_speak', $state);
    }

    public function test_repeated_text_preserves_both_segment_identities_and_nfc(): void
    {
        $continuity = new DatabaseLiveVoiceContinuity($this->createStub(VoiceSessionPort::class));
        $verify = new ReflectionMethod($continuity, 'verifiedTranscript');
        self::assertSame([self::VIEW['segments_digest'], 'да да'], $verify->invoke($continuity, self::VIEW));
        $view = self::VIEW;
        $view['segments'][0]['text'] = "и\u{0306}";
        $view['segments_digest'] = 'sha-256:'.hash('sha256', '[["seg_01",0,"й"],["seg_02",1,"да"]]');
        self::assertSame([$view['segments_digest'], 'й да'], $verify->invoke($continuity, $view));
    }

    public function test_invalid_view_is_rejected_before_turn_creation(): void
    {
        $continuity = new DatabaseLiveVoiceContinuity($this->createStub(VoiceSessionPort::class));
        foreach (['segments_digest' => 'sha-256:'.str_repeat('0', 64), 'hash_profile' => 'unknown'] as $field => $value) {
            try {
                $continuity->finalizeUtteranceIntoTurn('school', 'session', 'in_7', [$field => $value] + self::VIEW, 1, 2);
                self::fail('Accepted an invalid '.$field);
            } catch (WireException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function test_unknown_closure_is_terminal(): void
    {
        $continuity = new DatabaseLiveVoiceContinuity($this->createStub(VoiceSessionPort::class));
        $normalize = new ReflectionMethod($continuity, 'closureReason');
        foreach (['source_revoked', 'response_superseded', 'session_closed', 'consent_withdrawn', 'media_reset',
            'stream_timeout', 'reaped'] as $reason) {
            self::assertSame($reason, $normalize->invoke($continuity, $reason));
        }
        self::assertSame('terminal_unknown', $normalize->invoke($continuity, 'future_reason'));
    }
}
