---
tags: [edufy, edufy-core, plan-artifact]
created: 2026-07-08
status: superseded
---

> **Superseded (D1, F-62, 2026-08-07).** Greenfield-сброс: продакшна и as-is-данных нет,
> инвентарь as-is-таблиц не является опорой. Остаётся в архиве как провенанс, в `docs/` не
> переносится (P0.1 плана `2026.08.06-EDUFY-BUILD`).

# 00_INVENTORY — As-is-инвентаризация + freeze-baseline (P0.1)

> Вход [[plans/archive/EDUFY-CORE/plan.md|EDUFY-CORE plan]] P0.1 (архив, superseded by EDUFY-2). Факты — grep по коду
> репо `~/projects/edufy`, не по памяти/дизайн-доку. Freeze-baseline для
> additive-only guard (D6) — репо `~/projects/edufy` @ `origin/main`
> `f81f4281b3e8c069e2a629e1a36dfb6ecd3c798f` (`f81f428` — merge PR #12
> ci/azguard-vendor). Замороженный контракт схемы — vault
> `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` @ `c193064` (docs(edufy): close P8).

## 1. As-is-таблицы, на которые опираются волны W1–W4

Колонки — фактические, из миграций `database/migrations/` на freeze-baseline.

### users (`0001_01_01_000000_create_users_table.php`)
`id uuid PK` · `name str` · `email str unique` · `avatar_url str?` ·
`role str(20) default 'user'` (`App\Enums\User\UserRole`) · `locale str(5) default 'en'` ·
`email_verified_at ts?` · `password str` · `remember_token` · `timestamps` · `softDeletes`.
Дополняется W1: `phone`, `merged_into_id`, `merged_at` (§2 data-model, вне P0 scope).

### org_schools (`2026_06_17_000160_create_org_schools_table.php`)
`id uuid PK` · `ministry_id?→org_ministries` · `region_id?→org_regions` ·
`program_id?→prg_programs` · `name str` · `type str(50)` · `city str(100)?` ·
`address text?` · `inn str(12)? unique` · `contact_email str?` · `contact_phone str(20)?` ·
`plan str(50) default 'pilot'` · `is_active bool default true` · `onboarded_at ts?` ·
`timestamps`. Дополняется W1: `timezone`, `settings jsonb`, `public_slug`.

### org_classes (`2026_06_17_000180_create_org_classes_table.php`)
`id uuid PK` · `school_id→org_schools cascade` · `name str(50)` ·
`grade smallint?` · `year smallint` · `is_active bool default true` ·
`created_at?` (нет `updated_at` — как в as-is). Дополняется W1:
`academic_year_id`, `homeroom_staff_id`, `room_id→org_rooms` (**org_rooms/org_buildings
как таблиц НЕТ в as-is** — это новые сущности W1, не additive-колонки к существующим).

### idt_school_staff (`2026_06_17_000320_create_idt_school_staff_table.php`)
`id uuid PK` · `user_id→users cascade` · `school_id→org_schools cascade` ·
`position str(100)?` · `hired_at date?` · `fired_at date?` · `is_active bool default true` ·
`timestamps` · unique(`user_id`,`school_id`).

### idt_class_subjects (`2026_06_17_000330_create_idt_class_subjects_table.php`)
`id uuid PK` · `class_id→org_classes cascade` · `discipline_id→edu_disciplines cascade` ·
`teacher_id?→users nullOnDelete` (комментарий в коде: `NULL` = предмет ведёт только ИИ) ·
`ai_enabled bool default true` · `created_at?`. Дополняется W1/W2: `hours_per_week`,
`group_id?→org_class_groups` (DP-02 D-5).

### idt_student_enrollments (`2026_06_17_000340_create_idt_student_enrollments_table.php`)
`id uuid PK` · `student_id→users cascade` · `class_id→org_classes cascade` ·
`enrolled_at date` · `left_at date?` · `is_active bool default true` · `created_at?` ·
unique(`student_id`,`class_id`). Дополняется W1: `school_id?` (денормализация, DP-01 D-B).

### idt_parent_links (`2026_06_17_000350_create_idt_parent_links_table.php`)
`id uuid PK` · `parent_id→users cascade` · `student_id→users cascade` ·
`relation str(50) default 'parent'` · `consent_given bool default false` (денорм.-кеш,
источник истины — `idt_consents`) · `consent_at ts?` · `consent_ip ip?` ·
`is_primary bool default true` · `timestamps` · unique(`parent_id`,`student_id`).

### idt_consents (`2026_06_17_000360_create_idt_consents_table.php`)
`id uuid PK` · `parent_id→users cascade` · `student_id→users cascade` ·
`type str(50)` · `policy_version str(20)` · `granted bool` ·
`granted_at ts(6) useCurrent` · `revoked_at ts(6)?` · `ip ip?` · `user_agent text?` ·
`evidence_hash str(64)?` · `seq bigint GENERATED ALWAYS AS IDENTITY` (монотонный
тайбрейкер, отдельный `ALTER` после create) · index(`student_id`,`type`,`granted_at`,`seq`).
**Append-only по конструкции**: отзыв = новая строка (`granted=false`), не UPDATE —
эталон паттерна для будущих append-only таблиц волн (`jrn_marks`, `bil_credit_entries`).
Дополняется W1: `school_id?→org_schools` (DP-01 D-A).

