---
plan: EDUFY-2
item: P1.2
date: 2026-07-11
queries:
  - "Fresns account users model one account multiple users multi-identity architecture"
  - "Fresns \"account\" \"user\" multiple personas one login several profiles database structure github"
  - "Ed-Fi data standard StudentSchoolAssociation StaffEducationOrganizationAssignmentAssociation entity structure"
  - "OneRoster 1.2 data model enrollments orgs users roleType person org relationship"
  - "Slack workspace membership model one user multiple workspaces user_id team_id architecture"
  - "GitHub organization membership model user belongs to multiple organizations database design"
  - "Discourse multisite multi-tenant user group membership per site architecture"
---

# P1.2 — Паттерны multi-school membership (person↔N школ)

## Summary

Собрано 6 доноров: Fresns (обязателен по D5), Ed-Fi, OneRoster 1.2 (обязательны
по item), плюс Slack/GitHub/Discourse (зрелые multi-tenant membership-паттерны).
**ESCALATION (см. блок ниже): исследование Fresns-исходников показывает, что
`account→N users` — это НЕ паттерн «один человек состоит в N организациях»,
а паттерн «одна учётка входа → N независимых публичных персон» (анонимность/
мультиперсонажность), при этом у Fresns **tenancy = ноль** (уже CONFIRMED в
`05-Projects/03-Packages/SocKit/plans/SOCKIT/findings/P0-vendor-verdict.md`). Ed-Fi/OneRoster/Slack/GitHub —
структурно другой, взаимно согласующийся паттерн: ОДНА глобальная идентичность
человека + отдельная membership-таблица (роль/статус per-org), без дублирования
профиля на каждую организацию. Это прямо противоречит формулировке референса
в D5 плана. Независимо от этого противоречия, факты по всем 6 донорам собраны
ниже полностью — решение по паттерну для Edufy НЕ выносится (не предмет P1,
предмет P2/D5-пересмотра).

## Паттерны

### Fresns (донор по D5) — `account_id → users.account_id` (1:N)

Источник: живые миграции `github.com/fresns/fresns` (`database/migrations/`,
commit `4a763ea`), 2026-07-11.

- `accounts` — чисто auth-слой (credentials, `account_wallets` 1:1); НЕ несёт
  соц.профиля, username, avatar, bio.
- `account_connects` — pivot к OAuth-провайдерам (Google/GitHub/WeChat…),
  N на один account.
- `users` — персона/публичный профиль; FK `account_id` (non-unique index —
  многие `users` на один `account`). Каждая `users`-строка — ПОЛНОСТЬЮ
  независимая идентичность: свой `user_stats` (1:1, followers/posts/лайки),
  свой `user_logs` (аудит действий), может быть PIN-защищена для переключения
  без full logout.
- `account_wallets` — 1:1 на account (деньги — на учётке входа, не на персоне);
  `account_wallet_logs` несёт и `account_id`, и `user_id` (какая персона
  потратила).
- **Tenancy: ноль** (RAG:✅, уже CONFIRMED verify в `05-Projects/03-Packages/SocKit/plans/SOCKIT/findings/
  P0-vendor-verdict.md` строка Fresns: «multi-tenancy — ноль»). Нет понятия
  «организация» вообще — паттерн решает «один логин, много анонимных/разных
  публичных ролей на ОДНОЙ платформенной инстанции» (типично для форумов/
  соцсетей, где пользователь хочет разделить, например, «рабочий» и «хобби»
  профиль), НЕ «один человек официально состоит в нескольких организациях
  с сохранением единой узнаваемой идентичности».
- Trade-off: сильная изоляция персон (у каждой свои счётчики/подписчики/
  аудит) ценой полного дублирования профиля и невозможности «эта персона A
  и персона B — один и тот же реальный человек» на уровне схемы без
  дополнительного слоя поверх `account_id`.

### Ed-Fi (обязателен) — `StudentSchoolAssociation` / `StaffEducationOrganizationAssignmentAssociation`

