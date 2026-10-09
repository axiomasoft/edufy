<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Composition;

use Edufy\Kernel\Events\EventRegistry;
use Notifications\Application\Categories\RegisterModuleCategories;
use Notifications\Application\Digest\DigestJob;
use Notifications\Application\Notify;
use Notifications\Application\Ports\Academy\ClubVettingAudienceReader;
use Notifications\Application\Ports\Identity\AccountReader;
use Notifications\Application\Ports\Identity\CrisisStakeholderReader;
use Notifications\Application\Ports\Identity\ParentRelationshipReader;
use Notifications\Application\Ports\Identity\SchoolMembershipReader;
use Notifications\Application\Ports\Platform\DataLifecycleRegistry;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;
use Notifications\Application\Ports\Platform\ModuleCatalog;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Application\Ports\School\NotificationAudienceReader;
use Notifications\Application\Ports\School\ParentVisibility;
use Notifications\Application\Routing\ResolveRecipients;
use Notifications\Contracts\NotificationBus;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Notifications\Infrastructure\TransferNotifier;

final class NotificationsOperations
{
    public static function pending(): array
    {
        return [
            NotificationBus::class => 'notifications.delivery.send',
            Notify::class => 'notifications.delivery.send',
            \Notifications\Application\Ports\School\TransferNotifier::class => 'notifications.delivery.transfer',
            TransferNotifier::class => 'notifications.delivery.transfer',
            DigestJob::class => 'notifications.digest.prepare',
            ResolveRecipients::class => 'notifications.recipients.resolve',
            RouteDomainEventListener::class => 'notifications.events.route',
            RegisterModuleCategories::class => 'notifications.categories.synchronize',
            AccountReader::class => 'notifications.recipients.identity',
            ParentRelationshipReader::class => 'notifications.recipients.identity',
            CrisisStakeholderReader::class => 'notifications.recipients.identity',
            SchoolMembershipReader::class => 'notifications.recipients.school_membership',
            NotificationAudienceReader::class => 'notifications.recipients.school_audience',
            ParentVisibility::class => 'notifications.recipients.visibility',
            ClubVettingAudienceReader::class => 'notifications.recipients.academy_audience',
            ModuleCatalog::class => 'notifications.categories.producer_identity',
            SettingsPort::class => 'notifications.settings.resolve',
            LifecycleSchoolDirectory::class => 'notifications.lifecycle.contexts',
            DataLifecycleRegistry::class => 'notifications.lifecycle.contexts',
            PartitionRetentionPort::class => 'notifications.lifecycle.purge',
            RetentionDays::class => 'notifications.lifecycle.retention',
            EventRegistry::class => 'notifications.events.attest',
        ];
    }
}
