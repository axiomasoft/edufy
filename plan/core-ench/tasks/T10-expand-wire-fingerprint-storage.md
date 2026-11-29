---
id: T10
slug: expand-wire-fingerprint-storage
wave: 3
kind: source
depends_on: [T08]
specs: [S00, S02]
audits: [WIRE, NEW]
evidence: plan/core-ench/evidence/T10.json
log_dir: storage/hybrid/modernization/T10
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T10: Expand-миграции `wire_commands`/`admissions` и `Government` `actor_hash` под версионный JCS (`varchar(96)`)

## 1. Цель и наблюдаемый дефект

На базовом коммите `6503d7ba675645364dd5475f927e4c42a0a94125` переход к версионной канонизации RFC 8785 (`jcs-sha256-v1:<64-hex>`, длина 78 символов) заблокирован ограничениями схемы БД во всех 9 owner-сервисах, принимающих wire-команды (см. `plan/core-ench/inventory/hash-stores.json`):

1. **Усечение и отказ по типу `char(64)` / `varchar(64)`:** в 13 таблицах 9 модулей колонка `input_hash` объявлена как `char(64)` или `varchar(64)`:
   - `ai`: `ai_wire_commands.input_hash` (`modules/ai/AiCore/database/migrations/2026_10_27_235000_create_ai_wire_commands.php:18`), `ai_run_request_admissions.input_hash` (`modules/ai/AiCore/database/migrations/2026_10_28_000000_create_ai_run_request_admissions.php:18`)
   - `commerce`: `bil_wire_commands.input_hash` (`modules/commerce/Billing/database/migrations/2026_10_16_190000_create_bil_wire_commands.php:19`)
   - `files`: `att_wire_commands.input_hash` (`modules/files/Files/database/migrations/2026_10_17_003000_create_att_wire_commands.php:19`)
   - `government`: `gov_vetting_approval_intents.input_hash` (хранит производный `ReviewerPreparation::actorHash()`, `modules/government/Government/src/Application/Vetting/ReviewerPreparation.php:57,77` и миграция `2026_10_17_020000_create_vetting_approval_intents.php:26`) и `gov_vetting_commands.input_hash` (`L38`)
   - `identity`: `idt_wire_commands.input_hash` (`modules/identity/Identity/database/migrations/2026_10_22_100000_create_idt_wire_commands.php:18`)
   - `moderation`: `mod_wire_commands.input_hash` (`modules/moderation/Moderation/database/migrations/2026_10_17_010000_create_mod_wire_commands.php:20`), `mod_wire_admissions.input_hash` (`L31`), `mod_held_review_admissions.input_hash` (`2026_11_07_100100_create_mod_held_review_decisions.php:21`), `mod_held_review_decisions.input_hash` (`L59`)
   - `notifications`: `ntf_wire_commands.input_hash` (`modules/notifications/Notifications/database/migrations/2026_10_16_210000_create_ntf_wire_commands.php:19`), `notification_external_intents.input_hash` (`2026_10_11_180000_create_notification_external_intents.php:31`)
   - `platform`: `platform_wire_commands.input_hash` (`modules/platform/Platform/database/migrations/2026_10_16_210000_create_platform_wire_commands.php:19`), `lifecycle_acknowledgements.input_hash` (`2026_10_11_160000_lifecycle_coordination.php:52`), `lifecycle_operations.input_hash` (`L65`)
   - `school`: `org_wire_commands.input_hash` (`modules/school/SchoolOrg/database/migrations/2026_10_17_020000_create_org_wire_commands.php:18`)
2. **Жёсткие композитные `CHECK`-ограничения на `^[0-9a-f]{64}$`:** в 7 таблицах (`ai_wire_commands`, `att_wire_commands`, `gov_vetting_approval_intents`, `gov_vetting_commands`, `idt_wire_commands`, `mod_wire_commands`, `org_wire_commands`) regex `input_hash ~ '^[0-9a-f]{64}$'` зашит внутрь **композитных** CHECK-ограничений (`*_terminal`, `gov_vetting_intent_shape`) вместе с инвариантами `retain_until`, `http_status`, `response_body`, `prepare_input_hash` и `state`. Попытка записать `jcs-sha256-v1:<64-hex>` немедленно упадёт с `SQLSTATE 22001` или `23514`, а наивное удаление CHECK по `LIKE '%input_hash%'` без восстановления остальных условий сломает custody-ограничения таблиц!

