---
tags: [edufy, design, module-map, architecture, modular-monolith]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P5.2
moved-from: plans/EDUFY-2/root/10_design/19_MODULE_MAP.md
---

# 19 — Карта кодовых модулей мега-портала Edufy (границы, владение, DAG)

> Выход P5.2. Авторинг: Fable 5, 2026-07-11. Методология границ — СТРОГО
> вердикт P5.1 (`findings/P5-reuse-gate-architecture.md`): Edufy-локальная
> папочная конвенция **module-per-bounded-context + DDD-слои внутри модуля +
> вертикальные слайсы точечно**, без vendor module-loader'а; enforcement —
> Pest architecture tests + Deptrac с P0 реализационных планов-потомков.
> Входы: `01_CONCEPT.md` §4 (M1–M13), `root/delta-schema-v2.md` (26 дельт,
> инварианты 74–102), `05_CAPABILITY_MAP.md`, DP-01..DP-13, Phase Handoff P3
> (12 FSM-спек) и P4 (спеки 16/17/18 — потребление SocKit/Chatom/ModKit).
> Design-only (D3): это карта, не скаффолдинг; финальная форма папки
> (`Modules/<Name>` vs `src/<Name>`) и запись решения — ADR P5.3.

## 0. Как читать карту

- **Кодовый модуль** — bounded context в коде: аналог Composer-пакета по
  философии CoreX (прецедент P5.1 (в)): публичная поверхность минимальна,
  межмодульное общение только через `Contracts` (фасады/DTO/события).
  Роли классов внутри модуля — таблица ADR-004 §«Роли классов (E14a)»;
  сосед не импортирует чужой `Application`.
- **Владение таблицами** — по префиксам с явными пере-приписками на уровне
  таблиц (исторический префикс ≠ владелец: `org_club*` живёт у Clubs, а не
  у SchoolOrg). Писать в таблицу может ТОЛЬКО модуль-владелец.
- **M#** — продуктовые модули `01_CONCEPT.md` §4 (M1–M13). Примечание о
  нумерации: `05_CAPABILITY_MAP.md` авторилась до D25/D26 и использует
  собственные «M0 Identity» и «M12 Сквозные контуры» — в этой карте M12/M13
  всегда по концепции (контент-движок / real-time tutor), капабилити-мапные
  M0/M12-сквозные покрыты модулями Identity/Platform/Notifications/Files.
- **DP** — доменные проходы DP-01..DP-08 (фундамент EDUFY) и DP-09..DP-13
  (волна P2). Каждый DP приписан модулю-владельцу (§4).
- Русский текст, англ. идентификаторы; статусы/судьбы таблиц — по спекам
  16/17/18 (P4) и `delta-schema-v2.md` (P2.5).

## 1. Реестр кодовых модулей (21)

| Кодовый модуль | `module_short` | Ответственность | M# | Владение таблицами (префиксы/таблицы) | Потребляемые пакеты (owner) | Зависит от (Contracts) |
|:--|:--|:--|:--|:--|:--|:--|
| `Platform` | `platform` | shared kernel: настройки `set_` (резолвер по реестру ступеней `set_scope_levels`, D16 + P0.10/F-49), **мультитенантность: `TenantContext` + обязательный global scope + arch-тест (инв. 7, P0.10/F-52)**, `audit_log`, **шина доменных событий: outbox + relay-sweep + inbox потребителя** (контракт — `contracts/domain-events-v1.md`, P0.9/F-48), FSM-адаптер | сквозной (M0-опора) | `set_*`, `audit_log`, `domain_event_outbox`, `domain_event_inbox` | **statecraft** | — |
| `Identity` | `identity` | персона/аккаунт: профили, согласия (append-only), родительские связи, merge дублей; регистрация/онбординг; RBAC-инфраструктура (роль порождается членством — ACCESS §1/§2) | M0 (кап.-карта) | `users`, `password_reset_tokens`, `sessions`, `idt_student_profiles` (№20 — deprecated-денорм), `idt_parent_links`, `idt_consents` (№26), merge-структуры | **AzGuard** | Platform |
| `SchoolOrg` | `schoolorg` | орг-ядро школы: школы/здания/кабинеты, классы, учебные годы/периоды, календарь, нагрузка, подгруппы, классрук | M1 | `org_schools`, `org_classes`, `org_class_groups` и остальное `org_*` ядро (ИСКЛЮЧЕНИЯ: `org_club*` → Clubs; `org_countries`, `org_regions`, `org_ministries`, `org_school_ministry_history` → Government) | — | Platform, Identity |
| `Contingent` | `contingent` | членства и движение контингента: staff-членства, класс- и школа-enrollments (двухзерновая модель, инв. 91–96), переводы/академразрывы (FSM-01..FSM-10), верификация учителя (FSM-20) | M0 (членства) + §B | `idt_school_staff`, `idt_student_enrollments` (№22), `idt_school_enrollments` (№11), `idt_student_transfers` (№12), `idt_enrollment_leaves` (№13), `idt_staff_verifications` (P3) | statecraft (через Platform) | Platform, Identity, SchoolOrg, Files |
| `Timetable` | `timetable` | недельная сетка, замены/переносы, вторая смена, материализация сетка→сессии | M2 | `sch_*` | — | Platform, Identity, SchoolOrg |
| `Journal` | `journal` | журнал/дневник: уроки-сессии, оценки/шкалы/итоговые, посещаемость, поведение, ДЗ-поток, споры по оценке | M3 | `jrn_*` (ИСКЛЮЧЕНИЯ: `jrn_parent_digest`, `jrn_school_analytics_daily` → Analytics), `lsn_assignments` (as-is ДЗ-ветка) | — | Platform, Identity, SchoolOrg, Timetable, Contingent, AiCore, Files |
| `Clubs` | `clubs` | секции first-class (§A т.4): клубы, руководители, членства (инв. 85–90), сетка/занятия/посещаемость секций | **§A (DP-11; в M-нумерацию НЕ входит — норма, P0.15/D91 H-13)**: «M12» в `Database_Schema (Edufy).md` §3.15 было ошибкой — номер M12 занят контент-движком по `01_CONCEPT.md` §4 и «сквозными контурами» по `05_CAPABILITY_MAP.md`; третьего значения у номера быть не может. Якорь §3.15 исправлен тем же item'ом | `org_clubs` (№5), `org_club_staff` (№6), `org_club_members` (№7), `org_club_schedules` (№8), `org_club_sessions` (№9), `org_club_attendance` (№10) | statecraft (через Platform) | Platform, Identity, SchoolOrg, Contingent, Social, Files (D246), Journal (D248, Contracts only) |
| `Government` | `gov` | министерский контур (§C): страны, регионы, министерства, членство чиновника, история подчинения школ, read-only витрины `gov_` (инв. 80–84 — изоляция) | §C (DP-10; вне M-нумерации) | `org_countries`, `org_ministries`, **`org_regions`** (P0.15/D154 — прежде карта владельца не назначала вовсе; взаимный FK `org_regions ↔ org_ministries` разрывается ALTER-миграцией внутри ОДНОГО модуля), `org_school_ministry_history` (№2), `idt_ministry_staff` (№1), `idt_ministry_staff_verifications`, `gov_ministry_school_stats_daily` (№3), `gov_school_contingent_snapshots` (№4) | — | Platform, Identity, Files, SchoolOrg, Contingent, Analytics |
| `Social` | `social` | соцсеть на SocKit (спека 16): tenant/actor/contour-резолюция, floor-конфиг, `soc_post_meta`, promotion закрытое→публичное | M5 | `soc_post_meta`, `soc_polls`, `soc_poll_votes`, `soc_consent_review_resolutions` (P5.7; легаси прочие `soc_*` DP-05 умирает — 16 §5.1) | **SocKit** | Platform, Identity, SchoolOrg, Contingent, Moderation, AiCore |
| `Messenger` | `messenger` | мессенджер на Chatom (спека 17, D14): панель `school_messenger`, `MessengerGate` (msg_policies ДО Chatom API), holding queue, bridge-inbox SocKit-событий | M4 (`msg_`-часть) | `msg_policies`, `msg_channel_meta`, `msg_moderation_records`, `msg_held_messages`, `msg_bridge_events` (легаси `msg_*` умирает — 17 §7) | **Chatom** | Platform, Identity, SchoolOrg, Contingent, Moderation, Social, Clubs |
| `Moderation` | `moderation` | единый модерационный контур (спека 18): PrescreenGate поверх ModKit, очередь HELD/resolution, жалобы/санкции/апелляции (FSM-21), кризис-поток (сигнал → AiCore) | M4 (`mod_`-часть) + сквозная safety | `mod_reports` (№25 — морф `mkt_listings`), `mod_sanctions`, `mod_appeals` (P3) | **ModKit** | Platform, Identity, AiCore, Files, Contingent, Billing |
| `AiCore` | `aicore` | AI-ядро: реестр агентов, `ai_tasks` lifecycle (two-phase confirm), **сессии AI-репетиторства `ai_sessions`/`ai_vlm_results` (слияние контуров, P0.10/F-54)**, кризис-события, голосовой seam, метеринг LLM, person-level карта знаний (периметр inv. 77, модель уже в AiCore) | M8 | `ai_privacy_review_resolutions`, `ai_agents`, `ai_tasks`, `ai_crisis_events`, `ai_sessions`, `ai_vlm_results`, `ai_cross_border_recipients`, `ai_cross_border_notifications`, `ai_primary_collections`, `idt_knowledge_map`, `tch_*` | **AgenTools**, **Loqum**, **ControLLM** | Platform, Identity, Billing |
| `Tutoring` | `tutoring` | репетиторство/AI-уроки (B2C-контур, инв. 80-изоляция) + M13 video-режим. **Сессию AI-репетиторства и person-level карту знаний не владеет — читает/запускает через фасад AiCore** (P0.10/F-54, inv. 77) | M7 + M13 | `tut_*`, `crs_*` (№24 — enum `author_marketplace`), `lsn_*` (кроме `lsn_assignments` → Journal) | — (Loqum — только через фасад AiCore, P0.10/F-54) | Platform, Identity, Billing, Library, AiCore |
| `Marketplace` | `marketplace` | маркетплейс авторов (§K): профили, листинги, заявки-модерация (FSM-03), покупки, live-сессии, леджер автора (инв. 97–102) | §K (DP-13; вне M-нумерации) | `mkt_author_profiles` (№14), `mkt_listings` (№15), `mkt_submissions` (№16), `mkt_purchases` (№17), `mkt_live_sessions` (№18), `mkt_author_ledger` (№19) | statecraft (через Platform) | Platform, Identity, Tutoring, Billing, Moderation, Contingent, Files |
| `Billing` | `billing` | подписки/фичи as-is, AI-кредиты ledger, инвойсы/платежи, entitlements, реконсиляция трёх учётов | M10 | `bil_*` | **Tariffler** | Platform, Identity |
| `Showcase` | `showcase` | публичная витрина: сайт школы, страницы/новости (из promotion Social), заявки-лидген | M6 | `pub_*` | — | Platform, Identity, SchoolOrg, Social, Contingent, Files |
| `Library` | `library` | учебники/оцифровка/эмбеддинги (pgvector) as-is | M11 | `lib_*` | — | Platform, Files |
| `ContentStudio` | `studio` | контент-движок: база знаний с наследованием, batch-производство видео-курсов (D25/D26) | M12 | `kb_*`, `cnt_*`, `vid_*` | — | Platform, Library, AiCore, Files, Identity, Billing, Contingent |
| `Analytics` | `analytics` | read-models: родительский дайджест (№21, инв. 79), директорская витрина, дашборды; граница ClickHouse-телеметрии (D15) | M9 | `jrn_parent_digest` (№21), `jrn_school_analytics_daily`, `parent_dashboards` (as-is) | — | Platform, Identity, SchoolOrg, Contingent, Journal, Clubs, Tutoring, AiCore, Moderation, Showcase, Billing |
| `Notifications` | `notify` | уведомления по категориям/дайджест, crisis-floor (инв. 54 — недоотключаемо) | M12-сквозной (кап.-карта) / DP-08 | `ntf_*` | — | Platform + событийные контракты эмиттеров (leaf, §2) |
| `Files` | `files` | файлы: visibility, investigation hold, retention | DP-08 (сквозной) | `att_*` (msg-ветка умирает — 17 §7) | — | Platform, Identity |

