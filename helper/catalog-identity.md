"identity: principal, guardianship, consent, global grants (P4.3)",
      "text": "\
| Новая операция | kind | Запрос | Ответ | Заменяет |\
|---|---|---|---|---|\
| `identity.principal.resolve` | query | `account_ids: uuid[] (1..200)` | `accounts: [{account_id, exists: bool, canonical_id: uuid\\|null, history_ids: uuid[], status: enum[active, suspended, merged, erased, missing], writable: bool, platform_administrator: bool, notifiable: bool, age: {years: int\\|null, band: string\\|null, minor: bool\\|null}}]` | `account_facts.exists`, `account_facts.birth_date`, `account_reader.exists`, `.is_platform_administrator`, `.notification_recipient_ids`, `canonical_account_resolver.effective_id`, `.history_ids`, `.assert_writable`, `account_grants.is_merged`, `student_age_reader.age_band`, `.age_years`, `.is_minor`, `ministry_authorization.is_platform_admin` |\
| `identity.guardianship.read` | query | `parent_id: uuid\\|null`, `student_ids: uuid[] (0..200)` (хотя бы одно задано) | `links: [{parent_id, student_id}]` | `parent_relationship_reader.children_among`, `.links_parent_to_student`, `.parents_for_students`, `.student_ids_for_parent` |\
| `identity.consent.read` | query | `student_id: uuid`, `types: string[] (1..20)`, `school_id: uuid\\|null`, `scope: {type, id}\\|null`, `revocations_since: datetime\\|null` | `consents: [{type, current: {id, actor_id, student_id, type, school_id, policy_version, granted, granted_at}\\|null}]`, `revocations: [...]` (поля `consent_history.revocations`) | `consent_service.current`, `.current_scoped`, `.is_granted`, `consent_history.revocations` |\
| `identity.consent.grant` | command | `request` как `consent_service.grant` | как `consent_service.grant` | `consent_service.grant` |\
| `identity.consent.revoke` | command | `request` как `consent_service.revoke` | как `consent_service.revoke` | `consent_service.revoke` |\
| `identity.global_grants.evaluate` | query | `actor_id: uuid`, `permission: string`, `panel_id: string\\|null`, `context: {country_id?: uuid, platform_only?: bool}\\|null` | `allowed: bool`, `basis: string\\|null`, `decision_version: string` | `account_grants.grants`, `ministry_authorization.grants`, `platform_moderation_reader.can_review_club_vetting`, `privacy_review_authority.authorize`, `school_creation_authorizer.assert_allowed` |\
| `identity.global_grants.holders` | query | `permission: string`, `panel_id: string\\|null`, `after_id: uuid\\|null`, `limit: int (1..500)` | `actor_ids: uuid[]`, `next_after_id: uuid\\|null` | `platform_moderation_reader.actor_ids_for_club_vetting`, `platform_administrator_directory.administrator_ids` |\
\
Правила:\
- `writable=false` → адаптер потребителя бросает то же исключение, что прежний `assert_writable` (сохранить класс исключения порта).\
- `notifiable` заменяет фильтр `notification_recipient_ids`; адаптер фильтрует `account_ids` по `notifiable=true`.\
- Дата рождения не передаётся; Messenger `AccountFacts::birthDate` call sites переводятся на `age`. Если call site требует саму дату — остановиться и записать escalation (PII-минимизация).\
- `permission` для `global_grants.*` — значения из call sites потребителей; перечень фиксируется в `enum` схемы запроса.\
- Министерское членство и юрисдикция — у Government (`Government\\Authorization\\MinistryGrantSource`); Identity отвечает только за platform-level grants.\
Без изменений: `identity.contacts.resolve`, `identity.principals.exchange`, `identity.principals.validate`, `identity.erasure_tombstones.ensure_erasure_tombstone`, `identity.anonymized_actors.first_or_create_by_email`.\
Потребители: `commerce/Marketplace`, `government/Government`, `notifications/Notifications`, `school/{Contingent, Journal, SchoolOrg, Analytics, Clubs}`, `community/{Social, Messenger}`, `ai/AiCore`, `public/Showcase`, `moderation/Moderation`, `content/ContentStudio`.\
"
    },
    {
      