**Цель задачи (Expand-фаза D04):** выполнить безопасные forward-only Expand-миграции во всех 9 owner-модулях (`varchar(96)` + CHECK `^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$` через `NOT VALID` → `VALIDATE CONSTRAINT`, с сохранением 100% остальных условий композитных CHECK-ограничений и без модификации независимых доменных хешей) и подтвердить их тестом `tools/tests/wire-fingerprint-schema.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T08` завершён (`plan/core-ench/evidence/T08.json` имеет `status: "done"`).

### Обязательное чтение перед правками
- `plan/core-ench/decisions.md`: `D04` (двухэтапный переход `T10` Expand → `T19` Dual-Read + JCS Writer).
- `plan/core-ench/specs/S00-execution-contract.md`: §1–§3, §5.
- `plan/core-ench/specs/S02-versioned-jcs.md`: §1–§3 и §5 (точные требования к `T10`, список запрещённых к изменению колонок, DDL-паттерн `NOT VALID` + `VALIDATE CONSTRAINT`).
- Из `read_scope`:
  - `plan/core-ench/inventory/hash-stores.json`
- Референсные исходные миграции (только чтение, чтобы точно воспроизвести все несвязанные предикаты композитных CHECK-ограничений и вызовы `OwnerAdmission`/`NotificationsAdmission`):
  - `modules/ai/AiCore/database/migrations/2026_10_27_235000_create_ai_wire_commands.php`
  - `modules/ai/AiCore/database/migrations/2026_10_28_000000_create_ai_run_request_admissions.php`
  - `modules/commerce/Billing/database/migrations/2026_10_16_190000_create_bil_wire_commands.php`
  - `modules/files/Files/database/migrations/2026_10_17_003000_create_att_wire_commands.php`
  - `modules/government/Government/database/migrations/2026_10_17_020000_create_vetting_approval_intents.php`
  - `modules/identity/Identity/database/migrations/2026_10_22_100000_create_idt_wire_commands.php`
  - `modules/moderation/Moderation/database/migrations/2026_10_17_010000_create_mod_wire_commands.php`
  - `modules/moderation/Moderation/database/migrations/2026_11_07_100100_create_mod_held_review_decisions.php`
  - `modules/notifications/Notifications/database/migrations/2026_10_16_210000_create_ntf_wire_commands.php`
  - `modules/notifications/Notifications/database/migrations/2026_10_11_180000_create_notification_external_intents.php`
  - `modules/platform/Platform/database/migrations/2026_10_16_210000_create_platform_wire_commands.php`
  - `modules/platform/Platform/database/migrations/2026_10_11_160000_lifecycle_coordination.php`
  - `modules/school/SchoolOrg/database/migrations/2026_10_17_020000_create_org_wire_commands.php`

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T10`):

### Разрешено изменять (`modify`)
- *(пустой список — ни один существующий файл не изменяется)*

### Разрешено создавать (`create`)
- `modules/ai/AiCore/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `modules/commerce/Billing/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `modules/files/Files/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `modules/government/Government/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `modules/identity/Identity/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `modules/moderation/Moderation/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `modules/notifications/Notifications/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `modules/platform/Platform/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `modules/school/SchoolOrg/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php`
- `tools/tests/wire-fingerprint-schema.php`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T10.json`

### Область чтения (`read_scope`)
- `plan/core-ench/inventory/hash-stores.json`