Источники: docs.ed-fi.org (Enrollment domain overview, Staff domain
entities), edfi.atlassian (Enrollment Domain wiki), 2026-07-11.

- Единая сущность `Student`/`Staff` (стабильный `StudentUniqueId`/staff-id)
  существует РОВНО ОДНА на человека; связь со школой — через отдельную
  association-таблицу с составным ключом (person + org [+ год/период]).
- `StudentSchoolAssociation`: `Student` × `School` × `SchoolYear`, несёт
  `EntryDate`/`EntryGradeLevelDescriptor`/`EducationPlan`/(`ExitDate` по
  стандартной практике) — атрибуты, специфичные ИМЕННО для этого зачисления,
  не для человека вообще.
- `StaffEducationOrganizationAssignmentAssociation`: `Staff` × `EducationOrganization`
  + `PositionDescriptor`/`BeginDate`/`EndDate`; explicit-факт стандарта —
  «сотрудник может иметь НЕСКОЛЬКО assignment-ассоциаций на разные
  организации» (пример: преподаёт в одной школе, тренирует в другой) —
  прямое покрытие §A т.1 (учитель в 2+ школах). Employment (кто платит)
  моделируется ОТДЕЛЬНОЙ ассоциацией `StaffEducationOrganizationEmploymentAssociation`
  — assignment (где оказывает услуги) намеренно разведён с employment (кто
  платит) — потенциально полезная развилка для Edufy, если понадобится
  различать «преподаёт в школе» vs «трудоустроен в школе».
- Итог паттерна: person (1) — association-таблица (N) — org; человек не
  дублируется, дублируется только связь.

### OneRoster 1.2 (обязателен) — `users` + `roles` (per-org) + `enrollments` (per-class)

Источники: imsglobal.org/spec/oneroster/v1p2, learn.microsoft.com
(School Data Sync ingestion), education.ky.gov (Data Models for CUES),
2026-07-11.

- `users.csv` — ОДНА строка на человека (`sourcedId` глобально уникален),
  без фиксированной роли на самой записи.
- `roles.csv` — bridge `userSourcedId × orgSourcedId × roleType` (student/
  teacher/relative/administrator…); роль — свойство СВЯЗИ user↔org, не
  атрибут user. Прямая формулировка стандарта: один и тот же человек может
  иметь РАЗНЫЕ роли в РАЗНЫХ org (учитель в школе A + relative/guardian для
  ученика в школе C) — прямое покрытие §A т.1–3 (учитель в 2+ школах,
  родитель с детьми в разных школах).
- `enrollments.csv` — членство в КЛАССЕ (не напрямую в org); связь user↔org
  для целей расписания выводится транзитивно через class→org, но
  канонический user↔org биндинг — именно `roles`.
- `relationships.csv` (person↔person, guardian/emergencyContact) — отдельный
  граф поверх users, не смешан с org-ролями; закрывает «родитель↔ребёнок»
  как связь людей, а не как org-membership.
- Итог: три РАЗНЫХ таблицы под три разных вопроса («кто ты глобально» / «кем
  ты являешься в этой организации» / «кто с кем связан как люди») — ни одна
  не дублирует человека.

### Slack — `users` + `workspaces` + `workspace_users` (join-таблица с состоянием)

Источник: docs.slack.dev/enterprise (перевод org↔legacy team ID),
softwareengineering.stackexchange (design-обсуждение), dev.to (multi-tenancy
deep dive), 2026-07-11.

- Глобальная идентичность (`enterprise user`) отделена от workspace-локального
  ID; join-таблица `workspace_users` несёт per-workspace состояние (role,
  is_active, display_name, notification_settings) — рекомендация экосистемы:
  «не класть массив workspaces на user, использовать отдельную membership-
  сущность».
- Enterprise Grid добавляет ЕЩЁ один уровень (organization → workspaces),
  что структурно близко к возможному будущему кейсу Edufy «сеть школ» (уже
  зафиксировано как открытый вопрос в `04_ACCESS_MODEL.md` §1 — «Директор —
  сеть школ — вне scope P2»).
