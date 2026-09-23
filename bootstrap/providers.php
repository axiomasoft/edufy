<?php

use AiCore\AiCoreServiceProvider;
use Analytics\AnalyticsServiceProvider;
use App\Providers\AppServiceProvider;
use Billing\BillingServiceProvider;
use Clubs\ClubsServiceProvider;
use ContentStudio\ContentStudioServiceProvider;
use Contingent\ContingentServiceProvider;
use Files\FilesServiceProvider;
use Government\GovernmentServiceProvider;
use Identity\IdentityServiceProvider;
use Journal\JournalServiceProvider;
use Library\LibraryServiceProvider;
use Marketplace\MarketplaceServiceProvider;
use Messenger\MessengerServiceProvider;
use Moderation\ModerationServiceProvider;
use Notifications\NotificationsServiceProvider;
use Platform\PlatformServiceProvider;
use SchoolOrg\SchoolOrgServiceProvider;
use Showcase\ShowcaseServiceProvider;
use Social\SocialServiceProvider;
use Timetable\TimetableServiceProvider;
use Tutoring\TutoringServiceProvider;

return [
    AppServiceProvider::class,
    PlatformServiceProvider::class,
    IdentityServiceProvider::class,
    FilesServiceProvider::class,
    BillingServiceProvider::class,
    SchoolOrgServiceProvider::class,
    AiCoreServiceProvider::class,
    LibraryServiceProvider::class,
    ContingentServiceProvider::class,
    TimetableServiceProvider::class,
    ModerationServiceProvider::class,
    TutoringServiceProvider::class,
    JournalServiceProvider::class,
    SocialServiceProvider::class,
    ClubsServiceProvider::class,
    MessengerServiceProvider::class,
    MarketplaceServiceProvider::class,
    ShowcaseServiceProvider::class,
    ContentStudioServiceProvider::class,
    AnalyticsServiceProvider::class,
    GovernmentServiceProvider::class,
    NotificationsServiceProvider::class,
];
