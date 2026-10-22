# P4.6 6.1 инвентарь runtime-регистраций (из кода @9900eafd)

Источник целевой модели: knowledge/remote-api-catalog#platform-registries. Значения переносятся 1:1.

## platform.settings_catalog_sync
```
apps/ai/service.json
apps/commerce/service.json
apps/content/service.json
apps/platform/service.json
modules/ai/AiCore/src/Infrastructure/Unavailable/PlatformSettingsCatalogSync.php
modules/commerce/Marketplace/src/Infrastructure/Unavailable/PlatformSettingsCatalogSync.php
modules/content/ContentStudio/src/Infrastructure/Unavailable/PlatformSettingsCatalogSync.php
modules/platform/Platform/src/PlatformServiceProvider.php
```

## platform.data_lifecycle_registry
```
apps/ai/service.json
apps/commerce/service.json
apps/content/service.json
apps/files/service.json
apps/moderation/service.json
apps/notifications/service.json
apps/platform/service.json
apps/public/service.json
modules/ai/AiCore/src/Infrastructure/Unavailable/PlatformDataLifecycleRegistry.php
modules/commerce/Billing/src/Infrastructure/Unavailable/PlatformDataLifecycleRegistry.php
modules/commerce/Marketplace/src/Infrastructure/Unavailable/PlatformDataLifecycleRegistry.php
modules/content/ContentStudio/src/Infrastructure/Unavailable/PlatformDataLifecycleRegistry.php
modules/files/Files/src/Infrastructure/Unavailable/PlatformDataLifecycleRegistry.php
modules/moderation/Moderation/src/Infrastructure/Unavailable/PlatformDataLifecycleRegistry.php
modules/notifications/Notifications/src/Infrastructure/Unavailable/PlatformDataLifecycleRegistry.php
modules/public/Showcase/src/Infrastructure/Unavailable/PlatformDataLifecycleRegistry.php
```

## platform.retention_days
```
apps/ai/service.json
apps/commerce/service.json
apps/content/service.json
apps/files/service.json
apps/government/service.json
apps/notifications/service.json
apps/platform/service.json
modules/ai/AiCore/src/Infrastructure/Lifecycle/AiSessionRetentionPolicy.php
modules/ai/AiCore/src/Infrastructure/Lifecycle/AiTaskPayloadRetentionPolicy.php
modules/ai/AiCore/src/Infrastructure/Lifecycle/AiVlmResultRetentionPolicy.php
modules/ai/AiCore/src/Infrastructure/Lifecycle/DerivedArtifactsRetentionPolicy.php
modules/ai/AiCore/src/Infrastructure/Lifecycle/KnowledgeMapRetentionPolicy.php
modules/ai/AiCore/src/Infrastructure/Unavailable/PlatformRetentionDays.php
modules/ai/AiCore/tests/Feature/Interactive/SettingsSeedTest.php
modules/ai/AiCore/tests/Feature/Lifecycle/InteractiveRetentionTest.php
modules/ai/AiCore/tests/Feature/Lifecycle/NativeInteractiveRetentionTest.php
modules/ai/AiCore/tests/Feature/PersonalData/AiPersonalDataLifecycleTest.php
modules/ai/AiCore/tests/Support/AiPolicy.php
modules/commerce/Marketplace/src/Domain/Lifecycle/AuthorProfileLifecycleHandler.php
modules/commerce/Marketplace/src/Domain/Live/Services/RecordingRetentionHandler.php
modules/commerce/Marketplace/src/Infrastructure/Lifecycle/MktLiveRecordingRetentionPolicy.php
modules/commerce/Marketplace/src/Infrastructure/Unavailable/PlatformRetentionDays.php
modules/community/Messenger/src/Infrastructure/Lifecycle/AbstractMessengerRetentionPolicy.php
modules/community/Messenger/src/Infrastructure/Lifecycle/BridgeEventRetentionPolicy.php
modules/community/Messenger/src/Infrastructure/Lifecycle/ChannelMetaRetentionPolicy.php
modules/community/Social/src/Infrastructure/Lifecycle/AbstractSocialRetentionPolicy.php
modules/content/ContentStudio/src/Infrastructure/Lifecycle/KbPretrainingCompletionRetentionPolicy.php
modules/content/ContentStudio/src/Infrastructure/Lifecycle/RejectedVidAssetsRetentionPolicy.php
modules/content/ContentStudio/src/Infrastructure/Unavailable/PlatformRetentionDays.php
modules/content/ContentStudio/tests/Feature/ContentLifecycleTest.php
modules/content/ContentStudio/tests/Feature/KbLifecycleTest.php
modules/files/Files/src/Infrastructure/Lifecycle/FileRetentionPolicy.php
modules/files/Files/src/Infrastructure/Unavailable/PlatformRetentionDays.php
modules/government/Government/database/migrations/2026_09_21_100030_seed_gov_retention_settings.php
modules/government/Government/src/Domain/Lifecycle/MinistryStaffRetentionHandler.php
modules/government/Government/src/Infrastructure/Unavailable/PlatformRetentionDays.php
modules/notifications/Notifications/src/Infrastructure/Lifecycle/NotificationPartitionMaintenance.php
modules/notifications/Notifications/src/Infrastructure/Lifecycle/NotificationRetentionPolicy.php
modules/notifications/Notifications/src/Infrastructure/Unavailable/PlatformRetentionDays.php
modules/notifications/Notifications/tests/Feature/NotificationPartitionTest.php
modules/platform/Platform/config/settings.php
modules/platform/Platform/src/Infrastructure/Lifecycle/AuditLogRetentionPolicy.php
modules/platform/Platform/tests/Feature/AiPrivacyRetentionSettingsTest.php
modules/platform/Platform/tests/Feature/Retention/RetentionTest.php
modules/platform/Platform/tests/Feature/Settings/SnapshotVersionTest.php
modules/platform/Platform/tests/Feature/SettingsHierarchyTest.php
modules/platform/Platform/tests/Feature/SettingsSnapshotTest.php
modules/public/Showcase/src/Infrastructure/Lifecycle/EnrollmentRequestRetentionPolicy.php
modules/school/Analytics/src/Infrastructure/Lifecycle/ParentDigestRetentionPolicy.php
```

