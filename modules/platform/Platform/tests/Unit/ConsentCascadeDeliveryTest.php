<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Platform\Infrastructure\Unavailable\Domain\UnavailableLifecycleAuthority;

it('fails closed in UnavailableLifecycleAuthority across submit, ack, and remote dispatch', function (): void {
    $adapter = new UnavailableLifecycleAuthority;

    try {
        $adapter->authorizeLifecycleSubmit('identity', 'u1', 'u1', 'erasure', null, []);
        $this->fail('Expected CapabilityUnavailable.');
    } catch (CapabilityUnavailable $e) {
        expect($e->getMessage())->toContain('platform.lifecycle.authority');
    }

    try {
        $adapter->authorizeLifecycleAck('ai', 'ai', 'cmd-1', 1);
        $this->fail('Expected CapabilityUnavailable.');
    } catch (CapabilityUnavailable $e) {
        expect($e->getMessage())->toContain('platform.lifecycle.ack_authority');
    }

    try {
        $adapter->dispatchRemoteOwnerCommand('ai', 'cmd-1', 'u1', 1, []);
        $this->fail('Expected CapabilityUnavailable.');
    } catch (CapabilityUnavailable $e) {
        expect($e->getMessage())->toContain('platform.lifecycle.remote_dispatch');
    }
});