### Не трогать / Out-of-Scope
- Любые уже применённые исторические миграции создания таблиц wire-команд и admissions из §2 (`2026_10_11` – `2026_11_07`) — запрещено редактировать задним числом!
- Любой PHP-код в `packages/wire/` и модулях (`WireKernel`, `InputFingerprint`, `JsonCanonicalizer`, `ReviewerPreparation` — это задача `T19`).
- Независимые доменные хеши (категорически запрещено менять тип или CHECK):
  - `bil_reservations.request_hash`
  - `ai_tasks.request_hash`
  - `att_prepared_attachments.prepare_input_hash` и `gov_vetting_approval_intents.prepare_input_hash`
  - `mod_held_review_decisions.content_hash`
  - `kb_material_originals` / `kb_material_processing_attempts` / `kb_material_rights_revisions` (у `ContentStudio` нет wire-командной таблицы в `T10`).
- Любые файлы из `plan/core-ench/inventory/generated-files.json` и `architecture/manifests/data-ownership.json` (запрещено запускать `workspace manifest --write` в `T10` — это барьер `T17`).

## 4. Пошаговая инструкция реализации

### Общие правила для всех 9 Expand-миграций
1. Единое допустимое регулярное выражение для расширенного формата отпечатка:
   ```sql
   ^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$
   ```
   (для nullable колонки `lifecycle_acknowledgements.input_hash`: `input_hash IS NULL OR input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$'`).
2. При изменении типа колонки **обязательно** использовать `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`, чтобы снять возможные хвостовые пробелы от `char(64)`. В PostgreSQL 16 триггеры `BEFORE UPDATE OR DELETE` (custody triggers) **не срабатывают** на DDL `ALTER TABLE ... ALTER COLUMN TYPE`, поэтому существующие неизменяемые custody-строки сохраняются полностью нетронутыми.
3. Все новые/пересозданные CHECK-ограничения добавлять строго двухшагово:
   `ADD CONSTRAINT <name> CHECK (...) NOT VALID` → `VALIDATE CONSTRAINT <name>`.
4. **Критично по композитным CHECK:** в таблицах с композитными ограничениями (`ai_wire_commands_terminal`, `att_wire_commands_terminal`, `gov_vetting_intent_shape`, `gov_vetting_command_terminal`, `idt_wire_commands_terminal`, `mod_wire_commands_terminal`, `org_wire_commands_terminal`) нужно **точно сохранить ВСЕ остальные предикаты** (интервал `retain_until`, `http_status BETWEEN 200 AND 499`, `jsonb_typeof(response_body) = 'object'`, `prepare_input_hash ~ '^[0-9a-f]{64}$'`, `state IN (...)`, `expires_at` и прочие), заменив **ТОЛЬКО** условие на `input_hash`!
5. Метод `down(): void` во всех 9 миграциях **обязан быть безопасным no-op** (или вызывать `OwnerAdmission`/`NotificationsAdmission` без деструктивного сужения колонки до `char(64)` — запрещено обрезать или удалять существующие `jcs-sha256-v1:` записи!).
6. Соблюдать gate-вызовы миграций тех модулей, где они обязательны:
   - `Billing`: `OwnerAdmission::require('commerce.migrations.execute');`
   - `Notifications`: `NotificationsAdmission::require('notifications.migrations.execute');`
   - `Platform`: `OwnerAdmission::require('platform.migrations.execute');`
   - Проверить также `AiCore`: в `2026_10_27_235000_create_ai_wire_commands.php` и `2026_10_28_000000_create_ai_run_request_admissions.php` вызова `OwnerAdmission` нет (в тестах `AiCore` миграции могут запускаться без `ai.migrations.execute` — проверьте на `db-clean-install` и `suite ai AiCore`).

### Точная спецификация каждой из 9 миграций

