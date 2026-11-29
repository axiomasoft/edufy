# Фаза 3 — Апгрейд `Vaulter` (все 5 репозиториев), живой CAS, профили Drive/Documents, Wire-контракты и сателлиты (`apps/files`)

**Цель фазы:**
1. Выполнить чистые, продукто-независимые upstream-исправления во **всех 5 репозиториях `vaulter*`** (`vaulter`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`, `vaulter-ai`): транзакционный `Vaulter\Drive\Contracts\Security\NodeDeletionGuard` + `Vaulter\Drive\Data\Security\NodeDeletionCheck` (`ancestorNodeIds` под блокировкой) в `vaulter-drive`, исправление всех **8 файлов** в `vaulter-collaboration` (включая `CollaborationSchema.php`), снятие int-only обхода в `vaulter-editor-pro`, исправление всех **8 единиц/файлов** в `vaulter-sheets` (включая queued readers `RunWorkbookCommand.php:60-63` и `RunWorkbookExchange.php:78-81` без `'0'`/`0` sentinels), соблюдение `packman.schema.auto_load_migrations = false` в `vaulter-ai` и обновление всех 5 пинов в `architecture/manifests/private-packages.json` (`P3.1`).
2. Развернуть минимальные managed schema sets `vaulter-core` + `vaulter-media` в схеме `files` **до** первой живой CAS-записи (активный базовый профиль `webhooks = false`: **31** активная базовая `v_*` таблица, +2 опциональные таблицы Webhooks = 33 известных базовых таблиц), развести конфиги `config/vaulter.php` и `config/vaulter-media.php`, реализовать `EdufyVaulterTenantResolver` с `toVaulterHostUuid()` (строгий 36-символьный UUID + `edufy_platform_tenant_uuid` для `platform`), перевести `AcceptBytes`, `ServeReceipt`, `DownloadBytesController` и `SubjectFileTombstone` на `Files\Contracts\FileBytes` + CAS + `ext-sodium` DEK + `ClamAvContentScanner` (min `1.5.5`) с сохранением `files.commit_binding_v1` (K2) и явным backfill исторических строк (`P3.2`).
3. Установить managed schema sets `vaulter-drive` + `vaulter-documents` (25 таблиц, итого **31 активная базовая `v_*` таблица** + `att_legal_holds` + `att_document_stream_grants`), согласовать DDL `att_legal_holds` 1:1 с эталоном (`id`, `tenant_id`, `drive_id`, `target_kind IN ('drive','subtree','node','file','revision')`, `target_id`, `operation_id`, `reason`, `status`, `document_category`, `reporting_year`, `statutory_floor_until`, `hold_until`, `applied_by`, `created_at`, `updated_at`, без `ON DELETE RESTRICT` FK, мешающего purge после release; очистка просроченных `att_document_stream_grants` до удаления ревизии), зарегистрировать 3 реальных `ProfileProvider`/`Profile` (`billing_legal_docs`, `crm_school_vault`, `school_materials`), потабличный `TenantSqlCarrierPolicies` (без wildcards), симметричный порядок блокировок `apply_legal_hold` ↔ `trash_node`/`purge_node`/`delete_drive`/`purge_drive_finish`/`delete_file_revision` и доставку зашифрованных blob-ов через короткоживущий авторизованный Files stream grant (`P3.3`).
4. Опубликовать `ContractCatalog`-валидные межсервисные wire-операции — все **7** операций Document Vault (`files.documents.{uploads.init,store_immutable,issue_read_grant,apply_legal_hold,verify_integrity}`, `files.drive.nodes.list`, `files.crm_vault.ensure_folder`) плюс **`files.commerce_assets.issue_read_grant`** (итого **8** операций, синхронно с `files_documents_operations_catalog.json` и `files-service.target.json`, без фантомных `vaulter_ai.*`!) — с выделенной Vaulter-операцией `files.documents.uploads.init` (`v_upload_sessions`, до 500 MiB, вместо legacy `files.uploads.create` с 32 MiB!), закрытой схемой `store_immutable` (без `byte_size`/`upload_key`; закрытый ответ `data.result` без `hold_until`/`replayed`, повтор через Wire-заголовок `Edufy-Idempotent-Replay: true`), немедленной pre-TX проверкой `IdempotencyRegistry::find()` до `v_upload_sessions.expires_at` (просроченный `staged_upload_id` на первом выполнении → строго неретраибельный `ErrorCode::Invalid` / HTTP `422` с `details: [{"pointer": "/payload/staged_upload_id", "reason": "files.staged_upload_expired"}]`, НИКОГДА HTTP `410`!), единым ключом ответа **`stream_url`**, серверным расчётом сроков хранения по ст. 29 402-ФЗ (`invoice|act|upd|credit_note|correction` → `accounting_primary`, исключительная полночь `(reportingYear + minYears + 1)-01-01T00:00:00Z`), разделением staging/scan и короткой транзакции `PostgresIdempotencyRegistry::runCommand()`, и проверкой точного wire JSON-контракта через fixture-клиент (реальный тест на DTO `Billium` перенесён в `P5.2`, где установлен `Billium`) (`P3.4`).
5. Подключить все 4 сателлита (`vaulter-editor-pro`, `vaulter-sheets`, `vaulter-collaboration`, `vaulter-ai` — 43 таблицы в схеме `files`, итого **74 активные `v_*` таблицы** + хостовая зашифрованная таблица делегаций `files.v_ai_run_delegations` при `VAULTER_AI_DB_CONNECTION === VAULTER_DB_CONNECTION`), **4 рантайма** на Node `>=26.13.1` + `libatomic1` (3 сайдкара `@vaulter/collaboration-hub`, `@vaulter/sheets-runtime` порт `3100`, **`@vaulter/sheets-realtime`** внутренний порт `3101` / публичный браузерный WSS URL `SHEETS_REALTIME_PUBLIC_URL`, `univer-sheets`, плюс CLI **`@vaulter/editor-pro-docx`** встроенный ВНУТРЬ образа exchange-воркера `files`), очереди `["files","sheets-exchange","vaulter-exchange","office-agent"]`, единые feature keys (`vaulter.ai.documents`, `vaulter.ai.sheets`, `vaulter.collab.realtime`, `vaulter.editor_pro.review`, `vaulter.sheets.realtime`), `files` в потребителях `controllm-contracts`, реальные consumer port-интерфейсы `Files\Application\Ports\{Ai\AiRunClientPort,Identity\RunDelegationPort}` (`ports: []` для moduleless BFF), мосты `EdufyControLlmPort` (`emitServiceContext = false` по умолчанию в `P3.5` → `true` в `P6.3`; `OfficeRunDispatcher::dispatch()` с реальным `mintForHttpDispatch()` через `kind: query` `identity.principals.delegate_async_run` [0 plaintext в `idt_wire_commands`!] + `enqueueResume()`, клиентский потолок TTL `<= 900s` на mint и `forRun()`, recipient-side `run_id` через выделенный `identity.principals.validate_run_delegation` без изменения `identity.principals.validate` v1, БЕЗ вызовов `identity.principals.exchange` из очереди!; явный персистированный `turn_seq`, полные бюджеты `HostProfile` в `computeFullInputDigest()` и durable `lastConsumedEventSeq` дедупликация; строгие проверки `task_id`, `events`, непустого `next_cursor`; выдача `usage` СТРОГО ДО `toolInputComplete` и реальный `'office_prepare'`)/`HostPolicy`/`EdufyResumableOfficeExecutor` (временный сбой Commerce/AI → `releaseLease('reconcile')` с сохранением run и делегации; подтверждённый `outcome === 'deny'` → отзыв делегации + `rejected` с 0 AI egress; budget check до `Office`, проверка `finishRun() === true`) и per-tenant гейтирование (`TariffGatedCollaborationProtocolDriver` с `^user:<uuid>$`); в **`P3.5`** в `apps/files/service.json` `consumes.http` добавляется **ТОЛЬКО** уже существующая `ai.runs.request` (`commerce.entitlements.check_many` добавляется в `P6.1`, `ai.runs.events.read` и `identity.principals.{delegate_async_run,revoke_delegation}` — в `P6.3`), благодаря чему `php tools/bin/contracts check` остаётся 100% GREEN в Фазе 3, а контрактный `E2E-24` проверяется в два шага: (a) базовый payload (`emitServiceContext: false`) против живой `contracts/ai/http/v1/runs.request.request.schema.json`, и (b) расширенный payload (`emitServiceContext: true`) + `ai.runs.events.read` + `identity.principals.{validate_run_delegation,delegate_async_run,revoke_delegation}` против `plan/packs-int/examples/contracts/ai_runs_v1_extensions.json` (живой межсервисный `E2E-24` с живыми `AiCore` и `Commerce` проходит в `P9.3`/`P9.4`) (`P3.5`).

**Опорные материалы:**
- [specs/04-vaulter-and-crm-document-vault.md](../../specs/04-vaulter-and-crm-document-vault.md)
- [examples/config/vaulter-drive.edufy.php](../../examples/config/vaulter-drive.edufy.php)
- [examples/php/vaulter_legal_hold_middleware_and_storage.php](../../examples/php/vaulter_legal_hold_middleware_and_storage.php)
- [examples/contracts/files_documents_store_immutable.json](../../examples/contracts/files_documents_store_immutable.json)
- [examples/contracts/ai_runs_v1_extensions.json](../../examples/contracts/ai_runs_v1_extensions.json)
- [examples/manifests/files-service.target.json](../../examples/manifests/files-service.target.json)

---

## Состав и порядок подзадач фазы 3

| Подзадача | Файл | Репозитории | Исполнитель (`codex`) | Effort | Независимый ревьюер | Зависимости |
|---|---|---|---|---|---|---|
| **P3.1** | [P3.1-vaulter-upstream-legal-hold-and-pin-bump.md](P3.1-vaulter-upstream-legal-hold-and-pin-bump.md) | 5 `vaulter*` репо + `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P0.4`, `P1.1` |
| **P3.2** | [P3.2-files-live-vaulter-cas-custody.md](P3.2-files-live-vaulter-cas-custody.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P3.1` |
| **P3.3** | [P3.3-vaulter-drive-billing-and-crm-profiles.md](P3.3-vaulter-drive-billing-and-crm-profiles.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(при эскалации → Neon)* | `P3.2` |
| **P3.4** | [P3.4-files-document-vault-wire-contracts.md](P3.4-files-document-vault-wire-contracts.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(при эскалации → Neon)* | `P3.3` |
| **P3.5** | [P3.5-vaulter-satellites-editor-sheets-collab-ai.md](P3.5-vaulter-satellites-editor-sheets-collab-ai.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P3.1`, `P3.3`, `P2.4` |

*(Внутри `/home/vostrikov/projects/edufy` мутации сериализуются: `parallel = 1`, поэтому `P3.4` и `P3.5` выполняются последовательно, при этом граф зависимостей позволяет выполнить `P3.5` сразу после `P3.3` + `P2.4` или после `P3.4`.)*

---

## Гейт выхода Фазы 3

Перед закрытием Фазы 3 должны быть выполнены все команды (все обязаны вернуть `exit 0`; `EDUFY_BASE_SHA` — базовый коммит N−1 с подтверждённым `_shared/`, проверка `compat.json` выполняется каноническим `jq`-предикатом без ожидания поля `base`):

```bash
set -euo pipefail
: "${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must be set to the committed plan baseline SHA recorded in preflight}"
mkdir -p storage/hybrid/packs-int/P3/n-minus-1
git archive "$EDUFY_BASE_SHA" contracts | tar -x -C storage/hybrid/packs-int/P3/n-minus-1
test -d storage/hybrid/packs-int/P3/n-minus-1/contracts/_shared
jq -n --arg sha "$EDUFY_BASE_SHA" '{base_sha: $sha}' > storage/hybrid/packs-int/P3/compat-meta.json

php tools/bin/fetch-private --check
php tools/bin/workspace check
php tools/bin/workspace manifest --check
php tools/bin/contracts check
php tools/bin/contracts export --check
php tools/bin/contracts compat --base-dir="storage/hybrid/packs-int/P3/n-minus-1/contracts" | tee storage/hybrid/packs-int/P3/compat.json
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' storage/hybrid/packs-int/P3/compat.json >/dev/null
php tools/bin/contracts doubles --owner=files

tools/bin/suite files Files unit
tools/bin/suite files Files integration
bash tools/tests/k2-binding.sh
DB_TEST_OUT="storage/hybrid/packs-int/P3/db-clean-install" TEST_RUN_ID=p3_vaulter bash tools/tests/db-clean-install.sh
php tools/bin/isolation files --out="storage/hybrid/packs-int/P3/isolation"
php tools/tests/isolation-gate.php "storage/hybrid/packs-int/P3/isolation/files.json"
```