## 1.1 Машинно-читаемый реестр модулей (P0.9, F-55) — SSOT границ

Таблица §1 и JSON ниже — представления для человека. В плане №2
**источник истины инструментов — `architecture/manifests/modules.json`**;
profiles/packages и поимённые data ownership manifests дополняют его.
Блок генерируется `python3 scripts/hybrid/catalog.py generate`, согласованность
проверяется `python3 scripts/hybrid/catalog.py check`. Runtime/test selector
читают машинный JSON; Markdown parser сохраняется для исторических fixtures.
Поимённое владение данными проверяется по creating migration/model evidence,
исторический префикс не назначает владельца новой таблицы автоматически.

**Почему реестр стал данными.** Обязательство «Deptrac-конфиг + Pest architecture
tests» ADR §Обязательства п. 6 было адресовано «W-слою P0 КАЖДОГО реализационного
плана-потомка». Восемь потомков слились в один мастер-план — адресат «каждого
потомка» схлопнулся в одну итерацию, и модули поздних волн (`Clubs`, `Marketplace`,
`Government`, `ContentStudio`) остались бы вне объявленных слоёв: конфиг завели бы
на девять модулей первой волны, а импорт внутренностей чужого модуля прошёл бы ревью
незамеченным (сценарий отказа F-55). Реестр-данные + arch-тест снимают зависимость
от числа итераций: непокрытый модуль краснеет, а не забывается.

**`module_short` заморожен этим item'ом** (обязательство вердикта `P0.14(г)`/D204):
выводится из ИМЕНИ модуля, а не из префикса его таблиц; строчный,
`[a-z][a-z0-9]{1,11}`, уникален среди 21; служит единым словарём для имён доменных
событий (`<module_short>.<entity>.<verb>`, `contracts/domain-events-v1.md` §1) и
ключей прав. Совпадение с префиксом таблиц допустимо (`gov`), но не требуется и не
проверяется: у Edufy префикс↔модуль не 1:1 — `org_` принадлежит трём модулям, `jrn_`
и `ai_` — двум каждый.