## platform.lifecycle_school_directory
```
apps/ai/service.json
apps/community/service.json
apps/government/service.json
apps/notifications/service.json
apps/platform/service.json
apps/school/service.json
modules/ai/AiCore/src/Infrastructure/Clients/Platform/HttpLifecycleSchoolDirectory.php
modules/ai/AiCore/src/Infrastructure/Unavailable/PlatformLifecycleSchoolDirectory.php
modules/ai/AiCore/tests/Feature/Run/RunLeaseRuntimeTest.php
modules/community/Messenger/src/Infrastructure/Unavailable/PlatformLifecycleSchoolDirectory.php
modules/community/Social/src/Infrastructure/Unavailable/PlatformLifecycleSchoolDirectory.php
modules/government/Government/src/Application/Ports/Platform/LifecycleSchoolDirectory.php
modules/government/Government/src/Infrastructure/Clients/Platform/HttpLifecycleSchoolDirectory.php
modules/government/Government/tests/Feature/Boundary/HttpLifecycleSchoolDirectoryTest.php
modules/government/Government/tests/Feature/Reporting/DailyGenerationTest.php
modules/government/Government/tests/Feature/Reporting/DirectorySnapshotOwnerTest.php
modules/notifications/Notifications/src/Infrastructure/Unavailable/PlatformLifecycleSchoolDirectory.php
modules/platform/Platform/src/Infrastructure/Lifecycle/LocalLifecycleSchoolDirectory.php
modules/platform/Platform/src/PlatformServiceProvider.php
modules/platform/Platform/tests/Feature/Lifecycle/LifecycleCoordinationTest.php
modules/school/Clubs/src/Infrastructure/Clients/Platform/HttpLifecycleSchoolDirectory.php
modules/school/Clubs/tests/Unit/Clients/Owners/HttpOwnerReadersTest.php
```

