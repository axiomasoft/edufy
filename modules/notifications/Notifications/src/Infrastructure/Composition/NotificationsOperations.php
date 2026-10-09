<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Composition;

final class NotificationsOperations
{
    public static function pending(): array
    {
        return [
            \Notifications\Contracts\NotificationBus::class => 'notifications.delivery.send',
            \Notifications\Application\Notify::class => 'notifications.delivery.send',
            \Contingent\Contracts\TransferNotifier::class => 'notifications.delivery.transfer',
            \Notifications\Infrastructure\TransferNotifier::class => 'notifications.delivery.transfer',
            \Notifications\Application\Digest\DigestJob::class => 'notifications.digest.prepare',
            \Notifications\Application\Routing\ResolveRecipients::class => 'notifications.recipients.resolve',
            \Notifications\Infrastructure\Listeners\RouteDomainEventListener::class => 'notifications.events.route',
            \Notifications\Application\Categories\RegisterModuleCategories::class => 'notifications.categories.synchronize',
            \Identity\Contracts\AccountReader::class => 'notifications.recipients.identity',
            \Identity\Contracts\ParentRelationshipReader::class => 'notifications.recipients.identity',
            \Identity\Contracts\CrisisStakeholderReader::class => 'notifications.recipients.identity',
            \Identity\Contracts\SchoolMembershipReader::class => 'notifications.recipients.school_membership',
            \Journal\Contracts\NotificationAudienceReader::class => 'notifications.recipients.school_audience',
            \Journal\Contracts\ParentVisibility::class => 'notifications.recipients.visibility',
            \Clubs\Contracts\ClubVettingAudienceReader::class => 'notifications.recipients.academy_audience',
            \Platform\Contracts\ModuleCatalog::class => 'notifications.categories.producer_identity',
            \Platform\Contracts\SettingsPort::class => 'notifications.settings.resolve',
            \Platform\Contracts\LifecycleSchoolDirectory::class => 'notifications.lifecycle.contexts',
            \Platform\Contracts\DataLifecycleRegistry::class => 'notifications.lifecycle.contexts',
            \Platform\Contracts\PartitionRetentionPort::class => 'notifications.lifecycle.purge',
            \Platform\Contracts\RetentionDays::class => 'notifications.lifecycle.retention',
            \Edufy\Kernel\Events\EventRegistry::class => 'notifications.events.attest',
        ];
    }
}
