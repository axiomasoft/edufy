<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    Platform\PlatformServiceProvider::class,
    Identity\IdentityServiceProvider::class,
    Files\FilesServiceProvider::class,
    Billing\BillingServiceProvider::class,
    SchoolOrg\SchoolOrgServiceProvider::class,
    AiCore\AiCoreServiceProvider::class,
    Library\LibraryServiceProvider::class,
    Contingent\ContingentServiceProvider::class,
    Timetable\TimetableServiceProvider::class,
    Moderation\ModerationServiceProvider::class,
    Tutoring\TutoringServiceProvider::class,
    Journal\JournalServiceProvider::class,
    Social\SocialServiceProvider::class,
    Clubs\ClubsServiceProvider::class,
    Messenger\MessengerServiceProvider::class,
    Marketplace\MarketplaceServiceProvider::class,
    Showcase\ShowcaseServiceProvider::class,
    ContentStudio\ContentStudioServiceProvider::class,
    Analytics\AnalyticsServiceProvider::class,
    Government\GovernmentServiceProvider::class,
    Notifications\NotificationsServiceProvider::class,
];
