<?php

declare(strict_types=1);

namespace Messenger\Infrastructure;

use Chatom\Actors\Contracts\ActorProvider;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Contracts\Foundation\Application;
use Messenger\Application\Bridge\BridgeInbox;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Application\Holding\HoldingQueue;
use Messenger\Application\Holding\ReleaseHeldMessage;
use Messenger\Application\MessengerEvents;
use Messenger\Application\Moderation\HideMessage;
use Messenger\Application\Moderation\ReviewHistory;
use Messenger\Application\Policies\AgeGate;
use Messenger\Application\Policies\ConnectionPolicyResolver;
use Messenger\Application\Policies\StoreSchoolMessagePolicy;
use Messenger\Application\Ports\Holding\HeldMessagePublisher;
use Messenger\Application\Ports\Transcript\AuthenticatedChannelAccess;
use Messenger\Application\Ports\Transcript\ChannelAuthorization;
use Messenger\Contracts\MessengerPort;
use Messenger\Infrastructure\Chatom\ChatomHostAccess;
use Messenger\Infrastructure\Chatom\ChatomMessengerDriver;
use Messenger\Infrastructure\Chatom\FileReferenceProjector;
use Messenger\Infrastructure\Chatom\HideMessageStage;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Messenger\Infrastructure\Chatom\NativeMessengerEvents;
use Messenger\Infrastructure\Chatom\PrincipalActorProvider;
use Messenger\Infrastructure\Chatom\ReleaseHeldStage;
use Messenger\Infrastructure\Chatom\TranscriptChannelAccess;
use Messenger\Infrastructure\Drivers\FakeMessengerDriver;
use Messenger\Infrastructure\Drivers\MessengerDriverManager;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Messenger\Infrastructure\Persistence\HeldMessageStoreRepository;
use Messenger\Infrastructure\Persistence\MessagePolicyStoreRepository;
use Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository;

final class MessengerServiceBindings
{
    public static function register(Application $app): void
    {
        foreach ([FileReferenceProjector::class, HideMessageStage::class, ReleaseHeldStage::class, NativeMessengerEvents::class] as $class) {
            $app->bind($class, static function (Application $app) use ($class): object {
                if (config('messenger.chatom.enabled') !== true || $app->getProvider(MessengerChatomServiceProvider::class) === null) {
                    throw new CapabilityUnavailable('community.chatom.messenger_driver', 'community', 'unavailable:community.realtime.messenger_driver');
                }

                return $app->build($class);
            });
        }
        $app->singleton(FakeMessengerDriver::class, FakeMessengerDriver::class);
        $app->singleton(ChatomMessengerDriver::class, ChatomMessengerDriver::class);
        $app->alias(ChatomMessengerDriver::class, HeldMessagePublisher::class);
        $app->alias(ChatomHostAccess::class, AuthenticatedChannelAccess::class);
        $app->alias(TranscriptChannelAccess::class, ChannelAuthorization::class);
        $app->singleton(ActorProvider::class, PrincipalActorProvider::class);
        $app->scoped(MessengerPort::class, MessengerDriverManager::class);
        $app->scoped(ConnectionPolicyResolver::class, ConnectionPolicyResolver::class);
        $app->scoped(AgeGate::class, AgeGate::class);
        $app->scoped(MessengerGate::class, MessengerGate::class);
        $app->scoped(HoldingQueue::class, HoldingQueue::class);
        $app->scoped(ReleaseHeldMessage::class, ReleaseHeldMessage::class);
        $app->scoped(HideMessage::class, HideMessage::class);
        $app->scoped(ReviewHistory::class, ReviewHistory::class);
        $app->scoped(BridgeInbox::class, BridgeInbox::class);
        $app->scoped(MessengerEvents::class, MessengerEvents::class);
        $app->scoped(StoreSchoolMessagePolicy::class, StoreSchoolMessagePolicy::class);
        $app->scoped(HeldMessageStoreRepository::class, HeldMessageStoreRepository::class);
        $app->scoped(MessagePolicyStoreRepository::class, MessagePolicyStoreRepository::class);
        $app->scoped(ChannelMetaStoreRepository::class, ChannelMetaStoreRepository::class);
        $app->scoped(ModerationRecordStoreRepository::class, ModerationRecordStoreRepository::class);
    }
}