```json
{
  "schema_version": 1,
  "catalog_version": 1,
  "authority": "canonical_module_metadata",
  "boundary_input": {
    "path": "apps/*/service.json + modules/*/*/composer.json",
    "revision": 2,
    "sha256": "7f49312a5fa62e438749ab46f9bbe4424106e73ae6e0cd4f96b2bdb53ab4a405",
    "purpose": "permanent_service_and_module_manifest_source_set; sha256 covers sorted path/sha256 JSON"
  },
  "version": 1,
  "frozen_by": "P0.9",
  "module_root": "modules/",
  "namespace_wrapper": null,
  "attribution_status": "partial",
  "table_access_mode": "explicit",
  "table_ownership_manifest": "data-ownership.json",
  "generated_by": "tools/bin/workspace manifest --write (from modules/*/*/composer.json + apps/*/service.json; owns_* kept, see data-ownership.json)",
  "modules": [
    {"name": "Platform", "module_short": "platform", "namespace": "Platform\\", "path": "modules/platform/Platform/src/", "depends_on": [], "owns_prefixes": ["set_"], "owns_tables": ["set_definitions", "set_values", "set_scope_levels", "audit_log", "domain_event_outbox", "domain_event_inbox", "retention_partition_steps", "erasure_requests", "retention_policy_intents", "lifecycle_commands", "lifecycle_acknowledgements", "lifecycle_operations", "lifecycle_subject_evidence", "lifecycle_directory_entries", "platform_wire_commands", "audit_projection", "audit_projection_cursor", "transcript_cleanup_grants"], "not_owned": [], "packages": ["statecraft"], "service": "platform", "schema": "platform", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Platform\\PlatformServiceProvider", "path": "modules/platform/Platform/src/PlatformServiceProvider.php"}, "passport": "modules/platform/Platform/CONTEXT.md"},
    {"name": "Identity", "module_short": "identity", "namespace": "Identity\\", "path": "modules/identity/Identity/src/", "depends_on": ["Platform"], "owns_prefixes": [], "owns_tables": ["users", "password_reset_tokens", "sessions", "idt_student_profiles", "idt_parent_links", "idt_consents", "idt_login_sessions", "idt_actor_credentials", "idt_wire_commands"], "not_owned": [], "packages": ["AzGuard"], "service": "identity", "schema": "identity", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Identity\\IdentityServiceProvider", "path": "modules/identity/Identity/src/IdentityServiceProvider.php"}, "passport": "modules/identity/Identity/CONTEXT.md"},
    {"name": "Files", "module_short": "files", "namespace": "Files\\", "path": "modules/files/Files/src/", "depends_on": ["Platform", "Identity"], "owns_prefixes": ["att_"], "owns_tables": [], "not_owned": [], "packages": [], "service": "files", "schema": "files", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Files\\FilesServiceProvider", "path": "modules/files/Files/src/FilesServiceProvider.php"}, "passport": "modules/files/Files/CONTEXT.md"},
    {"name": "Billing", "module_short": "billing", "namespace": "Billing\\", "path": "modules/commerce/Billing/src/", "depends_on": ["Platform", "Identity"], "owns_prefixes": ["bil_"], "owns_tables": [], "not_owned": [], "packages": ["Tariffler"], "service": "commerce", "schema": "commerce", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Billing\\BillingServiceProvider", "path": "modules/commerce/Billing/src/BillingServiceProvider.php"}, "passport": "modules/commerce/Billing/CONTEXT.md"},
    {"name": "SchoolOrg", "module_short": "schoolorg", "namespace": "SchoolOrg\\", "path": "modules/school/SchoolOrg/src/", "depends_on": ["Platform", "Identity"], "owns_prefixes": ["org_"], "owns_tables": ["org_school_types", "org_school_networks", "org_schools", "org_academic_years", "org_buildings", "org_rooms", "org_classes", "org_class_groups", "org_terms", "org_calendar_days", "edu_disciplines", "idt_class_subjects", "org_school_census_generation", "org_report_assignments", "org_attendance_reports", "org_attendance_report_versions", "org_attendance_report_subject_maps", "org_attendance_report_audits", "org_report_command_outcomes", "org_process_instances", "org_process_versions", "org_process_work_items", "org_process_reminders", "org_process_audits", "org_public_school_cards", "org_public_school_card_journal", "org_public_school_card_commands"], "not_owned": ["org_clubs", "org_club_staff", "org_club_members", "org_club_schedules", "org_club_sessions", "org_club_attendance", "org_club_staff_verifications", "org_countries", "org_ministries", "org_regions", "org_school_ministry_history", "org_class_transfers"], "packages": [], "service": "school", "schema": "school", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "SchoolOrg\\SchoolOrgServiceProvider", "path": "modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php"}, "passport": "modules/school/SchoolOrg/CONTEXT.md"},
    {"name": "AiCore", "module_short": "aicore", "namespace": "AiCore\\", "path": "modules/ai/AiCore/src/", "depends_on": ["Platform", "Identity", "Billing"], "owns_prefixes": ["tch_"], "owns_tables": ["ai_privacy_review_resolutions", "ai_agents", "ai_tasks", "ai_task_payloads", "ai_crisis_events", "ai_sessions", "ai_vlm_results", "ai_task_slots", "ai_lesson_summaries", "ai_recommendations", "ai_cross_border_recipients", "ai_cross_border_notifications", "ai_primary_collections", "idt_knowledge_map", "ai_wire_commands", "ai_run_request_admissions", "ai_run_intents", "ai_run_executions"], "not_owned": [], "packages": ["AgenTools", "Loqum", "ControLLM"], "service": "ai", "schema": "ai", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "AiCore\\AiCoreServiceProvider", "path": "modules/ai/AiCore/src/AiCoreServiceProvider.php"}, "passport": "modules/ai/AiCore/CONTEXT.md"},
    {"name": "Library", "module_short": "library", "namespace": "Library\\", "path": "modules/content/Library/src/", "depends_on": ["Platform", "Files"], "owns_prefixes": ["lib_"], "owns_tables": [], "not_owned": [], "packages": [], "service": "content", "schema": "content", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": true, "provider": {"class": "Library\\LibraryServiceProvider", "path": "modules/content/Library/src/LibraryServiceProvider.php"}, "passport": "modules/content/Library/CONTEXT.md"},
    {"name": "Contingent", "module_short": "contingent", "namespace": "Contingent\\", "path": "modules/school/Contingent/src/", "depends_on": ["Platform", "Identity", "SchoolOrg", "Files"], "owns_prefixes": [], "owns_tables": ["idt_school_staff", "idt_student_enrollments", "idt_school_enrollments", "idt_student_transfers", "idt_enrollment_leaves", "idt_staff_verifications", "idt_student_expulsions", "idt_enrollment_orders", "idt_education_documents", "idt_promotion_facts", "org_class_transfers", "idt_staff_sanctions", "idt_sanction_projection_source", "idt_sanction_projection_runs", "idt_sanction_projection_records", "idt_reporting_source_observations", "idt_enrollment_capture_changes", "idt_staff_capture_changes", "idt_document_capture_changes"], "not_owned": [], "packages": [], "service": "school", "schema": "school", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Contingent\\ContingentServiceProvider", "path": "modules/school/Contingent/src/ContingentServiceProvider.php"}, "passport": "modules/school/Contingent/CONTEXT.md"},
    {"name": "Timetable", "module_short": "timetable", "namespace": "Timetable\\", "path": "modules/school/Timetable/src/", "depends_on": ["Platform", "Identity", "SchoolOrg"], "owns_prefixes": ["sch_"], "owns_tables": [], "not_owned": [], "packages": [], "service": "school", "schema": "school", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Timetable\\TimetableServiceProvider", "path": "modules/school/Timetable/src/TimetableServiceProvider.php"}, "passport": "modules/school/Timetable/CONTEXT.md"},
    {"name": "Moderation", "module_short": "moderation", "namespace": "Moderation\\", "path": "modules/moderation/Moderation/src/", "depends_on": ["Platform", "Identity", "AiCore", "Files", "Contingent", "Billing"], "owns_prefixes": ["mod_"], "owns_tables": ["mod_sanction_source", "mod_sanction_changes", "mod_sanction_snapshots", "mod_held_review_admissions", "mod_held_review_decisions"], "not_owned": [], "packages": ["ModKit"], "service": "moderation", "schema": "moderation", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Moderation\\ModerationServiceProvider", "path": "modules/moderation/Moderation/src/ModerationServiceProvider.php"}, "passport": "modules/moderation/Moderation/CONTEXT.md"},
    {"name": "Tutoring", "module_short": "tutoring", "namespace": "Tutoring\\", "path": "modules/content/Tutoring/src/", "depends_on": ["Platform", "Identity", "Billing", "Library", "AiCore"], "owns_prefixes": ["tut_", "crs_", "lsn_"], "owns_tables": [], "not_owned": ["lsn_assignments", "ai_sessions", "ai_vlm_results", "idt_knowledge_map"], "packages": [], "service": "content", "schema": "content", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": true, "provider": {"class": "Tutoring\\TutoringServiceProvider", "path": "modules/content/Tutoring/src/TutoringServiceProvider.php"}, "passport": "modules/content/Tutoring/CONTEXT.md"},
    {"name": "Journal", "module_short": "journal", "namespace": "Journal\\", "path": "modules/school/Journal/src/", "depends_on": ["Platform", "Identity", "SchoolOrg", "Timetable", "Contingent", "AiCore", "Files"], "owns_prefixes": ["jrn_"], "owns_tables": ["lsn_assignments", "jrn_reporting_source_observations"], "not_owned": ["jrn_parent_digest", "jrn_school_analytics_daily", "jrn_school_fact_publications"], "packages": [], "service": "school", "schema": "school", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Journal\\JournalServiceProvider", "path": "modules/school/Journal/src/JournalServiceProvider.php"}, "passport": "modules/school/Journal/CONTEXT.md"},
    {"name": "Social", "module_short": "social", "namespace": "Social\\", "path": "modules/community/Social/src/", "depends_on": ["Platform", "Identity", "SchoolOrg", "Contingent", "Moderation", "AiCore"], "owns_prefixes": [], "owns_tables": ["soc_consent_review_resolutions", "soc_post_meta", "soc_post_promotions", "soc_polls", "soc_poll_votes", "soc_class_surfaces"], "not_owned": [], "packages": ["SocKit"], "service": "community", "schema": "community", "process_roles": ["http", "worker", "realtime", "scheduler", "console"], "skeleton": false, "provider": {"class": "Social\\SocialServiceProvider", "path": "modules/community/Social/src/SocialServiceProvider.php"}, "passport": "modules/community/Social/CONTEXT.md"},
    {"name": "Clubs", "module_short": "clubs", "namespace": "Clubs\\", "path": "modules/school/Clubs/src/", "depends_on": ["Platform", "Identity", "SchoolOrg", "Contingent", "Journal", "Social", "Files"], "owns_prefixes": [], "owns_tables": ["org_clubs", "org_club_staff", "org_club_members", "org_club_schedules", "org_club_sessions", "org_club_attendance", "org_club_staff_verifications"], "not_owned": [], "packages": [], "service": "school", "schema": "school", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Clubs\\ClubsServiceProvider", "path": "modules/school/Clubs/src/ClubsServiceProvider.php"}, "passport": "modules/school/Clubs/CONTEXT.md"},
    {"name": "Messenger", "module_short": "messenger", "namespace": "Messenger\\", "path": "modules/community/Messenger/src/", "depends_on": ["Platform", "Identity", "SchoolOrg", "Contingent", "Moderation", "Social", "Clubs"], "owns_prefixes": ["msg_"], "owns_tables": [], "not_owned": [], "packages": ["Chatom"], "service": "community", "schema": "community", "process_roles": ["http", "worker", "realtime", "scheduler", "console"], "skeleton": false, "provider": {"class": "Messenger\\MessengerServiceProvider", "path": "modules/community/Messenger/src/MessengerServiceProvider.php"}, "passport": "modules/community/Messenger/CONTEXT.md"},
    {"name": "Marketplace", "module_short": "marketplace", "namespace": "Marketplace\\", "path": "modules/commerce/Marketplace/src/", "depends_on": ["Platform", "Identity", "Tutoring", "Billing", "Moderation", "Contingent", "Files"], "owns_prefixes": ["mkt_"], "owns_tables": [], "not_owned": [], "packages": [], "service": "commerce", "schema": "commerce", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Marketplace\\MarketplaceServiceProvider", "path": "modules/commerce/Marketplace/src/MarketplaceServiceProvider.php"}, "passport": "modules/commerce/Marketplace/CONTEXT.md"},
    {"name": "Showcase", "module_short": "showcase", "namespace": "Showcase\\", "path": "modules/public/Showcase/src/", "depends_on": ["Platform", "Identity", "SchoolOrg", "Social", "Contingent", "Files"], "owns_prefixes": ["pub_"], "owns_tables": ["pub_school_cards", "pub_school_card_inbox", "pub_school_card_rebuilds"], "not_owned": [], "packages": [], "service": "public", "schema": "public_portal", "process_roles": ["http", "worker", "console"], "skeleton": false, "provider": {"class": "Showcase\\ShowcaseServiceProvider", "path": "modules/public/Showcase/src/ShowcaseServiceProvider.php"}, "passport": "modules/public/Showcase/CONTEXT.md"},
    {"name": "ContentStudio", "module_short": "studio", "namespace": "ContentStudio\\", "path": "modules/content/ContentStudio/src/", "depends_on": ["Platform", "Library", "AiCore", "Files", "Identity", "Billing", "Contingent"], "owns_prefixes": ["kb_", "cnt_", "vid_"], "owns_tables": ["kb_material_originals", "kb_material_rights_revisions", "kb_material_processing_attempts"], "not_owned": [], "packages": [], "service": "content", "schema": "content", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "ContentStudio\\ContentStudioServiceProvider", "path": "modules/content/ContentStudio/src/ContentStudioServiceProvider.php"}, "passport": "modules/content/ContentStudio/CONTEXT.md"},
    {"name": "Analytics", "module_short": "analytics", "namespace": "Analytics\\", "path": "modules/school/Analytics/src/", "depends_on": ["Platform", "Identity", "SchoolOrg", "Contingent", "Journal", "Clubs", "Tutoring", "AiCore", "Moderation", "Showcase", "Billing"], "owns_prefixes": [], "owns_tables": ["jrn_parent_digest", "jrn_school_analytics_daily", "jrn_school_fact_publications"], "not_owned": [], "packages": [], "service": "school", "schema": "school", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Analytics\\AnalyticsServiceProvider", "path": "modules/school/Analytics/src/AnalyticsServiceProvider.php"}, "passport": "modules/school/Analytics/CONTEXT.md"},
    {"name": "Government", "module_short": "gov", "namespace": "Government\\", "path": "modules/government/Government/src/", "depends_on": ["Journal", "Platform", "Identity", "Files", "SchoolOrg", "Contingent", "Analytics"], "owns_prefixes": ["gov_"], "owns_tables": ["org_countries", "org_ministries", "org_regions", "org_school_ministry_history", "idt_ministry_staff", "idt_ministry_staff_verifications", "gov_school_fact_inputs", "gov_school_fact_backfills"], "not_owned": [], "packages": [], "service": "government", "schema": "government", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Government\\GovernmentServiceProvider", "path": "modules/government/Government/src/GovernmentServiceProvider.php"}, "passport": "modules/government/Government/CONTEXT.md"},
    {"name": "Notifications", "module_short": "notify", "namespace": "Notifications\\", "path": "modules/notifications/Notifications/src/", "depends_on": ["Identity", "Journal", "Platform", "Clubs"], "owns_prefixes": ["ntf_"], "owns_tables": ["notifications", "notification_delivery_intents", "notification_partition_steps", "notification_external_intents", "notification_external_authorizations"], "not_owned": [], "packages": [], "service": "notifications", "schema": "notifications", "process_roles": ["http", "worker", "scheduler", "console"], "skeleton": false, "provider": {"class": "Notifications\\NotificationsServiceProvider", "path": "modules/notifications/Notifications/src/NotificationsServiceProvider.php"}, "passport": "modules/notifications/Notifications/CONTEXT.md"}
  ]
}
```