| # | Файл миграции | Таблицы и точные действия |
|---|---|---|
| 1 | `modules/ai/AiCore/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | 1) `ai_wire_commands`: `DROP CONSTRAINT IF EXISTS ai_wire_commands_terminal`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; `ADD CONSTRAINT ai_wire_commands_terminal CHECK (jsonb_typeof(response_body) = 'object' AND http_status BETWEEN 200 AND 499 AND input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$' AND retain_until >= created_at + interval '30 days') NOT VALID`; `VALIDATE CONSTRAINT ai_wire_commands_terminal`.<br>2) `ai_run_request_admissions`: `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; `ADD CONSTRAINT ai_run_request_admissions_input_hash_format_check CHECK (input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$') NOT VALID`; `VALIDATE CONSTRAINT`. |
| 2 | `modules/commerce/Billing/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | Вызвать `OwnerAdmission::require('commerce.migrations.execute')`.<br>`bil_wire_commands`: сохранить `bil_wire_commands_body`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; добавить и провалидировать `bil_wire_commands_input_hash_format_check`. Не трогать `bil_reservations.request_hash`! |
| 3 | `modules/files/Files/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | `att_wire_commands`: `DROP CONSTRAINT IF EXISTS att_wire_commands_terminal`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; восстановить `att_wire_commands_terminal` с `jsonb_typeof(response_body) = 'object' AND http_status BETWEEN 200 AND 499 AND input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$' AND retain_until >= created_at + interval '30 days'` (`NOT VALID` → `VALIDATE`). Не трогать `att_prepared_attachments`! |
| 4 | `modules/government/Government/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | 1) `gov_vetting_approval_intents` (здесь хранится `actorHash` в колонке `input_hash`!): `DROP CONSTRAINT IF EXISTS gov_vetting_intent_shape`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; восстановить `gov_vetting_intent_shape` со ВСЕМИ предикатами из `2026_10_17_020000_create_vetting_approval_intents.php:48-53`, изменив ТОЛЬКО `input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$'` и **сохранив** `prepare_input_hash ~ '^[0-9a-f]{64}$'` нетронутым (`NOT VALID` → `VALIDATE`).<br>2) `gov_vetting_commands`: `DROP CONSTRAINT IF EXISTS gov_vetting_command_terminal`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; восстановить `gov_vetting_command_terminal` с `interval '30 days'` и расширенным regex (`NOT VALID` → `VALIDATE`). |
| 5 | `modules/identity/Identity/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | `idt_wire_commands`: `DROP CONSTRAINT IF EXISTS idt_wire_commands_terminal`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; восстановить `idt_wire_commands_terminal` с `interval '7 days'` и расширенным regex (`NOT VALID` → `VALIDATE`). |
| 6 | `modules/moderation/Moderation/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | 1) `mod_wire_commands`: `DROP CONSTRAINT IF EXISTS mod_wire_commands_terminal`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; восстановить `mod_wire_commands_terminal` с `interval '7 days'` и расширенным regex (`NOT VALID` → `VALIDATE`).<br>2) `mod_wire_admissions`: `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; добавить `mod_wire_admissions_input_hash_format_check` (`NOT VALID` → `VALIDATE`).<br>3) `mod_held_review_admissions`: `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; добавить `mod_held_review_admissions_input_hash_format_check` (сохранив `mod_held_review_admissions_status_chk`).<br>4) `mod_held_review_decisions`: `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; добавить `mod_held_review_decisions_input_hash_format_check` (сохранив `mod_held_review_decisions_domain_chk` и **НЕ трогая `content_hash`**!). |
| 7 | `modules/notifications/Notifications/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | Вызвать `NotificationsAdmission::require('notifications.migrations.execute')`.<br>1) `ntf_wire_commands`: сохранить `ntf_wire_commands_body`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; добавить `ntf_wire_commands_input_hash_format_check` (`NOT VALID` → `VALIDATE`).<br>2) `notification_external_intents`: `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; добавить `notification_external_intents_input_hash_format_check` (`NOT VALID` → `VALIDATE`). |
| 8 | `modules/platform/Platform/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | Вызвать `OwnerAdmission::require('platform.migrations.execute')`.<br>1) `platform_wire_commands`: сохранить `platform_wire_commands_body`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; добавить `platform_wire_commands_input_hash_format_check` (`NOT VALID` → `VALIDATE`).<br>2) `lifecycle_acknowledgements`: `ALTER COLUMN input_hash TYPE varchar(96) USING CASE WHEN input_hash IS NULL THEN NULL ELSE btrim(input_hash) END`; добавить `lifecycle_acknowledgements_input_hash_format_check` с `input_hash IS NULL OR input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$'` (`NOT VALID` → `VALIDATE`).<br>3) `lifecycle_operations`: `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; добавить `lifecycle_operations_input_hash_format_check` (`NOT VALID` → `VALIDATE`). |
| 9 | `modules/school/SchoolOrg/database/migrations/2026_11_30_000300_expand_wire_fingerprints.php` | `org_wire_commands`: `DROP CONSTRAINT IF EXISTS org_wire_commands_terminal`; `ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)`; восстановить `org_wire_commands_terminal` с `interval '7 days'` и расширенным regex (`NOT VALID` → `VALIDATE`). |

### Шаг 2. Создать `tools/tests/wire-fingerprint-schema.php`
Написать автономный PHP-тест (работающий поверх live PostgreSQL с применёнными миграциями всех 9 сервисов), проверяющий:
1. **Интроспекция `information_schema.columns`:** для каждой из 16 целевых колонок (`ai.ai_wire_commands.input_hash`, `ai.ai_run_request_admissions.input_hash`, `commerce.bil_wire_commands.input_hash`, `files.att_wire_commands.input_hash`, `government.gov_vetting_approval_intents.input_hash`, `government.gov_vetting_commands.input_hash`, `identity.idt_wire_commands.input_hash`, `moderation.mod_wire_commands.input_hash`, `moderation.mod_wire_admissions.input_hash`, `moderation.mod_held_review_admissions.input_hash`, `moderation.mod_held_review_decisions.input_hash`, `notifications.ntf_wire_commands.input_hash`, `notifications.notification_external_intents.input_hash`, `platform.platform_wire_commands.input_hash`, `platform.lifecycle_acknowledgements.input_hash`, `platform.lifecycle_operations.input_hash`, `school.org_wire_commands.input_hash` — всего 17 пар `schema.table.input_hash`):
   - `data_type === 'character varying'` и `character_maximum_length === 96`.
2. **Интроспекция `pg_constraint`:**
   - На каждой целевой таблице существует **провалидированный** (`convalidated = true`) CHECK, допускающий `jcs-sha256-v1:[0-9a-f]{64}`.
   - Все композитные CHECK-ограничения сохранили исходные предикаты (`retain_until`, `http_status`, `response_body`, `prepare_input_hash`, `state`, `status`, `domain_chk`).
3. **Неприкосновенность не-wire колонок:**
   - `commerce.bil_reservations.request_hash`, `ai.ai_tasks.request_hash`, `files.att_prepared_attachments.prepare_input_hash`, `government.gov_vetting_approval_intents.prepare_input_hash`, `moderation.mod_held_review_decisions.content_hash` сохранили прежнюю длину `64` (не расширены до `96`).
4. **Live INSERT-тесты (в откатываемых транзакциях `BEGIN ... ROLLBACK`):**
   - Вставка legacy 64-hex (`str_repeat('a', 64)`) проходит успешно;
   - Вставка версионного `jcs-sha256-v1:` + 64-hex (длина 78) проходит успешно;
   - Вставка невалидной строки (`'invalid-hash'`, `'jcs-sha256-v2:' . str_repeat('a', 64)`, верхний регистр `'A'`) отклоняется с SQLSTATE `23514` (`check_violation`);
   - Попытка нарушить сохранившийся предикат композитного CHECK (например `retain_until = created_at` в `ai_wire_commands` или `gov_vetting_commands`, либо невалидный `prepare_input_hash` в `gov_vetting_approval_intents`) по-прежнему отклоняется с SQLSTATE `23514`.

### Шаг 3. Зафиксировать `canonical_metadata_deltas` для `T17`
В `plan/core-ench/evidence/T10.json` записать `canonical_metadata_deltas`:
- `target_barrier: "T17"`, `kind: "migrations_added"`, `reason: "Added 9 expand migrations 2026_11_30_000300_expand_wire_fingerprints.php across ai, commerce, files, government, identity, moderation, notifications, platform, school"`, `commands: ["php tools/bin/workspace manifest --write", "php tools/bin/workspace check"]`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без изменений:**
  - Все существующие тесты wire-команд во всех 9 сервисах продолжают записывать и читать 64-hex отпечатки без единой поломки, поскольку расширенный `CHECK` принимает оба формата (`legacy 64-hex` и `jcs-sha256-v1:<64-hex>`).
  - Все custody-триггеры (`BEFORE UPDATE OR DELETE`) и все не-hash предикаты CHECK-ограничений остаются неизменными.
- **Намеренно обновляется:**
  - Ни один существующий тест не изменяется (`modify: []`).

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T10

php tools/tests/wire-fingerprint-schema.php \
  2>&1 | tee storage/hybrid/modernization/T10/wire-fingerprint-schema.log

bash tools/tests/db-clean-install.sh \
  2>&1 | tee storage/hybrid/modernization/T10/db-clean-install.log

php tools/bin/plan-check --verify-diff T10 \
  2>&1 | tee storage/hybrid/modernization/T10/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T10 \
  2>&1 | tee storage/hybrid/modernization/T10/plan-check-evidence.log
```

