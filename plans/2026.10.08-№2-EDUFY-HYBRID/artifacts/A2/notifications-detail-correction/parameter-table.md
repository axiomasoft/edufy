# ND-D1 exact constructor and command rewrites

Current source45 PHP; proposed signatures only. Each alias resolves to the exact existing FQN in parameter-map.json. Keep original visibility/readonly promotion, argument order and names. Constructors perform no resolution/admission/effect; method and branch checks govern execution. Notify drivers remains an array and gains the exact default `[]`.

## Notifications\Application\Categories\DatabaseCategoryRegistry::__construct

Source `Modules/Notifications/src/Application/Categories/DatabaseCategoryRegistry.php:16`, SHA256 `49e0133d2cc8cba124a14fe5cc095bb29206febd81c783b84bf8c023ddc3f256`.

```php
public function __construct(private ModuleIdentity|false|null $identity = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `identity` | `private ModuleIdentity $identity` | `private ModuleIdentity\|false\|null $identity = null` | `notifications.categories.synchronize`, `DatabaseCategoryRegistry.register`; dependency default `None` |

## Notifications\Application\Categories\ModuleIdentity::__construct

Source `Modules/Notifications/src/Application/Categories/ModuleIdentity.php:11`, SHA256 `9d14d62e7d3b499b25add9aea0ce1b78a25c9babd7a5554e1cd27067964341ba`.

```php
public function __construct(private ModuleCatalog|false|null $modules = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `modules` | `private ModuleCatalog $modules` | `private ModuleCatalog\|false\|null $modules = null` | `notifications.categories.producer_identity`, `ModuleIdentity.caller`; dependency default `notifications.categories.producer_identity` |

## Notifications\Application\Categories\RegisterModuleCategories::__construct

Source `Modules/Notifications/src/Application/Categories/RegisterModuleCategories.php:13`, SHA256 `f827cb587262acaea3b1fc2a9aa04319756fc774c1fc79a48002ffa075785fb3`.

```php
public function __construct(private ModuleCatalog|false|null $modules = null, private CategoryRegistry|false|null $registry = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `modules` | `private ModuleCatalog $modules` | `private ModuleCatalog\|false\|null $modules = null` | `notifications.categories.synchronize`, `RegisterModuleCategories.register`; dependency default `notifications.categories.producer_identity` |
| `registry` | `private CategoryRegistry $registry` | `private CategoryRegistry\|false\|null $registry = null` | `notifications.categories.synchronize`, `RegisterModuleCategories.register`; dependency default `None` |

## Notifications\Application\Categories\TrustedNotificationProducer::__construct

Source `Modules/Notifications/src/Application/Categories/TrustedNotificationProducer.php:16`, SHA256 `a6d3df477ac0b97f799534279a428bae494970b9f288f4f312945fc5468f4ce0`.

```php
public function __construct(private readonly ModuleIdentity|false|null $identity = null, private readonly EventRegistry|false|null $events = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `identity` | `private readonly ModuleIdentity $identity` | `private readonly ModuleIdentity\|false\|null $identity = null` | `notifications.events.attest`, `TrustedNotificationProducer.forEvent`; dependency default `None` |
| `events` | `private readonly EventRegistry $events` | `private readonly EventRegistry\|false\|null $events = null` | `notifications.events.attest`, `TrustedNotificationProducer.forEvent`; dependency default `notifications.events.attest` |

## Notifications\Application\Digest\DigestJob::__construct

Source `Modules/Notifications/src/Application/Digest/DigestJob.php:23`, SHA256 `c1625a422e65a5af305cf7a81b630ed867b74294b4e8192ea9abc5b4ed95ed5e`.

```php
public function __construct(private DeterministicJitter|false|null $jitter = null, private TenantContext|false|null $tenant = null, private NotificationBus|false|null $notifications = null, private PreferenceResolver|false|null $preferences = null, private RecipientSettings|false|null $recipientSettings = null, private AccountReader|false|null $accounts = null, private ChannelAllowlist|false|null $allowlist = null, private LifecycleSchoolDirectory|false|null $schools = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `jitter` | `private DeterministicJitter $jitter` | `private DeterministicJitter\|false\|null $jitter = null` | `notifications.digest.prepare`, `DigestJob.run`; dependency default `None` |
| `tenant` | `private TenantContext $tenant` | `private TenantContext\|false\|null $tenant = null` | `notifications.digest.prepare`, `DigestJob.run`; dependency default `None` |
| `notifications` | `private NotificationBus $notifications` | `private NotificationBus\|false\|null $notifications = null` | `notifications.digest.prepare`, `DigestJob.run`; dependency default `notifications.delivery.send` |
| `preferences` | `private PreferenceResolver $preferences` | `private PreferenceResolver\|false\|null $preferences = null` | `notifications.digest.prepare`, `DigestJob.run`; dependency default `None` |
| `recipientSettings` | `private RecipientSettings $recipientSettings` | `private RecipientSettings\|false\|null $recipientSettings = null` | `notifications.digest.prepare`, `DigestJob.run`; dependency default `None` |
| `accounts` | `private AccountReader $accounts` | `private AccountReader\|false\|null $accounts = null` | `notifications.digest.prepare`, `DigestJob.run`; dependency default `notifications.recipients.identity` |
| `allowlist` | `private ChannelAllowlist $allowlist` | `private ChannelAllowlist\|false\|null $allowlist = null` | `notifications.digest.prepare`, `DigestJob.run`; dependency default `None` |
| `schools` | `private LifecycleSchoolDirectory $schools` | `private LifecycleSchoolDirectory\|false\|null $schools = null` | `notifications.digest.prepare`, `DigestJob.run`; dependency default `notifications.lifecycle.contexts` |

## Notifications\Application\Notify::__construct

Source `Modules/Notifications/src/Application/Notify.php:35`, SHA256 `9f6e4fd06141dadc5513293aa72978e899b3cb59ddece607828d1435585be859`.

```php
public function __construct(private PreferenceResolver|false|null $preferences = null, private ChannelAllowlist|false|null $allowlist = null, private TenantContext|false|null $tenant = null, private AuditPort|false|null $audit = null, private ParentVisibility|false|null $visibility = null, private array $drivers = [], private AccountReader|false|null $accounts = null, private RecipientSettings|false|null $recipientSettings = null, private NotificationProducer|false|null $producer = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `preferences` | `private PreferenceResolver $preferences` | `private PreferenceResolver\|false\|null $preferences = null` | `notifications.delivery.send`, `Notify.notify`; dependency default `None` |
| `allowlist` | `private ChannelAllowlist $allowlist` | `private ChannelAllowlist\|false\|null $allowlist = null` | `notifications.delivery.send`, `Notify.notify`; dependency default `None` |
| `tenant` | `private TenantContext $tenant` | `private TenantContext\|false\|null $tenant = null` | `notifications.delivery.send`, `Notify.notify`; dependency default `None` |
| `audit` | `private AuditPort $audit` | `private AuditPort\|false\|null $audit = null` | `notifications.delivery.send`, `Notify.notify`; dependency default `None` |
| `visibility` | `private ParentVisibility $visibility` | `private ParentVisibility\|false\|null $visibility = null` | `notifications.delivery.send`, `Notify.notify`; dependency default `notifications.recipients.visibility` |
| `drivers` | `private array $drivers` | `private array $drivers = []` | `notifications.delivery.send`, `Notify.notify`; dependency default `None` |
| `accounts` | `private AccountReader $accounts` | `private AccountReader\|false\|null $accounts = null` | `notifications.delivery.send`, `Notify.notify`; dependency default `notifications.recipients.identity` |
| `recipientSettings` | `private RecipientSettings $recipientSettings` | `private RecipientSettings\|false\|null $recipientSettings = null` | `notifications.delivery.send`, `Notify.notify`; dependency default `None` |
| `producer` | `private ?NotificationProducer $producer = null` | `private NotificationProducer\|false\|null $producer = null` | `notifications.delivery.send`, `Notify.notify`; dependency default `None` |

## Notifications\Application\RecipientSettings::__construct

Source `Modules/Notifications/src/Application/RecipientSettings.php:14`, SHA256 `1e09e046e470ac56ff02d829d93cbbb6d635a23ec6acd3df14de8e0dabccfeea`.

```php
public function __construct(private SettingsPort|false|null $settings = null, private TenantContext|false|null $tenant = null, private SchoolMembershipReader|false|null $memberships = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `settings` | `private SettingsPort $settings` | `private SettingsPort\|false\|null $settings = null` | `notifications.settings.recipient`, `RecipientSettings.resolve`; dependency default `notifications.settings.resolve` |
| `tenant` | `private TenantContext $tenant` | `private TenantContext\|false\|null $tenant = null` | `notifications.settings.recipient`, `RecipientSettings.resolve`; dependency default `None` |
| `memberships` | `private SchoolMembershipReader $memberships` | `private SchoolMembershipReader\|false\|null $memberships = null` | `notifications.settings.recipient`, `RecipientSettings.resolve`; dependency default `notifications.recipients.school_membership` |

## Notifications\Application\ResolveCrisisRecipients::__construct

Source `Modules/Notifications/src/Application/ResolveCrisisRecipients.php:12`, SHA256 `d25fcd360a205783508d706f9e33fcb84c6e65703f21f3559f4f81801ccbcb7d`.

```php
public function __construct(private SettingsPort|false|null $settings = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `settings` | `private SettingsPort $settings` | `private SettingsPort\|false\|null $settings = null` | `notifications.settings.crisis`, `ResolveCrisisRecipients.resolve`; dependency default `notifications.settings.resolve` |

## Notifications\Application\Routing\ResolveRecipients::__construct

Source `Modules/Notifications/src/Application/Routing/ResolveRecipients.php:19`, SHA256 `5627d0393a35b07181919639405c7f7ba6586e35ce3dc119d21741caff1b3705`.

```php
public function __construct(private ParentRelationshipReader|false|null $parents = null, private NotificationAudienceReader|false|null $audience = null, private ParentVisibility|false|null $visibility = null, private ResolveCrisisRecipients|false|null $crisisRoles = null, private CrisisStakeholderReader|false|null $crisisStakeholders = null, private ClubVettingAudienceReader|false|null $clubVetting = null, private AccountReader|false|null $accounts = null, private SchoolMembershipReader|false|null $memberships = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `parents` | `private ParentRelationshipReader $parents` | `private ParentRelationshipReader\|false\|null $parents = null` | `notifications.recipients.resolve`, `ResolveRecipients.resolve`; dependency default `notifications.recipients.identity` |
| `audience` | `private NotificationAudienceReader $audience` | `private NotificationAudienceReader\|false\|null $audience = null` | `notifications.recipients.resolve`, `ResolveRecipients.resolve`; dependency default `notifications.recipients.school_audience` |
| `visibility` | `private ParentVisibility $visibility` | `private ParentVisibility\|false\|null $visibility = null` | `notifications.recipients.resolve`, `ResolveRecipients.resolve`; dependency default `notifications.recipients.visibility` |
| `crisisRoles` | `private ResolveCrisisRecipients $crisisRoles` | `private ResolveCrisisRecipients\|false\|null $crisisRoles = null` | `notifications.recipients.resolve`, `ResolveRecipients.resolve`; dependency default `None` |
| `crisisStakeholders` | `private CrisisStakeholderReader $crisisStakeholders` | `private CrisisStakeholderReader\|false\|null $crisisStakeholders = null` | `notifications.recipients.resolve`, `ResolveRecipients.resolve`; dependency default `notifications.recipients.identity` |
| `clubVetting` | `private ?ClubVettingAudienceReader $clubVetting = null` | `private ClubVettingAudienceReader\|false\|null $clubVetting = null` | `notifications.recipients.resolve`, `ResolveRecipients.resolve`; dependency default `notifications.recipients.academy_audience` |
| `accounts` | `private ?AccountReader $accounts = null` | `private AccountReader\|false\|null $accounts = null` | `notifications.recipients.resolve`, `ResolveRecipients.resolve`; dependency default `notifications.recipients.identity` |
| `memberships` | `private ?SchoolMembershipReader $memberships = null` | `private SchoolMembershipReader\|false\|null $memberships = null` | `notifications.recipients.resolve`, `ResolveRecipients.resolve`; dependency default `notifications.recipients.school_membership` |

## Notifications\Infrastructure\Erasure\NotificationErasureHandler::__construct

Source `Modules/Notifications/src/Infrastructure/Erasure/NotificationErasureHandler.php:16`, SHA256 `0e05c780983e10d35310583d56b7184a44c6cc6174233ec8a6e0fa25d4c02a3a`.

```php
public function __construct(private DataLifecycleRegistry|false|null $registry = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `registry` | `private DataLifecycleRegistry $registry` | `private DataLifecycleRegistry\|false\|null $registry = null` | `notifications.lifecycle.erase`, `NotificationErasureHandler.erase`; dependency default `notifications.lifecycle.contexts` |

## Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy::__construct

Source `Modules/Notifications/src/Infrastructure/Lifecycle/NotificationRetentionPolicy.php:17`, SHA256 `468f975057845198c092e9143b6e1b66bd973d795e545c85fc198a2cf9162919`.

```php
public function __construct(private PartitionRetentionPort|false|null $partitions = null, private RetentionDays|false|null $retention = null, private TenantContext|false|null $tenant = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `partitions` | `private PartitionRetentionPort $partitions` | `private PartitionRetentionPort\|false\|null $partitions = null` | `notifications.lifecycle.purge`, `NotificationRetentionPolicy.purge`; dependency default `notifications.lifecycle.purge` |
| `retention` | `private RetentionDays $retention` | `private RetentionDays\|false\|null $retention = null` | `notifications.lifecycle.purge`, `NotificationRetentionPolicy.purge`; dependency default `notifications.lifecycle.retention` |
| `tenant` | `private TenantContext $tenant` | `private TenantContext\|false\|null $tenant = null` | `notifications.lifecycle.purge`, `NotificationRetentionPolicy.purge`; dependency default `None` |

## Notifications\Infrastructure\Listeners\RouteDomainEventListener::__construct

Source `Modules/Notifications/src/Infrastructure/Listeners/RouteDomainEventListener.php:18`, SHA256 `5a2657ab0acfbf14d15ad2ed3f80df8592dc3dc101d08c99e33d2a88ef974b87`.

```php
public function __construct(private EventRoutingRegistry|false|null $routing = null, private ResolveRecipients|false|null $recipients = null, private NotificationBus|false|null $notifications = null, private NotificationAudienceReader|false|null $audience = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `routing` | `private EventRoutingRegistry $routing` | `private EventRoutingRegistry\|false\|null $routing = null` | `notifications.events.route`, `RouteDomainEventListener.handle`; dependency default `None` |
| `recipients` | `private ResolveRecipients $recipients` | `private ResolveRecipients\|false\|null $recipients = null` | `notifications.events.route`, `RouteDomainEventListener.handle`; dependency default `notifications.recipients.resolve` |
| `notifications` | `private NotificationBus $notifications` | `private NotificationBus\|false\|null $notifications = null` | `notifications.events.route`, `RouteDomainEventListener.handle`; dependency default `notifications.delivery.send` |
| `audience` | `private NotificationAudienceReader $audience` | `private NotificationAudienceReader\|false\|null $audience = null` | `notifications.events.route`, `RouteDomainEventListener.handle`; dependency default `notifications.recipients.school_audience` |

## Notifications\Infrastructure\Policy\ChannelAllowlist::__construct

Source `Modules/Notifications/src/Infrastructure/Policy/ChannelAllowlist.php:15`, SHA256 `0372bf3f57009c096095b1a78f77c1cae0124e2d1213b8fa44033a37c423c3ed`.

```php
public function __construct(private SettingsPort|false|null $settings = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `settings` | `private SettingsPort $settings` | `private SettingsPort\|false\|null $settings = null` | `notifications.settings.channel`, `ChannelAllowlist.allows`; dependency default `notifications.settings.resolve` |

## Notifications\Infrastructure\TransferNotifier::__construct

Source `Modules/Notifications/src/Infrastructure/TransferNotifier.php:15`, SHA256 `b472733e8f5b20f248e253dd2d578f77cc58790e053557f1e0e895564467b083`.

```php
public function __construct(private Container|false|null $container = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `container` | `private Container $container` | `private Container\|false\|null $container = null` | `notifications.delivery.transfer`, `TransferNotifier.notifyRecipients`; dependency default `None` |

## Notifications\Presentation\Console\RelayNotificationDeliveryIntentsCommand::handle

Source `Modules/Notifications/src/Presentation/Console/RelayNotificationDeliveryIntentsCommand.php:16`, SHA256 `beb06e370640dd7370f99d4147b8431b0a15aa5d6553bae2e32da1c469adbc16`.

```php
public function handle(NotificationBus|false|null $notifications = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `notifications` | `NotificationBus $notifications` | `NotificationBus\|false\|null $notifications = null` | `notifications.digest.relay`, `RelayNotificationDeliveryIntentsCommand.handle`; dependency default `notifications.delivery.send` |

## Notifications\Presentation\Console\SendDigestCommand::handle

Source `Modules/Notifications/src/Presentation/Console/SendDigestCommand.php:16`, SHA256 `93ee46890e3aba7e9fc0eed859a920ad9e11de5ee31fa19584b86e5d4f670280`.

```php
public function handle(DigestJob|false|null $job = null)
```

| Argument | Existing declaration | Planned declaration | Admission and first invocation |
| --- | --- | --- | --- |
| `job` | `DigestJob $job` | `DigestJob\|false\|null $job = null` | `notifications.digest.prepare`, `SendDigestCommand.handle`; dependency default `notifications.digest.prepare` |