- Мультитенантность на уровне БД — shared-schema + RLS по `workspace_id`
  (tenant identifier на каждой строке) — паттерн, УЖЕ используемый в Edufy v2
  (`school_id` на каждой школьной таблице, `02_DATA_MODEL.md` §0).

### GitHub — `users` + `organizations` + `organization_memberships` (join как first-class сущность)

Источник: docs.github.com (REST orgs/members, About organization membership),
2026-07-11.

- Membership-строка — НЕ голый pivot (user_id, org_id), а сущность с
  `state` (pending/active), `role` (member/admin/owner), `visibility`
  (private/public), `direct_membership` (прямое vs унаследованное через
  enterprise-команды).
- Явно документировано: удаление прямого membership НЕ обязательно убирает
  унаследованный доступ через enterprise-команды — прямое членство и
  унаследованный доступ разведены как разные пути.
- Урок для Edufy: membership — не бинарный факт, а объект с жизненным циклом
  (invited → active → suspended/removed), что уже частично отражено в v2
  (`idt_student_enrollments`, `idt_school_staff` как отдельные таблицы, не
  просто FK на `users`).

### Discourse (multisite) — контрпример: НЕТ единого membership-графа

Источник: jlericson.com (multisite deep dive), meta.discourse.org (форум-
тред «one auth, no shared groups»), 2026-07-11.

- Discourse multisite — один контейнер приложения, N логически отдельных
  «сайтов»; SSO может шарить УЧЁТКУ входа, но группы/членства/профили —
  строго per-site, без встроенного центрального membership-графа.
- Явный вывод источника: для сценария «одна персона — состоит в нескольких
  тенантах централизованно» Discourse рекомендует держать источник истины
  membership СНАРУЖИ (центральная таблица `tenant_memberships`) и
  проецировать её в каждый сайт — т.е. Discourse НЕ донор паттерна
  membership, а пример антипаттерна «tenancy без централизованного membership-
  графа», полезный как предостережение (не повторять на Edufy при
  потенциальном multi-instance/network-школ сценарии).

## Сравнительная таблица

| Паттерн | Идентичность человека | Механизм N-организаций | Роль хранится | Плюсы | Минусы | Носители |
|:--|:--|:--|:--|:--|:--|:--|
| **account→N users** (Fresns) | Дублируется — N независимых персон на 1 логин | Персона = единица; нет понятия org вообще (tenancy=0) | На персоне (нет org-скоупа) | Сильная изоляция персон (анонимность), готовый UX переключения (PIN) | Не решает org-membership в принципе; человек не узнаваем как «тот же» между персонами без внешнего слоя; дублирует весь профиль/счётчики | Fresns |
| **person + org-association** | Одна на человека | Отдельная association-таблица person×org(+период), N строк | На связи (association) | Не дублирует человека; естественно несёт временные атрибуты связи (даты, роль, план); соответствует стандартам гос-отчётности | Требует join для «во всех ли школах активен» | Ed-Fi (`StudentSchoolAssociation`/`StaffEducationOrganizationAssignmentAssociation`) |
| **global user + role-per-org** | Одна на человека | Bridge-таблица user×org×roleType, роль — атрибут связи, не человека | На связи (roles) | Явно поддерживает «разные роли в разных org одновременно»; отдельный person-граф (relationships) для родственных связей | Нужно две сущности вместо одной (roles vs enrollments) при разной семантике (org-роль vs class-членство) | OneRoster 1.2 |
| **global user + membership join (rich)** | Одна на человека | Join-сущность с состоянием (role/status/visibility/direct vs inherited) | На связи (membership) | Membership — first-class объект с жизненным циклом; поддерживает многоуровневую тенантность (org→team/workspace) | Больше сущностей/индексов; нужна явная стратегия «прямое vs унаследованное» | Slack (workspace_users), GitHub (organization_memberships) |
| **изолированные тенанты без центрального графа** | Дублируется per-site, без связи | Нет — каждый «сайт» независим, синк снаружи (SSO/API) | На каждом сайте отдельно | Максимальная операционная изоляция тенантов | Нет единого membership-графа «во всех ли организациях состоит человек»; требует внешнего source of truth | Discourse multisite (контрпример/предостережение) |

