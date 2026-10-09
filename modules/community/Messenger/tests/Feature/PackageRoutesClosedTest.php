<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

describe('Chatom package routes closed', function (): void {
    it('returns 403 for chatom.channels.store', function (): void {
        messengerSeedChatom();

        $user = User::factory()->create();

        $response = $this->actingAs(user: $user)
            ->postJson(uri: '/api/v1/chatom/channels', data: [
                'type' => 'edufy_group',
                'memberIds' => [$user->id],
            ]);

        $response->assertForbidden();
    });

    it('returns 403 for chatom.channels.members.store', function (): void {
        messengerSeedChatom();

        $user = User::factory()->create();
        $channelId = (string) Str::uuid7();

        $response = $this->actingAs(user: $user)
            ->postJson(uri: "/api/v1/chatom/channels/{$channelId}/members", data: [
                'userId' => $user->id,
            ]);

        $response->assertForbidden();
    });
});