**Порядок элементов `modules` — топологический** (§2): каждый модуль стоит правее
всех, от кого зависит. Это делает DAG-проверку разбором, а не чтением: индекс
элемента больше индекса любого его `depends_on`.

**Что блок НЕ утверждает (граница, зафиксированная явно).**
`"attribution_status": "partial"` — весь исторический каталог схемы включает домены вне
активного плана. Для исполняемых таблиц приписка обязательна до их миграции. D235
(2026-09-12) синхронизировал JSON с владельцами дельт §5: новые Contingent-таблицы,
org_class_transfers, club verification, AI-носители и idt_class_subjects. Минимальный
edu_disciplines принадлежит SchoolOrg (P3.1); edu_/prg_ целиком этим не вводятся.
Arch-тест F-55 (ниже) этим не затронут — он сверяет МОДУЛИ, неймспейсы и слои, а
не владение таблицами; владением занимается отдельное PHPStan-правило (инв. 122,
механизм назначает `P0.11`), и поставляется в P1.3 до первой новой миграции. Неразрешённая или неоднозначная
приписка активной таблицы — ошибка; молчаливого пропуска нет.
Расхождение с §1, снятое здесь же: §1 писала владение `Platform` как `audit_logs`,
фактическая таблица схемы — `audit_log` (§1 БД-спеки, «Прочее»); блок несёт
фактическое имя.

### Arch-тест «карта == composer PSR-4 == слои Deptrac» (спецификация для `P1.3`)

Тест пишется в фазе `P1` без дополнительных вопросов — ниже названо всё, что он
читает, с чем сверяет и что считает нарушением.

**Читает три источника:**

1. блок выше (`19_MODULE_MAP.md` §1.1) — 21 запись;
2. `composer.json` корня, секция `autoload.psr-4` — карта «namespace-корень → путь»;
3. `deptrac.yaml` — определения слоёв и правила `ruleset`.

**Сверяет (каждый пункт — отдельный ассерт с внятным сообщением):**