## ESCALATION

**Escalation Needed: yes**

**Триггер (по Implementation Rules item P1.2):** research показал, что
паттерн `account→N users` (Fresns) СТРУКТУРНО не закрывает кейсы §A т.1–3
(«человек ↔ N ролей ↔ N школ», «преподаватель в 2+ школах», «родитель с
детьми в разных школах», «ребёнок одновременно в разных школах») — Fresns
решает другую задачу («одна учётка входа → N независимых анонимных персон
на ОДНОЙ инстанции без понятия организации», tenancy=0, уже CONFIRMED в
`05-Projects/03-Packages/SocKit/plans/SOCKIT/findings/P0-vendor-verdict.md`), а не задачу «один узнаваемый
человек официально состоит в нескольких организациях одновременно».

**Почему это меняет основание D5:** D5 (`05-Projects/01-Products/Edufy/plans/EDUFY-2/plan.md` §5) явно
называет «паттерн account→N users, донор Fresns/SocKit» референсом для
пересмотра identity-модели в P2. Пять из шести обследованных доноров
(Ed-Fi, OneRoster, Slack, GitHub + контрпример Discourse) сходятся на
ПРОТИВОПОЛОЖНОМ паттерне: одна глобальная идентичность человека + отдельная
membership/association/role-таблица per-организация (человек не
дублируется, дублируется только связь). Это ТОТ ЖЕ паттерн, который уже
ФАКТИЧЕСКИ реализован в текущем каноне v2 (внутренний факт, не оспаривается
этим item):
- `02_DATA_MODEL.md` §7 — `idt_student_enrollments`/`idt_school_staff`
  явно маппятся на Ed-Fi `StudentSectionAssociation`/`StaffSchoolAssociation`
  и OneRoster `Enrollment`, при ОДНОЙ строке `users` на человека (Ed-Fi
  Student/Staff/Contact, OneRoster User).
- `04_ACCESS_MODEL.md` §1 — прямая цитата фундамента: «9 актёров... не
  являются колонкой `users.role` — роль порождается членством
  (staff/enrollment/parent_link/registration), один `users`-аккаунт может
  нести несколько ролей в разных контекстах... `users.role` остаётся только
  платформенным дефолтом»; там же явно: «несколько школ одновременно
  возможны» для ученика и учителя, «1 родитель — N детей, в т.ч. в разных
  школах» — через AzGuard `ContextualRoleGrantSource`
  (`AuthorizationContext(contextType='school', contextId=school_id)`).

Иными словами: v2 уже реализует паттерн «person + role-per-org membership»
(Ed-Fi/OneRoster/Slack/GitHub-класс), а НЕ паттерн «1:1 человек↔школа»,
которого D5 опасался, и НЕ паттерн Fresns account→N users, который сам по
себе для задачи §A не подходит структурно. Открытый вопрос для P2 — не
«переписывать identity под Fresns», а «верифицировать/дозакрыть уже
выбранный v2-паттерн на кейсах §A т.4 (секции первоклассной сущностью —
частично уже есть `org_class_groups`/`org_class_group_members`, DP-02) и
на edge-cases N-школьности (переключение активного школьного контекста в
UI, агрегация уведомлений через N контекстов, разграничение прав при
одновременном членстве)» — это решение P2, не P1, эскалируется, чтобы P2 не
получил искажённый вход («бери Fresns-паттерн») и не переоткрывал уже
закрытый вопрос «1:1 или N:N» (он уже N:N в фундаменте).

**Рекомендация (не решение):** P1.6-синтез и P2 должны читать текущий
P2.2-фундамент (`04_ACCESS_MODEL.md` §1) КАК ФАКТ «многошкольность архитектурно
уже заложена через membership+AzGuard-контекст», и фокус P2 §A — не
«пересмотр identity-модели с нуля по Fresns», а «стресс-тест уже
реализованного membership-паттерна на конкретных сценариях владельца
(§A т.1–4) + секции как first-class + возможно пересмотр самой D5-
формулировки референса на Ed-Fi/OneRoster/Slack/GitHub вместо Fresns».
Итоговое решение — за P2/владельцем, не за этим item.