## Вызовы регистрации lifecycle (LifecycleRegistrar / DataLifecycleRegistry) в src
```
modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php:127:        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'org_archive', handler: SchoolOrgRetainHandler::class, model
modules/school/Journal/src/JournalServiceProvider.php:166:        $this->app->make(LifecycleRegistrar::class)->register(model: FinalizedStatement::class, policy: StatementRetentionPolicy::class);
modules/school/Journal/src/JournalServiceProvider.php:167:        $this->app->make(LifecycleRegistrar::class)->register(model: Mark::class, policy: JournalRowRetention::class);
modules/school/Journal/src/JournalServiceProvider.php:168:        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'jrn_archive', handler: JournalRetainHandler::class, models: [Fi
modules/public/Showcase/src/ShowcaseServiceProvider.php:109:        $registry->registerErasure(
modules/platform/Platform/src/PlatformServiceProvider.php:170:        $this->app->make(DataLifecycleRegistry::class)->register(model: AuditLog::class, policy: AuditLogRetentionPolicy::class);
modules/platform/Platform/src/Infrastructure/Erasure/RegistryBinding.php:17:        $this->registry->registerErasure(contour: 'audit_log', handler: AuditLogRetainHandler::class, models: [AuditLog::cla
modules/school/Clubs/src/ClubsServiceProvider.php:147:        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'org_club_staff_verifications', handler: Infrastructure\Vetting\Club
modules/school/Clubs/src/ClubsServiceProvider.php:148:        $this->app->make(LifecycleRegistrar::class)->registerErasure(
modules/school/Analytics/src/AnalyticsServiceProvider.php:114:        $registry->registerErasure(
modules/moderation/Moderation/src/ModerationServiceProvider.php:149:        $registry->registerErasure(
modules/files/Files/src/FilesServiceProvider.php:131:        $this->app->make(LifecycleRegistrar::class)->register(model: File::class, policy: FileRetentionPolicy::class);
modules/files/Files/src/FilesServiceProvider.php:135:        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'att_files', handler: FileErasureHandler::class, models: [File::class
modules/school/Contingent/src/ContingentServiceProvider.php:188:        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'idt_archive', handler: ContingentRetainHandler::class, mo
modules/identity/Identity/src/IdentityServiceProvider.php:238:        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'identity', handler: IdentityErasureHandler::class, models: 
modules/community/Messenger/src/MessengerServiceProvider.php:100:        $registry->registerErasure(
modules/community/Social/src/SocialServiceProvider.php:99:        $registry->registerErasure(
modules/commerce/Marketplace/src/Domain/Lifecycle/PurchaseLifecycleHandler.php:24:        $registry->registerErasure(
modules/commerce/Marketplace/src/Domain/Lifecycle/LiveRecordingLifecycleHandler.php:23:        $registry->registerErasure(
modules/commerce/Marketplace/src/Domain/Lifecycle/LedgerRetentionVerdict.php:19:        $registry->registerErasure(
modules/commerce/Marketplace/src/Domain/Lifecycle/LedgerRetentionVerdict.php:26:        $registry->registerErasure(
modules/commerce/Marketplace/src/Domain/Lifecycle/LedgerRetentionVerdict.php:33:        $registry->registerErasure(
modules/commerce/Marketplace/src/Domain/Lifecycle/LedgerRetentionVerdict.php:40:        $registry->registerErasure(
modules/commerce/Marketplace/src/Domain/Lifecycle/AuthorProfileLifecycleHandler.php:25:        $registry->registerErasure(
modules/government/Government/src/GovernmentServiceProvider.php:187:        $registry->registerErasure(contour: 'gov_staff_verifications', handler: Infrastructure\Vetting\MinistryVerificationRetainHan
modules/content/ContentStudio/src/Application/Lifecycle/RetentionHandler.php:18:        $registry->registerErasure(
modules/content/ContentStudio/src/Application/Lifecycle/ContentRetentionHandler.php:21:        $registry->registerErasure(
modules/government/Government/src/Domain/Lifecycle/MinistryStaffRetentionHandler.php:24:        $registry->registerErasure(
modules/notifications/Notifications/src/NotificationsServiceProvider.php:139:        $this->app->make(LifecycleRegistrar::class)->register(model: Notification::class, policy: NotificationRetentionPoli
modules/notifications/Notifications/src/NotificationsServiceProvider.php:151:        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'notifications', handler: NotificationErasure
modules/government/Government/src/Domain/Lifecycle/GovShowcaseLifecycleVerdict.php:20:        $registry->registerErasure(
modules/school/Timetable/src/TimetableServiceProvider.php:39:        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'sch_archive', handler: TimetableRetainHandler::class, models
modules/commerce/Billing/src/BillingServiceProvider.php:205:        $registry->registerErasure(
modules/commerce/Billing/src/Infrastructure/Lifecycle/BillingLifecycleHandlers.php:18:        $registry->registerErasure(
modules/commerce/Billing/src/Infrastructure/Lifecycle/BillingLifecycleHandlers.php:25:        $registry->registerErasure(
modules/commerce/Billing/src/Infrastructure/Lifecycle/BillingLifecycleHandlers.php:32:        $registry->registerErasure(
modules/ai/AiCore/src/AiCoreServiceProvider.php:374:        $registry->registerErasure(
modules/ai/AiCore/src/Application/Lifecycle/InteractiveErasureHandler.php:25:        $registry->registerErasure(
```

## Наблюдения
- Потребители settings_catalog_sync: ContentStudio, Marketplace, AiCore — только Unavailable-адаптеры (реальной удалённой регистрации нет) → каталоги settings.json для content/commerce/ai.
- data_lifecycle_registry: Unavailable-адаптеры в public, notifications, moderation, files, content, commerce(×2); school — локальный SchoolDataLifecycleRegistry (in-process, остаётся).
- lifecycle_school_directory → platform.tenants.read: реальные HTTP-клиенты Government и school/Clubs; Unavailable в notifications, community(×2).
- Следующее: 6.2 схемы + W11 в workspace check.
