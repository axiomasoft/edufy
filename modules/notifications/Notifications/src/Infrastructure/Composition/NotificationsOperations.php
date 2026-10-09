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
            \Notifications\Application\Ports\School\TransferNotifier::class => 'notifications.delivery.transfer',
            \Notifications\Infrastructure\TransferNotifier::class => 'notifications.delivery.transfer',
            \Notifications\Application\Digest\DigestJob::class => 'notifications.digest.prepare',
            \Notifications\Application\Routing\ResolveRecipients::class => 'notifications.recipients.resolve',
            \Notifications\Infrastructure\Listeners\RouteDomainEventListener::class => 'notifications.events.route',
            \Notifications\Application\Categories\RegisterModuleCategories::class => 'notifications.categories.synchronize',
            \Notifications\Application\Ports\Identity\AccountReader::class => 'notifications.recipients.identity',
            \Notifications\Application\Ports\Identity\ParentRelationshipReader::class => 'notifications.recipients.identity',
            \Notifications\Application\Ports\Identity\CrisisStakeholderReader::class => 'notifications.recipients.identity',
            \Notifications\Application\Ports\Identity\SchoolMembershipReader::class => 'notifications.recipients.school_membership',
            \Notifications\Application\Ports\School\NotificationAudienceReader::class => 'notifications.recipients.school_audience',
            \Notifications\Application\Ports\School\ParentVisibility::class => 'notifications.recipients.visibility',
            \Notifications\Application\Ports\Academy\ClubVettingAudienceReader::class => 'notifications.recipients.academy_audience',
            \Notifications\Application\Ports\Platform\ModuleCatalog::class => 'notifications.categories.producer_identity',
            \Notifications\Application\Ports\Platform\SettingsPort::class => 'notifications.settings.resolve',
            \Notifications\Application\Ports\Platform\LifecycleSchoolDirectory::class => 'notifications.lifecycle.contexts',
            \Notifications\Application\Ports\Platform\DataLifecycleRegistry::class => 'notifications.lifecycle.contexts',
            \Notifications\Application\Ports\Platform\PartitionRetentionPort::class => 'notifications.lifecycle.purge',
            \Notifications\Application\Ports\Platform\RetentionDays::class => 'notifications.lifecycle.retention',
            \Edufy\Kernel\Events\EventRegistry::class => 'notifications.events.attest',
        ];
    }
}