## Sources

1. Fresns — миграции `accounts`/`users`/`account_connects`/`user_stats`/
   `account_wallets`: https://github.com/fresns/fresns/tree/4a763ea27c3c24fa369caba1c26913c4dc7d2cc8/database/migrations — обращение 2026-07-11.
2. Fresns репозиторий (общий контекст): https://github.com/fresns/fresns — обращение 2026-07-11.
3. Ed-Fi — Enrollment Domain overview (StudentSchoolAssociation): https://docs.ed-fi.org/reference/data-exchange/data-standard/4/model-reference/enrollment-domain/overview/ — обращение 2026-07-11.
4. Ed-Fi — Enrollment Domain wiki (entities/references/descriptors): https://edfi.atlassian.net/wiki/spaces/EFDS5/pages/26707156/Enrollment+Domain+-+Entities+References+and+Descriptors — обращение 2026-07-11.
5. Ed-Fi — Staff Domain entities (StaffEducationOrganizationAssignmentAssociation): https://docs.ed-fi.org/reference/data-exchange/data-standard/3/model-reference/staff-domain/entities-references-and-descriptors/ — обращение 2026-07-11.
6. Ed-Fi — Analytics Middle Tier StudentSchoolDim (пример проекции): https://docs.ed-fi.org/reference/analytics-middle-tier/user-guide/collections/core-view-collection/studentschooldim-view/ — обращение 2026-07-11.
7. OneRoster 1.2 спецификация (IMS Global): https://www.imsglobal.org/spec/oneroster/v1p2 — обращение 2026-07-11.
8. OneRoster 1.2 CSV ingestion (Microsoft School Data Sync): https://learn.microsoft.com/en-us/schooldatasync/data-ingestion-with-oneroster-1.2-csv — обращение 2026-07-11.
9. OneRoster 1.2 Data Models for CUES (Kentucky Dept. of Education): https://www.education.ky.gov/districts/tech/sis/Documents/OneRoster-1.2-Data-Models-for-CUES.pdf — обращение 2026-07-11.
10. OneRoster provider details (ed.link): https://ed.link/docs/providers/oneroster/details — обращение 2026-07-11.
11. Slack Enterprise docs (org↔legacy user ID перевод): https://docs.slack.dev/enterprise/ — обращение 2026-07-11.
12. Slack workspace-membership design discussion (Software Engineering SE): https://softwareengineering.stackexchange.com/questions/432810/how-to-model-users-in-multiple-workspaces — обращение 2026-07-11.
13. Slack multi-tenancy architecture deep dive (dev.to): https://dev.to/devcorner/deep-dive-slacks-multi-tenancy-architecture-m38 — обращение 2026-07-11.
14. GitHub REST API — Organization members: https://docs.github.com/en/rest/orgs/members — обращение 2026-07-11.
15. GitHub — About organization membership: https://docs.github.com/articles/about-organization-membership — обращение 2026-07-11.
16. Discourse multisite deep dive (jlericson.com): https://jlericson.com/2024/01/02/multisite_discourse.html — обращение 2026-07-11.
17. Discourse Meta — «Multiple sites with the same user accounts»: https://meta.discourse.org/t/multiple-sites-with-the-same-user-accounts/31971 — обращение 2026-07-11.
18. Внутренний факт (не RAG, чтение фундамента): `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` §7 — маппинг Ed-Fi/OneRoster.
19. Внутренний факт (не RAG, чтение фундамента): `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/04_ACCESS_MODEL.md` §1 — текущая membership-модель v2.
20. Внутренний факт (не RAG, уже CONFIRMED в другом плане): `05-Projects/03-Packages/SocKit/plans/SOCKIT/findings/P0-vendor-verdict.md` — «Fresns... multi-tenancy — ноль».
