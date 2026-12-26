<?php

declare(strict_types=1);

namespace Messenger\Application\Voice;

use AgenTools\Ports\VoicePluginPort;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * One live subscription per session. A gap freezes delivery at the last contiguous seq.
 *
 * @phpstan-type Command array{command_id: string, ...}
 * @phpstan-type Event array{seq: int, type: string, ...}
 */
final class VoiceEventGapRecovery
{
    /** @var array<int, Event> */
    private array $buffer = [];

    /** @var array<string, Command> */
    private array $active = [];

    /** @var array<string, true> */
    private array $revoked = [];

    private bool $recovering = false;

    private bool $subscribed = false;

    /** @param list<Command> $activeCommands */
    public function __construct(
        private readonly string $sessionId,
        private int $cursor = 0,
        array $activeCommands = [],
    ) {
        if ($cursor < 0 || $sessionId === '') {
            throw new InvalidArgumentException('invalid_voice_cursor');
        }
        foreach ($activeCommands as $command) {
            $this->active[$command['command_id']] = $command;
        }
    }

    /** @phpstan-assert Event $event */
    private function validateEvent(mixed $event): void
    {
        if (! is_array($event) || ! is_int($event['seq'] ?? null) || ! is_string($event['type'] ?? null)) {
            throw new UnexpectedValueException('invalid_voice_event');
        }
        if (($event['session_id'] ?? $this->sessionId) !== $this->sessionId) {
            throw new UnexpectedValueException('voice_session_mismatch');
        }
    }

    /** @phpstan-assert Command $command */
    private function validateCommand(mixed $command): void
    {
        if (! is_array($command) || ! is_string($command['command_id'] ?? null) || $command['command_id'] === '') {
            throw new UnexpectedValueException('invalid_voice_command');
        }
    }

    public function receive(mixed $event): void
    {
        $this->validateEvent($event);
        if ($event['seq'] > $this->cursor) {
            $this->buffer[$event['seq']] ??= $event;
        }
        if (! $this->recovering) {
            $this->drain();
        }
    }

    /**
     * The subscriber must install the listener before returning. Deliveries during
     * pullEvents stay buffered even if the missing sequence arrives in the meantime.
     *
     * @param  callable(string, callable(Event): void): void  $subscribe
     */
    public function recover(VoicePluginPort $voice, callable $subscribe): void
    {
        $this->recovering = true;
        try {
            if (! $this->subscribed) {
                $subscribe($this->sessionId, $this->receive(...));
                $this->subscribed = true;
            }
            $page = $voice->pullEvents($this->sessionId, $this->cursor);
            $events = $page['events'] ?? (isset($page['snapshot_seq']) ? [] : null);
            if (! is_array($events)) {
                throw new UnexpectedValueException('invalid_voice_events');
            }
            if (isset($page['snapshot_seq'])) {
                $this->replaceSnapshot($page);
            }
            foreach ($events as $event) {
                $this->receive($event);
            }
        } finally {
            $this->recovering = false;
        }
        $this->drain();
    }

    /** @param array<string, mixed> $page */
    private function replaceSnapshot(array $page): void
    {
        $seq = $page['snapshot_seq'];
        if (! is_int($seq) || $seq < $this->cursor
            || ($page['session_id'] ?? $this->sessionId) !== $this->sessionId
            || ! is_array($page['tombstones'] ?? null) || ! is_array($page['active_commands'] ?? null)) {
            throw new UnexpectedValueException('invalid_voice_snapshot');
        }
        $revoked = $this->revoked;
        foreach ($page['tombstones'] as $tombstone) {
            $id = is_array($tombstone) ? ($tombstone['command_id'] ?? null) : $tombstone;
            if (! is_string($id) || $id === '') {
                throw new UnexpectedValueException('invalid_voice_tombstone');
            }
            $revoked[$id] = true;
        }
        $active = [];
        foreach ($page['active_commands'] as $command) {
            $this->validateCommand($command);
            if (! isset($revoked[$command['command_id']])) {
                $active[$command['command_id']] = $command;
            }
        }
        foreach ($this->buffer as $number => $_) {
            if ($number <= $seq) {
                unset($this->buffer[$number]);
            }
        }
        $this->revoked = $revoked;
        $this->active = $active;
        $this->cursor = $seq;
    }

    private function drain(): void
    {
        while (isset($this->buffer[$this->cursor + 1])) {
            $event = $this->buffer[$this->cursor + 1];
            if (in_array($event['type'], ['interactive.revoke', 'interactive.command'], true)) {
                $command = $event['command'] ?? (is_array($event['payload'] ?? null) ? $event['payload'] : $event);
                $this->validateCommand($command);
                $id = $command['command_id'];
                if ($event['type'] === 'interactive.revoke') {
                    $this->revoked[$id] = true;
                    unset($this->active[$id]);
                } elseif (! isset($this->revoked[$id])) {
                    $this->active[$id] = $command;
                }
            }
            $this->cursor++;
            unset($this->buffer[$this->cursor]);
        }
    }

    public function cursor(): int
    {
        return $this->cursor;
    }

    public function hasGap(): bool
    {
        return $this->buffer !== [];
    }

    /** @return list<Command> */
    public function activeCommands(): array
    {
        return array_values($this->active);
    }
}
