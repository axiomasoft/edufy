<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Stages;

use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Contracts\RejectionReason;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessagePlugin;
use Edufy\Kernel\Tenancy\TenantContext;
use Messenger\Contracts\CommunityEntitlementDecision;
use Messenger\Contracts\CommunityEntitlementsPort;

final readonly class ValidateTariffEntitlementStage implements Stage
{
    public function __construct(private CommunityEntitlementsPort $entitlements, private TenantContext $tenant, private ChannelSnapshotReader $channels) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        if (! $command instanceof MessagePipeData && ! $command instanceof EditMessageInput) {
            return;
        }

        $required = [];
        foreach ($command->content()?->extensionNodes() ?? [] as $node) {
            $feature = match ($node['ext'] ?? null) {
                VoiceMessagePlugin::ID => 'voice_enabled',
                PollServiceProvider::SLUG => 'polls_enabled',
                default => null,
            };
            if ($feature !== null) {
                $required[$feature] = true;
            }
        }
        if ($required === []) {
            return;
        }

        $scope = $this->tenant->key();
        $actor = $context->actor();
        if ($scope->type !== 'school' || $scope->id === null || $actor->type !== 'account') {
            $this->reject(CommunityEntitlementDecision::REQUIRED);
        }

        $school = $scope->id;
        $decision = $this->entitlements->checkMany($school, $actor->id, 'school:'.$school,
            'chatom.'.$context->space()->value.'.'.$context->channelType(), 'school_lesson')[CommunityEntitlementDecision::MESSENGER]
            ?? new CommunityEntitlementDecision('deny', CommunityEntitlementDecision::REQUIRED);
        foreach (array_keys($required) as $attribute) {
            if (! $decision->allows($attribute)) {
                $this->reject($decision->denialReason());
            }
        }

        // The roster ceiling applies to paid content, preserving text in existing channels of any size.
        $max = $decision->evaluated_attributes['max_roster'] ?? null;
        $channelId = $command instanceof EditMessageInput ? $command->channelId : $command->channelId();
        $channel = $this->channels->find($context->space(), ChannelId::from($channelId));
        if (! is_int($max) || $max < 1 || $channel === null || $channel->memberCount > $max) {
            $this->reject(CommunityEntitlementDecision::REQUIRED);
        }
    }

    private function reject(string $code): never
    {
        throw new MessageRejectedException(new class('edufy.messenger.'.$code) implements RejectionReason
        {
            public function __construct(private readonly string $code) {}

            public function code(): string
            {
                return $this->code;
            }
        });
    }
}
