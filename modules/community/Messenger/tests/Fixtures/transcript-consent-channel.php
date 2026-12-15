<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Transcript\TranscriptMemberAccess;
use Messenger\Contracts\ChannelKind;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Chatom\TranscriptChannelAccess;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('community');
$input = json_decode($argv[1] ?? throw new InvalidArgumentException('Missing fixture input.'), true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    // Retained host metadata fixture only. No native channel, member, message or runtime authority is fabricated.
    ChannelMeta::query()->create(['chatom_channel_ref' => $input['channel'], 'school_id' => $input['school'],
        'kind' => ChannelKind::Group, 'provisioned_by' => $input['student']]);
    try {
        app(TranscriptChannelAccess::class)->current($input['channel'], $input['student'], 'assistant.synthetic', 'bind');
        throw new RuntimeException('Expected this unprovisioned native transcript composition to refuse.');
    } catch (AuthorizationException $error) {
        return ['denial' => $error->getMessage(), 'member_access_bound' => app()->bound(TranscriptMemberAccess::class)];
    }
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