**Ожидаемые результаты:**
- `wire-fingerprint-schema.log`: `exit 0`; все 17 колонок имеют `varchar(96)` и провалидированный CHECK, 5 не-wire хешей не затронуты, live INSERT проверяет legacy/v1/invalid/composite CHECK.
- `db-clean-install.log`: `exit 0` (все 9 новых миграций применяются на чистой БД под реальными `*_migrator` ролями и проходят `db verify`).
- `plan-check --verify-diff T10` и `--verify-evidence T10`: `exit 0`.

## 7. Совместимость и безопасный откат

- **Zero-downtime Expand-совместимость:**
  - Старый код (`WireKernel` до `T19`) продолжает писать 64-hex без каких-либо сбоев; `USING btrim(input_hash)` очищает хвостовые пробелы `char(64)`.
  - `ADD CONSTRAINT ... NOT VALID` + `VALIDATE CONSTRAINT` минимизирует время удержания `ACCESS EXCLUSIVE` блокировки.
- **Безопасный откат:**
  - `down()` намеренно **не сжимает** колонку обратно в `char(64)` и не удаляет данные: если после выкладки `T19` в таблице уже появятся записи `jcs-sha256-v1:...`, откат кода `T19` оставляет схему БД в безопасном расширенном состоянии без потери custody-записей.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T10.json`:

- [ ] Все 9 файлов миграций созданы с точным именем `2026_11_30_000300_expand_wire_fingerprints.php`; ни одна историческая миграция не изменена.
- [ ] Все 7 композитных CHECK-ограничений (`ai_wire_commands_terminal`, `att_wire_commands_terminal`, `gov_vetting_intent_shape`, `gov_vetting_command_terminal`, `idt_wire_commands_terminal`, `mod_wire_commands_terminal`, `org_wire_commands_terminal`) сохранили 100% своих исходных не-hash условий (`retain_until`, `http_status`, `response_body`, `prepare_input_hash`, `state`, `expires_at`), что доказано негативным тестом в `wire-fingerprint-schema.php`.
- [ ] `gov_vetting_approval_intents.input_hash` (хранилище `actorHash`) расширена до `varchar(96)`, тогда как `gov_vetting_approval_intents.prepare_input_hash` осталась `char(64)` с `^[0-9a-f]{64}$`.
- [ ] Независимые хеши (`bil_reservations.request_hash`, `ai_tasks.request_hash`, `att_prepared_attachments.prepare_input_hash`, `mod_held_review_decisions.content_hash`) не изменены.
- [ ] Все новые/пересозданные CHECK-ограничения добавлены через `NOT VALID` + `VALIDATE CONSTRAINT` (`convalidated = true`), а `ALTER COLUMN TYPE` использует `USING btrim(input_hash)`.
- [ ] В `Billing`, `Notifications` и `Platform` вызваны обязательные admission guards (`OwnerAdmission::require` / `NotificationsAdmission::require`).
- [ ] `down()` не обрезает и не разрушает существующие записи `jcs-sha256-v1:...`.
- [ ] `plan-check --verify-diff T10` подтверждает `modify = []` и строго 10 созданных файлов + `plan/core-ench/evidence/T10.json`.