| # | Утверждение | Нарушение |
|:-:|:--|:--|
| 1 | Для КАЖДОЙ записи реестра в `psr-4` есть ровно одна пара `"<Name>\\" => "Modules/<Name>/src/"` | модуль объявлен картой, но не подключён composer'ом — код модуля не автозагружается либо лежит не там |
| 2 | Обратно: каждая `psr-4`-запись вида `Modules/*/src/` имеет строку в реестре | модуль заведён в коде мимо карты (**uncovered module**) |
| 3 | `namespace` записи — голое `<Name>\`, без обёртки `Modules\` (D18) | нарушение формы namespace-корня |
| 4 | Каждому модулю реестра соответствует слой Deptrac с тем же именем, собранный по `Modules/<Name>/src/` | модуль вне слоёв — импорт его внутренностей чужим модулем не ловится (**uncovered token**) |
| 5 | Deptrac запускается с `--report-uncovered --fail-on-uncovered` (вердикт `P0.14(д)`/D205) | непокрытый токен молча проходит |
| 6 | Множество рёбер `ruleset` Deptrac ⊆ множеству `depends_on` реестра | модуль зависит от того, чего карта ему не разрешала |
| 7 | Порядок `modules` топологичен: индекс каждого `depends_on` меньше индекса модуля | цикл в DAG либо рассинхрон карты (§2) |
| 8 | `module_short` уникальны среди 21 и матчат `^[a-z][a-z0-9]{1,11}$` | коллизия неймспейсов событий/прав (инв. 123) |
| 9 | Каталог `Modules/*/` без записи в реестре отсутствует | модуль на диске мимо карты и composer'а |

**Что тест НЕ проверяет** (чтобы граница была явной): владение таблицами (инв. 122,
`P0.11`), содержимое `Contracts/` (F-58, ADR), уникальность PSR-4-префикса против
пакетов экосистемы (F-59 — отдельный CI-шаг, ADR-004).

> **D246 (2026-09-15):** Clubs → Files для AttachFile/ReplaceAttachments/registry;
> Notifications → Clubs Contracts только для ClubVettingAudienceReader.
> Clubs → Notifications не добавляется; event transport — Platform. P10.4 реализует новый sanction port через Moderation → Contingent Contracts (D246), без обратного ребра.
> Deptrac Contracts-рёбра синхронизирует P7.2, без generic bypass.
>
> **D248 (2026-09-15):** Clubs → Journal разрешено только для typed lesson-read
> Contracts. Clubs не зависит от Timetable; Journal получает время и effective schedule
> только через Timetable Contracts. Обратное Journal → Clubs ребро не вводится.

> **P4.1 boundary baseline (2026-09-24).** Реестр остаётся источником module
> names и допустимых `Contracts`-рёбер. `ModuleBoundaryGuardTest` дополнительно
> фиксирует exact-symbol baseline существующих internal imports: новый internal
> symbol или undeclared Contracts edge краснит тест, а не расширяет allowlist
> автоматически. Осознанный обратный порт ровно один —
> `Notifications → Contingent\Contracts\TransferNotifier`; он изолирован слоем
> `TransferNotificationPort`. Исторический `Billing → SchoolOrg` сужен в
> Deptrac с whole-module до exact `SchoolOrg\Domain\Models\School` через
> `SchoolOrgSchoolModel`; удалить этот compatibility seam после появления
> owner-контракта SchoolOrg. Владение таблицами по-прежнему определяется JSON,
> поэтому `org_regions` принадлежит Government, dynamic write target остаётся
> ошибкой, а FK из миграции владельца не даёт вызывающему модулю права писать в
> чужую таблицу.

## 2. DAG зависимостей

Топологический порядок (каждый модуль зависит только от стоящих ЛЕВЕЕ —
подтверждение ацикличности перечислением): `Platform` → `Identity` →
`Files` → `Billing` → `SchoolOrg` → `AiCore` → `Library` → `Contingent` →
`Timetable` → `Moderation` → `Tutoring` → `Journal` → `Social` → `Clubs` →
`Messenger` → `Marketplace` → `Showcase` → `ContentStudio` → `Analytics` →
`Government` → `Notifications`. Проверено по столбцу «Зависит от» §1:
ни одно ребро не указывает вправо — **циклов нет (ацикличность: ✅)**.

```mermaid
flowchart TD
    subgraph kernel [Ядро]
        Platform
        Identity --> Platform
        Files --> Identity
        Billing --> Identity
    end
    SchoolOrg --> Identity
    AiCore --> Billing
    AiCore --> Identity
    Library --> Files
    Contingent --> SchoolOrg
    Timetable --> SchoolOrg
    Moderation --> AiCore
    Moderation --> Files
    Tutoring --> AiCore
    Tutoring --> Library
    Tutoring --> Billing
    Journal --> Timetable
    Journal --> Contingent
    Journal --> AiCore
    Journal --> Files
    Social --> Contingent
    Social --> Moderation
    Social --> AiCore
    Clubs --> Contingent
    Clubs --> Social
    Messenger --> Contingent
    Messenger --> Moderation
    Messenger --> Social
    Messenger --> SchoolOrg
    Messenger --> Clubs
    Marketplace --> Tutoring
    Marketplace --> Billing
    Marketplace --> Moderation
    Marketplace --> Contingent
    Marketplace --> Files
    Showcase --> Social
    Showcase --> SchoolOrg
    ContentStudio --> Library
    ContentStudio --> AiCore
    Analytics --> Journal
    Analytics --> Contingent
    Analytics --> Clubs
    Analytics --> Tutoring
    Government --> Files
    Government --> Analytics
    Government --> Contingent
    Notifications -. события эмиттеров .-> Journal
    Notifications -. события .-> Messenger
    Notifications -. события .-> Moderation
```

> ⚠ **Привязка профиля обучения к материалам — ребро НЕ заводится, порт инвертирован**
> (`P0.15`, 2026-08-13, D137). Предмет: `idt_knowledge_map.kb_topic_id uuid? → kb_topics`
> (`ON DELETE SET NULL`) — таблица принадлежит `AiCore`, цель FK — `ContentStudio`.
> **D137 объявлял «появляется ребро `AiCore → ContentStudio\Contracts`, обратного ребра
> нет».** Обратное ребро **есть**: `ContentStudio → AiCore` существует в реестре §1.1 с
> момента заморозки (`ContentStudio` вызывает `AgentRunner` на каждой генерации).
> Прямое исполнение буквы D137 создало бы **цикл** в DAG, который §2 объявляет ацикличным,
> и первый же прогон arch-теста «рёбра ruleset ⊆ depends_on» покраснел бы.
>
> **Нормативная форма — инверсия зависимости (порт объявляет ПОТРЕБИТЕЛЬ).** Интерфейс
> `AiCore\Contracts\TopicResolutionPort` объявляется **внутри `AiCore`** как требуемый
> порт; адаптер, его реализующий, поставляет `ContentStudio` — то есть направление
> импорта остаётся `ContentStudio → AiCore`, единственное и уже объявленное. Миграция
> колонки физически размещается в `modules/ai/AiCore` (владелец таблицы), путь записи —
> сервис профиля `AiCore`. Свойство «карта не несёт ребра `AiCore → ContentStudio`»
> сохраняется как **тестируемое**: появление такого ребра в `deptrac.yaml` есть нарушение,
> а не расширение. Расхождение с буквой D137 названо здесь, а не исполнено молча.

Для читаемости на графе опущены: рёбра `* → Platform` (зависимость всех),
большинство рёбер `* → Identity`/`* → Files` (ядро-сервисы) и часть
событийных подписок `Notifications` (Notifications — лист DAG, на него не
зависит никто). Полный источник истины рёбер — столбец «Зависит от» §1,
граф — иллюстрация несущих связей; ацикличность доказывается порядком выше,
не картинкой.

## 3. Правила стыков

### 3.1 Общие правила (методология P5.1, философия CoreX)

1. **Только Contracts.** Межмодульное обращение — исключительно через
   публичную поверхность модуля-владельца (`Modules/<Name>/Contracts`:
   интерфейсы фасадов, DTO, доменные события). Импорт внутренних классов
   чужого модуля (Domain/Application/Infrastructure) — ЗАПРЕЩЁН.
2. **Чужие таблицы неприкосновенны.** Прямой доступ к таблице чужого модуля
   (Eloquent-модель, Query Builder, raw SQL) запрещён в обе стороны — чтение
   через фасад/read-model владельца, запись только владельцем. FK на уровне
   БД между модулями допустимы (один PostgreSQL, целостность дешевле), но
   FK ≠ право доступа из кода.
   **Владение определяет КАРТА, а не префикс имени таблицы** (P0.9, инв. 122):
   строка §1/§1.1 с её поимёнными исключениями — единственный источник ответа
   «чья таблица». Префиксное правило ложно на трёх префиксах сразу (`org_` —
   три владельца, `jrn_` и `ai_` — по два).
   **Write-фасад — форма записи в чужой домен (P0.9, F-47).** Модулю, которому
   нужен эффект в чужой таблице, доступны ровно два пути: (а) публикация
   доменного события — INSERT делает владелец своим идемпотентным обработчиком;
   (б) вызов write-метода `Contracts`-фасада владельца, если эффект обязан быть
   синхронным и подтверждённым вызывающему. Третьего («у меня есть модель, я
   запишу сам») не существует. Каталог доменных tools AiCore приведён к этому
   правилу построчно — `08_AI_AGENT_LAYER.md` §4.
3. **Восходящие связи — событиями, и у событий есть контракт.** Координатор
   процесса (напр., перевод в `Contingent`) публикует доменные события шагов;
   домены-подписчики (Clubs/Social/Messenger) исполняют СВОИ судьбы по матрице
   DP-12 §2.3 идемпотентными обработчиками. Это явный смоделированный шаг
   процесса, не ретроактивный автокаскад (инв. 55 сохраняется).
   **Нормативная форма механизма — `design/contracts/domain-events-v1.md`**
   (P0.9, F-48): конверт события, `<module_short>.<entity>.<verb>`-имя,
   версионирование схемы payload, гарантия **at-least-once** через transactional
   outbox (`domain_event_outbox`, §3.20 БД-спеки), relay-sweep как ЕДИНСТВЕННЫЙ
   владелец ретраев, dead-letter вместо бесконечных попыток, идемпотентность
   потребителя через inbox-дедупликацию (`domain_event_inbox`), политика
   депрекации `deprecate → alias → remove`. До `P0.9` ячейка «конвенции доменных
   событий/шины» была за `Platform` записана и пуста (F-48 `[Blocker]`) —
   формулировка «подписчики исполняют идемпотентными обработчиками» описывала
   ОБЯЗАННОСТЬ подписчика, но не механизм, который вообще доставит ему событие.
   «Используем Laravel Events» этот пункт НЕ закрывает: внутрипроцессное событие
   теряется при откате транзакции и при падении процесса после коммита.
4. **DAG-инвариант.** Направление зависимостей — только «влево» по
   топологическому порядку §2. Обнаруженный цикл = дефект дизайна:
   разруливается событием (инверсия) или переносом владения, решение
   фиксируется в этом доке (append).
5. **Один owner-модуль на пакет экосистемы** (прецедент радара
   `corex/auth`→AzGuard, P5.1 (в)): адаптер пакета живёт РОВНО в одном
   модуле, остальные потребляют через его фасад. Размазывать SDK-вызовы
   пакета по модулям — запрещено.
6. **Enforcement с первого дня:** Deptrac-слои per модуль + architecture-тесты
   сьюта `Arch` («домен говорит с доменом только через Contracts») — без
   автоматических проверок границы дрейфуют в ball of mud (несущая оговорка
   P5.1 (б-enf), RAG:✅ перенос из P1.5 §5, 2026-07-11).
   **Адресат переназначен (P0.9, F-55):** прежняя формулировка «входят в W-слой
   P0 КАЖДОГО реализационного плана-потомка» потеряла адресата, когда восемь
   потомков слились в один мастер-план — обязательство исполнилось бы РОВНО ОДИН
   раз, и модули поздних волн остались бы вне слоёв. Действующая форма: слои
   заводятся по машинно-читаемому реестру §1.1, а не по списку модулей текущей
   волны; непокрытый модуль краснеет arch-тестом (§1.1, ассерты 2/4/9) и
   `deptrac --report-uncovered --fail-on-uncovered`. Носитель обязательства —
   фаза `P1` (`P1.3`); инструментарий — `deptrac/deptrac` + Pest без
   `pest-plugin-arch` (вердикт `P0.14(д)`/D205).
7. **Замороженные контракты пакетов read-only:** дыра стыка → gap-register /
   contribution-proposal по package-contribution-protocol (прецедент P4.3),
   не самоправка и не обход в host-коде.

### 3.2 Стыки пакетов экосистемы (9/9)

| Пакет | Owner-модуль | Форма стыка | Потребители через фасад owner'а |
|:--|:--|:--|:--|
| **AzGuard** | `Identity` | RBAC: роль порождается членством (ACCESS §1/§2); Identity регистрирует Gate/Policy — остальные модули используют штатную авторизацию Laravel, не SDK AzGuard | все модули (через Gate) |
| **SocKit** | `Social` | панель/поверхности/группы/посты; contour-реестр `[class, school]`, floor-конфиг (спека 16 §2–§3); фасад создания групп и постов | Clubs (соц-фасад клуба, `sockit_group_ref`), Showcase (promotion в `public_page`), Messenger (контракт событий SocKit→Chatom v1.1 — через событийные контракты Social) |
| **Chatom** | `Messenger` | панель `school_messenger`, кастомные channel types, `MessengerGate` (msg_policies ДО API), `PrescreenGate` в pipeline, host-таблицы (спека 17 §1/§3) | никто напрямую; каналы для чужих сценариев — фасад Messenger |
| **ModKit** | `Moderation` | prescreen stage-engine по контракту `sockit-moderation-prescreen` v1.2, политика per-surface, premod-стадия (спека 18 §1–§3) | Social, Messenger, Marketplace — только через `PrescreenGate` |
| **AgenTools** | `AiCore` | tool-контракты two-phase confirmation вокруг `ai_tasks` (DP-06, конвергенция подтверждена — кап.-карта §16) | Journal (ДЗ-проверка), Moderation (агент модерации), ContentStudio |
| **Loqum** | `AiCore` | голосовой seam: сессии репетитора + диктовка учителя (контракт A-03) | Tutoring, Journal (диктовка) — **только через фасад AiCore**. Прежнее отклонение «Tutoring потребляет Loqum напрямую» снято `P0.10`/F-54 вместе с его единственным основанием (as-is-наследие), правило one-owner (§3.1 п. 5) выполняется без исключений |
| **statecraft** | `Platform` | FSM-адаптер (Topology/Guard/Policy/именованные рёбра — радар §2 «FSM-DSL», Edufy — заявленный потребитель) | Contingent (FSM-01..10, 20), Marketplace (FSM-03, submissions), Clubs (членство), Moderation (FSM-21, апелляции) |
| **ControLLM** | `AiCore` | метеринг LLM-потребления на Prism-уровне (радар: учёт+статистика, НЕ шлюз; append-only usage-события) | никто напрямую — метеринг прозрачен, агрегаты читает Billing/Analytics через фасад AiCore |
| **Tariffler** | `Billing` | тарифы/entitlement/квоты (`canConsume/remaining`, БЕЗ биллинга — радар §2); тарифные планы и AI-лимиты поверх `bil_`-леджера | AiCore (гейт кредитов перед запуском `ai_tasks` — через фасад Billing), Marketplace (комиссионный конфиг) |

### 3.3 Точки расширения сквозных модулей (P0.9, F-53)

Сквозные модули (`Notifications`, `Moderation`, `Analytics`, `Platform`) обслуживают
домены, которых на момент их проектирования не существовало. Пока их точки
расширения были закрытыми enum'ами и фиксированными морфами, каждый новый домен
(маркетплейс, гос-контур, секции) стоил правки ЧУЖОГО модуля — либо автор писал в
чужую категорию, что тише и хуже. Форма исправления одна и та же: **реестр с
колонкой владельца, куда модуль-владелец объекта регистрирует свою строку сам.**

| Точка расширения | Носитель после `P0.9` | Кто регистрирует | Что было |
|:--|:--|:--|:--|
| Категория уведомления | таблица `ntf_categories` (§3.9 БД-спеки), FK из `ntf_preferences.category`, колонка `owner_module` | owner-declared `contracts/<service>/notifications/v1/categories.json`; release-команда `notifications:catalog:sync` атомарно пишет локальную проекцию | закрытый PHP-enum из 12 значений в `Notifications` |
| Морф-цель жалобы | таблица `mod_reportable_types` (§3.5 БД-спеки), FK из `mod_reports.reportable_type`, колонки `owner_module`/`carrier` | модуль-владелец объекта | фиксированный список в теле `mod_reports` (дельта №25 добавляла `mkt_listings` правкой чужой таблицы) |
| Реестр витрин (read-models) | **компилируемый code-реестр** `Platform\Contracts\ReadModelRegistry` — модуль объявляет: ключ, источники, режим обновления (`event_driven`/`nightly`), контракт курсора (§0.1 либо §0.2 БД-спеки), SLA свежести | модуль-владелец витрины в своём ServiceProvider | перечисление витрин прозой (§3.13 БД-спеки, DP-08 §2.4) |

**Почему реестр витрин — код, а не таблица** (осознанное расхождение с буквой
директивы F-53, которая просит «данные-реестры» для всех трёх). Витрина — это
объект СХЕМЫ: её существование уже описано DDL и миграцией. Строка в таблице-реестре
была бы вторым носителем истины о том же факте, расходящимся при первой же
миграции, — ровно тот класс дефекта, против которого написаны инв. 115/116.
Требование директивы («регистрация модулем-владельцем, а не перечисление в прозе»)
исполнено компилируемым реестром: он так же машинно проверяем (arch-тест «каждая
таблица-витрина §3.13 объявлена ровно одним модулем»), но не дублирует DDL.

**Категории как данные.** Producer объявляет категорию в своём release JSON; Notifications проверяет owner и разрешённых HTTP producers локально. Старые PHP-регистраторы, consumer-порты CategoryRegistry и обратное Deptrac-исключение удалены. Единственный дополнительный HTTP producer — school для AI crisis; bearer/grants обязательны, право на события не расширяется.

**Что эти реестры НЕ отменяют.** `crisis`-категория остаётся недоотключаемой
(инв. 54) — регистрация категории даёт право её ЗАВЕСТИ, а не право ослабить
платформенный floor; строка `ntf_categories.is_crisis_floor` — носитель этого
свойства, а не настройка школы.

## 4. Маппинг DP-01..DP-13 → кодовые модули

| DP | Домен | Модуль-владелец | Примечание |
|:--|:--|:--|:--|
| DP-01 | identity, членства, согласия, `set_` | `Identity` + `Contingent` + `Platform` | identity-ядро/согласия — Identity; членства/онбординг-процессы — Contingent; `set_`-резолвер — Platform |
| DP-02 | орг-ядро + расписание | `SchoolOrg` + `Timetable` | материализация сетки — Timetable, факт-сессии — Journal |
| DP-03 | журнал/ДЗ | `Journal` | |
| DP-04 | мессенджер + модерация | `Messenger` + `Moderation` | D14: носитель — Chatom; safety-требования DP-04 живут в MessengerGate/PrescreenGate/host-таблицах (спека 17 §6) |
| DP-05 | соцсеть + витрина | `Social` + `Showcase` | носитель контента — SocKit (спека 16 §5.1), host-надстройка `soc_post_meta` |
| DP-06 | AI-агенты + Loqum | `AiCore` | контур един: `ai_sessions`/`ai_vlm_results` и адаптер Loqum принадлежат AiCore (`P0.10`/F-54); Tutoring — потребитель через фасад. Триггера слияния больше нет — слияние выполнено |
| DP-07 | биллинг/кредиты | `Billing` | |
| DP-08 | сквозные: уведомления/файлы/read-models | `Notifications` + `Files` + `Analytics` | audit/каскадная матрица — Platform (конвенции) + владельцы контуров |
| DP-09 | multi-school identity | `Identity` (+ `Contingent`) | вердикт D5-R: ядро N:N, person-слой не вводится; деprecated-денорм №20 — Identity, digest №21 — Analytics |
| DP-10 | министерский контур | `Government` | физическая граница изоляции — префикс `gov_` (grep-проверяемо), инв. 80–84 |
| DP-11 | секции | `Clubs` | соц-фасад клуба — через фасад Social (две связанные сущности, DP-11 §0.2) |
| DP-12 | переходы (данные) | `Contingent` | судьбы в чужих доменах — событиями процесса (§3.1 п.3) |
| DP-13 | маркетплейс §K | `Marketplace` | платформенный контур без `school_id` (инв. 97), входит в периметр изоляции инв. 80 |

## 5. Приписка сущностей `delta-schema-v2.md` владельцам (26/26)

| № дельты | Сущность/изменение | Модуль-владелец |
|:-:|:--|:--|
| 1 | `idt_ministry_staff` | Government |
| 2 | `org_school_ministry_history` | Government |
| 3 | `gov_ministry_school_stats_daily` | Government |
| 4 | `gov_school_contingent_snapshots` | Government |
| 5–10 | `org_clubs`, `org_club_staff`, `org_club_members`, `org_club_schedules`, `org_club_sessions`, `org_club_attendance` | Clubs |
| 11 | `idt_school_enrollments` | Contingent |
| 12 | `idt_student_transfers` | Contingent |
| 13 | `idt_enrollment_leaves` | Contingent |
| 14 | `mkt_author_profiles` | Marketplace |
| 15 | `mkt_listings` | Marketplace |
| 16 | `mkt_submissions` | Marketplace |
| 17 | `mkt_purchases` | Marketplace |
| 18 | `mkt_live_sessions` | Marketplace |
| 19 | `mkt_author_ledger` | Marketplace |
| 20 | `idt_student_profiles` (deprecated-направление денорм-полей) | Identity |
| 21 | `jrn_parent_digest` (функциональный unique) | Analytics |
| 22 | `idt_student_enrollments` `+left_reason` | Contingent |
| 23 | `set_definitions` seed `clubs.*` (5 ключей) | Platform (таблица) / Clubs (семантика значений) |
| 24 | `crs_courses.scope` `+author_marketplace` | Tutoring (таблица) / Marketplace (потребитель значения) |
| 25 | `mod_reports` морф `+mkt_listings` | Moderation |
| 26 | `idt_consents.type` `+marketplace_live_participation` | Identity |

Дельта-кандидаты волны сверх P2 (для полноты; канон объёма P6 —
`99_PROCESS_COVERAGE.md` §4 и спеки 16/17/18): `idt_staff_verifications` →
Contingent; `mod_appeals` → Moderation; координатор-таблицы FSM → владельцы
соответствующих FSM (§4); host-таблицы P4 — `soc_post_meta` → Social;
`msg_channel_meta`/`msg_moderation_records`/`msg_held_messages`/
`msg_bridge_events` → Messenger. Сирот нет.

**Дельты 27–46 (ревизия канона `P0.7`/`P0.8`, `delta-schema-v2.md` §1.4/§1.5) — владельцы**
(дописано `P0.15`, 2026-08-13; реестр вырос с 26 до 46 позиций): №27 `idt_enrollment_orders`,
№28 `idt_education_documents`, №34–36 (условный перевод, `left_reason`, приказы) → **Contingent**;
№29–32 `jrn_academic_debts`/`jrn_academic_debt_attempts`/`jrn_gia_admissions`/`jrn_gia_results`
→ **Journal** (носители аттестации; координация переходов — Contingent, §4); №33
`jrn_absence_episodes`, №37 `jrn_attendance` (крюк эпизода) → **Journal**; №38 кадровые
атрибуты `idt_school_staff` → **Contingent**, реквизиты снапшота ОО-1 → **Government**;
№39 `org_terms`, №40 `org_calendar_days`, №45 `org_school_events`/`org_school_event_participants`
→ **SchoolOrg**; №41 `org_class_groups` (обобщение), №42 `idt_class_subjects` → **SchoolOrg**;
№43 `sch_timetable_entries`, №46 инв. 13/14 + `sch.room_overlap_check_mode` → **Timetable**;
№44 `jrn_class_sessions` → **Journal** (таблицу создаёт волна `BC-2` через порт `Timetable\Contracts\ClassSessionWriter` с реализацией Journal, D235 — владелец и создатель различаются осознанно). Сирот нет: 46/46.


### Уточнение D235: синхронная материализация без цикла

`Timetable\Contracts\ClassSessionWriter` — контракт потребителя расписания; его
реализует `Journal\Infrastructure\Timetable\ClassSessionWriter`, вызывая собственный
write-путь Journal. Binding принадлежит JournalServiceProvider. Зависимость кода остаётся
Journal → Timetable, Timetable не импортирует Journal. Синхронная транзакция и защита
не-planned сессий сохраняются. Это узкое исключение из словесного правила «восходящее
взаимодействие только событием»: разрешён обратный runtime-вызов через собственный
порт, но не обратный импорт. Контракт и DTO не упоминают Eloquent-модели Journal.

Та же граница применяется к P6.2: `Contingent\Contracts\GiaAdmission` и
`Contingent\Contracts\StudentAcademicRecordReader` реализуются Journal-адаптерами
и связываются JournalServiceProvider. Таблицы аттестации `jrn_*` остаются Journal;
Contingent не импортирует Journal ради решения о выпуске или экспорта личного дела.

Дополнение владельцев §1: SchoolOrg — edu_disciplines и idt_class_subjects; Contingent —
org_class_transfers, idt_student_expulsions, idt_enrollment_orders, idt_education_documents;
Clubs — org_club_staff_verifications; AiCore — ai_task_slots, ai_lesson_summaries,
ai_recommendations. Эти явные исключения имеют приоритет над общим org_ префиксом.

## 5.1 Волна-производитель каждого модуля (P0.15, 2026-08-13)

> **Зачем.** Карта отвечала на вопрос «кто владеет таблицей», но не на вопрос «какая волна
> её создаёт». После пересборки волн по bounded context'ам
> (`30_roadmap/01_IMPL_ROADMAP.md` §0-Р2.1) ответ становится однозначным, и обе стороны
> обязаны совпадать: модуль без волны-производителя = capability без исполнителя (класс
> дефекта F-63/F-66), волна без модуля-владельца = таблица без права записи.

| Модуль | Волна-производитель | Фаза плана `2026.08.06-EDUFY-BUILD` |
|:--|:--|:--|
| `Platform` | `BC-0` | P1 |
| `Identity` · `SchoolOrg` | `BC-1` | P2 |
| `Contingent` | `BC-1` (зёрна членства) → `BC-5` (переходы) | P2 → P6 |
| `Timetable` | `BC-2` | P3 |
| `Journal` | `BC-2` (`jrn_class_sessions` + фасад) → `BC-3` (остальное) | P3 → P4 |
| `Files` · `Notifications` | `BC-4` | P5 |
| `Clubs` | `BC-6` | P7 |
| `AiCore` | `BC-7` (batch-контур) → `BC-14` (интерактивные носители) | P8 → P14 |
| `Billing` | `BC-8` | P9 |
| `Messenger` · `Social` · `Moderation` · `Showcase` · `Analytics` | `BC-9` | P10 |
| `ContentStudio` | `BC-10` (`kb_`) → `BC-11` (`cnt_`/`vid_`) | P11 → P12 |
| `Government` | `BC-12` | P13 (B-GOV) |
| `Marketplace` | `BC-13` | P13 (B-MKT) |
| **`Tutoring`** | **волны нет в периметре плана** | — |
| **`Library`** | **волны нет в периметре плана** | — |

**Два модуля реестра §1.1 остаются без волны-производителя, и это заявленная граница, а не
пропуск** (вердикты `P0.15`/F-63, `01_IMPL_ROADMAP.md` §0-Р2.3/§0-Р2.6):

- **`Tutoring`** — домен `tut_*`/`crs_*`/`lsn_*` (кроме `lsn_assignments` → Journal) вне
  MVP: интерактив целиком отнесён приоритетом владельца **D32** в фазу P14, а сама фаза
  trigger-gated (D182). Модуль **скаффолдится пустым** волной `BC-0` и остаётся объявленным
  в реестре — это нужно, чтобы arch-тест «карта == PSR-4 == слои» не краснел непокрытым
  токеном и чтобы будущая волна не заводила модуль мимо карты.
- **`Library`** — домен `lib_*` вне MVP: единственный потребитель (`Tutoring`) вне периметра,
  наполнение корпуса заблокировано гейтом **G3**. Скаффолдится пустым на тех же основаниях.
  Ребро `ContentStudio → Library` (§2 DAG) остаётся **объявленным, но не нагруженным**: ни
  одного вызова через него в периметре плана нет (D142 W10-10).

Пустой модуль в реестре — не мёртвый код: `modules/learning/Tutoring/src/` и `modules/content/Library/src/`
содержат только `Contracts/`-заготовку своего bounded context'а. Удалять их из реестра
запрещено: удаление сняло бы Deptrac-слой, и первый же импорт их внутренностей чужим модулем
прошёл бы ревью незамеченным (сценарий отказа F-55).

## 6. Кандидаты на выделение (Rule of Three — факты, без решения)

По `package-contribution-protocol` — только фиксация фактов потребления,
учреждение пакетов ВНЕ мандата волны (Scope Excluded P5.2):

| # | Кандидат | Потребители-факты | Вердикт-фиксация |
|:-:|:--|:--|:--|
| 1 | Резолвер иерархических настроек (`set_`: платформа→школа→класс→user) | Edufy (1) | N=1 — остаётся Platform-модулем; при появлении второго продукта с иерархией конфигов — proposal в ECOSYSTEM-трек |
| 2 | Паттерн членства close+open + «единственность активного» (partial unique, инв. 75/85/92) | Contingent, Clubs, Government (внутри одного продукта) | **Уточнено `P0.10`/F-57.** В `Platform` уходит ТОЛЬКО бездоменный механизм: транзакционная обёртка «закрыть текущую строку + открыть новую» — без знания о том, что такое членство, кто активен и по какому предикату. **Правило единственности активного остаётся у модуля-владельца** и держится ЕГО partial-unique-индексом (`Contingent` — инв. 75/92 на `is_active`/`status`, `Clubs` — инв. 85 на `status`), потому что предикаты у них разные и общими быть не могут. Пакетом не становится (общий код одного продукта — не cross-ecosystem) |
| 3 | Host-safety-слой над embeddable-чатом (gate до API, holding queue, bridge-inbox) | Edufy (1); потенциально любой Chatom-хост с детской аудиторией | contribution-кандидаты CH-1/CH-2 уже поданы в Chatom (P4.3); остальное — Edufy-специфика |
| 4 | Идемпотентный event-inbox потребителя контрактных событий (`msg_bridge_events`) | Edufy-Messenger (1) | паттерн описан в спеке 17 §5; второй потребитель контракта SocKit→Chatom появится вне Edufy — тогда proposal |

## 7. Спорные границы — альтернативы и критерии выбора

1. **`Contingent` отдельно от `Identity`.** Альтернатива — один модуль
   identity+членства (так авторился DP-01). Выбрано разделение: разные
   скорости изменения (процессы/FSM переходов меняются волнами, учётное ядро
   стабильно) и разные регуляторные плоскости (контингент/отчётность vs ПДн).
   Критерий отката: если на реализации 80% сценариев Contingent сводятся к
   CRUD членств без FSM — слить обратно, Contracts не меняются.
2. **`Moderation` как отдельный модуль, а не часть Messenger/Social.**
   Основание — вердикт спеки 18 §0.2 «один механизм модерации, не два»:
   три потребителя (Social/Messenger/Marketplace) и один провайдер (ModKit).
   Альтернатива (модерация внутри каждой поверхности) отклонена — дублирует
   stage-engine и расщепляет санкционный контур FSM-21.
3. **`Government` — отдельный модуль, не под-контур SchoolOrg/Analytics.**
   Основание — физическая изоляция инв. 80–84 (grep-проверяемая граница
   `gov_`), read-only-роль (инв. 81) и собственный релизный ритм
   (регуляторика). Альтернатива «gov-витрины в Analytics» отклонена:
   Analytics — внутренние read-models школы, у Government иная модель доступа
   и PII-запрет (инв. 82).
4. **`ai_sessions`/`ai_vlm_results` — у AiCore. Спор закрыт `P0.10`/F-54, не
   отложен.** Прежняя редакция оставляла носители у `Tutoring` и держала слияние
   capability-кандидатом с бизнес-триггером. **Единственным обоснованием
   разделения было as-is-наследие**, которого при greenfield-сбросе (D1) не
   существует: в целевой схеме обе таблицы создаются с нуля, и «отдельный
   контур» пришлось бы писать намеренно. Цена разделения платится с первой
   строки кода — два AI-контура, два адаптера Loqum, метеринг ControLLM только
   на пути `ai_tasks`, то есть кредиты и eval репетиторских сессий считаются
   отдельным кодом (сценарий отказа F-54). Действующая форма: владелец —
   `AiCore` (§1, §1.1), `Tutoring` работает через его `Contracts`-фасад,
   отклонение по Loqum снято (§3.2). Триггерная формулировка «слияние — на
   вырост» в `05_CAPABILITY_MAP.md` §15 п. 5 к этому вердикту больше не
   применяется; правка её текста лежит вне `Files` этого item'а — долг класса A
   (реестр адресатов `P0.15`, D186/D193).
5. **`Clubs` отдельно от SchoolOrg.** Секции — first-class (§A т.4) с
   собственной сеткой/занятиями/посещаемостью и внешкольным режимом
   (`school_id NULL`); внутри SchoolOrg они бы навязали школо-центричные
   инварианты. Префикс `org_club*` остаётся историческим (additive-дисциплина
   имён), владелец — Clubs (явная пере-приписка §1).
6. **`Notifications`/`Files` — модули, а не «Platform-свалка».** У обоих свои
   таблицы, инварианты (инв. 54 crisis-floor; investigation hold) и релизный
   ритм; Platform держит только бездоменные механизмы (set_/tenancy/audit/
   события/FSM-адаптер) — защита от деградации shared kernel в ball of mud.
   **Критерий «бездоменности», применённый `P0.10`/F-57:** механизм остаётся в
   Platform, только если его код не знает ни одной доменной сущности и ни одного
   доменного предиката. `TenantContext` и global scope проходят (знают колонку
   `school_id`, но не знают, что такое ученик, членство или секция); «правило
   единственности активного членства» не проходит — оно про членство, и его
   предикат у каждого владельца свой (§6 п. 2).

## 8. Чеклист покрытия (самопроверка)

- Продуктовые модули M1–M13: ✅ — M1 SchoolOrg · M2 Timetable · M3 Journal ·
  M4 Messenger+Moderation · M5 Social · M6 Showcase · M7 Tutoring · M8 AiCore ·
  M9 Analytics · M10 Billing · M11 Library · M12 ContentStudio ·
  M13 Tutoring (video-расширение); сверх M-нумерации покрыты Clubs (§A),
  Government (§C), Marketplace (§K) — новые домены волны.
- DP-01..DP-08: ✅ (все приписаны, §4); DP-09..DP-13: ✅ (§4).
- Сущности `delta-schema-v2.md` №1–26: ✅ — у каждой владелец (§5), сирот нет;
  дельта-кандидаты P3/P4 приписаны там же.
- Ацикличность DAG: ✅ — топологический порядок §2, ни одного ребра вправо.
- Пакеты экосистемы 9/9 с owner-модулем: ✅ — AzGuard, SocKit, Chatom, ModKit,
  AgenTools, Loqum, statecraft, ControLLM, Tariffler (§3.2); **отклонений от
  правила one-owner не осталось ни одного** — последнее (Loqum у Tutoring)
  снято `P0.10`/F-54 вместе со слиянием AI-контуров.
- **Мультитенантность имеет владельца и механизм (`P0.10`/F-52): ✅** —
  `Platform` (§1): `TenantContext` + обязательный global scope + arch-тест
  «каждая модель с `school_id` применяет скоуп»; enforcement-точка инв. 7 —
  реестр `Database_Schema (Edufy).md` §5.
- **Ступени резолюции — данные, лестница одна на портал (`P0.10`/F-49/F-50): ✅** —
  реестр `set_scope_levels` (§3.21 БД-спеки), морф `set_values` открыт по нему,
  kb-резолвер объявлен его подмножеством (`13_KNOWLEDGE_BASE.md` §2);
  уровней-заглушек без носителя не осталось.
- **Машинно-читаемый реестр §1.1 (P0.9/F-55): ✅** — 21 запись, разбирается
  `json.loads`, `module_short` уникальны и матчат `^[a-z][a-z0-9]{1,11}$`, порядок
  топологичен (индекс каждого `depends_on` меньше индекса модуля).
- **`module_short` заморожен на 21 модуль (P0.9, обязательство D204): ✅** — §1
  (колонка) и §1.1 (поле) несут одни и те же значения.
- **Механизм восходящих связей имеет контракт (P0.9/F-48): ✅** —
  `design/contracts/domain-events-v1.md`, носители — `domain_event_outbox`/
  `domain_event_inbox` (§3.20 БД-спеки), инварианты 118–125.
- **Приписка таблиц активных волн — синхронизирована D235**; полнота всего исторического
  каталога не заявляется (`attribution_status: partial`). P1.3 проверяет каждый write
  и миграцию по реестру; новые таблицы дополняют карту до начала исполнения.
