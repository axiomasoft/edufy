# Инвентаризация P4.3 (шаг 0.1, 2026-10-22)

Вызовы идут через `WireClient::call('<op>')` в `Infrastructure/Clients/Identity/Http*`; где адаптера нет, порт
привязан к `Infrastructure/Unavailable/Identity*`. Литералы op в тестах приведены по `rg -F`.

## Порты потребителей → новая операция
| Модуль | Порт (метод) | Сейчас | → новая op | Шаг |
|---|---|---|---|---|
| commerce/Marketplace | AccountReader, CanonicalAccountResolver, StudentAgeReader | Unavailable | principal.resolve | 2.1 |
| commerce/Marketplace | ConsentService | Unavailable | consent.read/grant/revoke | 2.2 |
| commerce/Marketplace | ParentRelationshipReader | Unavailable | guardianship.read | 2.2 |
| commerce/Marketplace | PlatformModerationReader (canReview…, actorIds…) | Unavailable | global_grants.evaluate/holders `club_vetting.review` | 2.2 |
| commerce/Marketplace | ErasureTombstones | Unavailable | без изменений | — |
| government/Government | AccountReader (exists, isPlatformAdministrator, notificationRecipientIds) | HttpIdentityAccountReader | principal.resolve | 3.1 |
| government/Government | PlatformAdministratorDirectory | (в HttpIdentityAccountReader) | global_grants.holders `platform.administer` | 3.1 |
| government/Government | MinistryAuthorization (grants `gov.*`, isPlatformAdmin, withinContext) | Unavailable | grants → локальный MinistryGrantSource (D-3); isPlatformAdmin → principal.resolve | 3.2 |
| notifications/Notifications | AccountReader | Unavailable | principal.resolve (`notifiable`) | 4.1 |
| notifications/Notifications | ParentRelationshipReader | HttpParentRelationshipReader | guardianship.read | 4.1 |
| school/Contingent, Journal | AccountReader, CanonicalAccountResolver, ParentRelationshipReader | Http (PRR) / Unavailable (CAR) | principal.resolve / guardianship.read | 5.1 |
| school/SchoolOrg | AccountGrants::isMerged | Unavailable | principal.resolve (`status=merged`) | 5.2 |
| school/SchoolOrg | AccountGrants::grants | Unavailable | **нет call sites → удалить метод** | 5.2 |
| school/SchoolOrg | SchoolCreationAuthorizer::assertAllowed(actor, country) | Unavailable | global_grants.evaluate `school.create` + `context.country_id` | 5.2 |
| school/Analytics | ParentRelationshipReader | Http | guardianship.read | 5.2 |
| school/Clubs | ParentRelationshipReader, StudentAgeReader | Http | guardianship.read / principal.resolve(age) | 5.3 |
| school/Clubs | PlatformModerationReader | Unavailable | global_grants.* `club_vetting.review` | 5.3 |
| content/Tutoring | AccountReader | Unavailable | principal.resolve | 5b |
| content/ContentStudio | AnonymizedActors | Unavailable | без изменений | — |
| files/Files | — (только тесты/фикстуры упоминают identity) | — | проверить фикстуры | 5b |
| community/Social | AccountFacts, ConsentService, ConsentHistory, ParentRelationshipReader, PrivacyReviewAuthority, StudentAgeReader | Unavailable | principal.resolve / consent.* / guardianship.read / global_grants.evaluate `privacy_review.authorize` | 6.1 |
| community/Messenger | AccountFacts (birthDate!), ParentRelationshipReader, StudentAgeReader | Unavailable | principal.resolve(age) / guardianship.read | 6.2 |
| ai/AiCore | ConsentHistory, ConsentService | Http | consent.read | 7.1 |
| ai/AiCore | PrivacyReviewAuthority, StudentAgeReader | Http | global_grants.evaluate `privacy_review.authorize` / principal.resolve | 7.2 |
| public/Showcase | ParentRelationshipReader | Unavailable | guardianship.read | 8.1 |
| moderation/Moderation | PlatformModerationReader, PrivacyReviewAuthority | Unavailable | global_grants.* | 9.1 |

## Операции из ops_absent без call sites в src потребителей (только тесты/Unavailable)
account_facts.*, account_grants.*, canonical_account_resolver.*, consent_service.grant/revoke,
ministry_authorization.*, platform_moderation_reader.*, school_creation_authorizer.assert_allowed —
порты есть, но привязаны к Unavailable; литералы op нигде не вызываются. Тесты-литералы
(Government Vetting/*OwnerTest, Contingent OwnerClientsTest, Clubs HttpOwnerReadersTest, AiCore *ClientTest,
CrisisContourTest) переводятся в шагах своих модулей.

## Enum `permission` для global_grants.* (из call sites)
| permission | Источник (порт) | context | Используется в |
|---|---|---|---|
| `platform.administer` | AccountReader.isPlatformAdministrator / PlatformAdministratorDirectory / Ministry.isPlatformAdmin | — | holders: government |
| `privacy_review.authorize` | PrivacyReviewAuthority::authorize(actor, platformOnly) | `platform_only` | ai, social, moderation; `basis` = прежняя строка-результат |
| `club_vetting.review` | PlatformModerationReader | — | marketplace, clubs, moderation (evaluate + holders) |
| `school.create` | SchoolCreationAuthorizer::assertAllowed(actor, country) | `country_id` | SchoolOrg |
Министерские `gov.*` в enum **не входят** (D-3). Имена permission — новые значения, каталог разрешает брать их из
call sites; фиксируются в схеме 1.1 (DEV-4 в STRATEGY §5).