### lsn_assignments (`2026_06_17_000480_create_lsn_assignments_table.php`)
`id uuid PK` · `source str(30)` · `created_by?→users nullOnDelete` ·
`class_id?→org_classes nullOnDelete` · `student_id?→users nullOnDelete` ·
`discipline_id→edu_disciplines cascade` · `material_id?→edu_materials` ·
`textbook_page_id?→lib_pages` · `course_step_id?→crs_steps` · `title str?` ·
`description text` · `topics jsonb?` · `due_at ts?` · `created_at?`. Дополняется W2:
`class_session_id?→jrn_class_sessions`, `due_visible_to_parent bool default true`.

### parent_dashboards (`2026_06_17_000540_create_parent_dashboards_table.php`)
`id uuid PK` · `parent_id→users cascade` · `student_id→users cascade` ·
`dashboard_type str(20)` · `last_lesson_at ts?` · `next_lesson_at ts?` ·
`active_goals_count smallint default 0` · `completed_goals_count smallint default 0` ·
`current_course_id?→crs_courses` · `weak_topics jsonb?` ·
`avg_progress_percent smallint?` · `last_summary text?` · `updated_at?`.
Read-model, вне scope W1–W4 (не трогается CORE).

### audit_log (`2026_06_17_000550_create_audit_log_table.php`)
`id bigint PK` (**не uuid** — единственное исключение из uuid-конвенции as-is) ·
`actor_id?→users nullOnDelete` (`NULL` = системное действие) · `action str(100)` ·
`object_type str(50)?` · `object_id uuid?` · `payload jsonb?` · `ip ip?` ·
`created_at useCurrent` · index(`object_type`,`object_id`). Append-only (ФЗ-152,
retention ≥3 года переживает erasure) — целевая таблица для аудита W1–W4 действий,
не изменяется CORE, только пишется в неё.

## 2. Расхождения дизайн-док ↔ факт кода (для фаз P1–P4, не блокирует P0)

- **`notifications`** (Laravel morphs) значится в `02_DATA_MODEL.md §1/§2` как as-is
  (доп. колонка `delivered_in_digest` в W4), но миграция таблицы **отсутствует** в
  репо — `User` использует трейт `Notifiable`, однако `php artisan notifications:table`
  не публиковался. Вывод для P4 (W4 `ntf_`): создание таблицы `notifications` —
  часть W4 scope (`create_*`, additive), не ALTER существующей; сама доп.-колонка
  `delivered_in_digest` идёт в той же новой миграции, а не отдельным ALTER.
- **`org_rooms`/`org_buildings`** — таблиц нет в as-is (ожидаемо: `02_DATA_MODEL §2`
  ссылается на `org_classes.room_id→org_rooms` как на цель для НОВОЙ таблицы W1,
  не как на additive-колонку к существующей org_-таблице — согласовано, не
  расхождение).
- **`jrn_grade_scales`** упомянут в `plan.md` Scope Included P0.1 как as-is-опора,
  но таблицы нет в репо — это новая таблица домена `jrn_` (W3), не as-is.

## 3. Конвенция именования миграций плана

Все новые миграции волн W1–W4 маркируются в имени файла подстрокой
`_edufy_core_` сразу после timestamp-префикса (пример:
`2026_07_08_120000_edufy_core_create_set_definitions_table.php`) — трассировка
происхождения миграции к плану без доп. метаданных; guard-скрипт эту метку не
требует (работает по diff от baseline), маркер — для человеческого grep/git log.

## 4. Freeze-baseline

| Артефакт | Baseline |
|:--|:--|
| Репо `~/projects/edufy` | `origin/main` @ `f81f4281b3e8c069e2a629e1a36dfb6ecd3c798f` (`f81f428`) |
| Feature-ветка плана | `feat/edufy-core` (создана от локального `chore/bootstrap-base`, 1 коммит впереди `origin/main` — `068e6ca` docs-sync, не тронут) |
| Замороженный контракт схемы (vault) | `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/02_DATA_MODEL.md` @ `c193064` |
| Guard | `~/projects/edufy/scripts/check-additive-migrations.sh`, default `--baseline origin/main` (CI), проверяет НОВЫЕ файлы `database/migrations/*.php` на `dropColumn`/`renameColumn`/`->change()`/`dropForeign`/`ALTER...TYPE` внутри `Schema::table(...)` (не `Schema::create(...)`); исключение — комментарий-маркер `// additive-exempt: <причина>` строкой выше |

## 5. Известное состояние рабочего дерева репо (не трогать)

На момент P0.1 в рабочем дереве `~/projects/edufy` присутствуют **не относящиеся
к плану** незакоммиченные правки (~38 файлов `docs/`, `.claude/`, `.mcp.json`,
`.serena/`) — похоже на синк vault-доков сторонним процессом (watcher). P0.1 их
не трогает и не коммитит; feature-ветка `feat/edufy-core` создана поверх них без
модификации.
