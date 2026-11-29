# Фаза 9 — BFF-слои (`admin`, `student`, `public`), готовность школьной CRM (5-репо `vaulter*`) и финальная квалификация (`E2E-01..24`, `S1..26`)

**Цель фазы:** активировать `apps/admin` BFF с единым production PSR-4 autoload **`App\ → src/`**, **`App\Providers\AdminBffServiceProvider`**, `edufy/wire` в `require`, делегированным single-audience `identity.principals.exchange` (со строгим `scope: {type: 'school', owner: 'identity', id: $schoolId, purpose: 'principals.exchange'}`, конкретными 12 permissions семейства `app.admin.*`, зарегистрированными в `SchoolOrg` `{DirectorRole,SchoolAdminRole,MethodistRole,SecretaryRole}`, `ExchangeActorCredential` allowlist и тестом `403` на подстановку чужой audience) и 1:1 привязкой маршрутов к реальным owner-операциям (включая `moderation.queue.{list,resolve}`, `ai.controllm.rate_cards.{list,upsert}`, `ai.controllm.reconciliations.{list,resolve}` и операции `Files`), разблокировать `apps/student` (`edufy/wire` в `require`, 4 relay-порта 1:1 со `Spec 10` и schema-валидным `AgentRunRequest` для зарегистрированного в `P6.3` `AgentCode::StudentTutorTurn` [`student_tutor_turn`], унифицированная схема двух кошельков, `service_context` и проксирование WS-подписи на `community.realtime.authorize_channel`) и `apps/public` (`Showcase`), внедрить долговечную CRM-сагу (`ApproveRequest` → `ActivateRequest` [`shw_enrollment_order_sagas`] → `Showcase` `showcase.enrollment.activated` v1 → `files.crm_vault.ensure_folder` с `drive_profile: 'crm_school_vault'` + 5-репо `vaulter*` [включая LIVE `E2E-24` в `AiCore` + `Commerce`!] → `SchoolOrg` + K2 → `Marketplace` `mkt_crm_enrollment_orders` [`UNIQUE(enrollment_request_id)`] → `Billium`), и закрыть программу единым `tools/tests/packs-int-acceptance.sh` (изолированный `bash -euo pipefail "$0" --run-block "$n"`, обязательные независимые `EDUFY_BASE_SHA` и `AGELTO_BASE_SHA` без silent fallback, свежий per-run `TEST_RUN_ID` с pre-install проверкой отсутствия `edufy_clean_${TEST_RUN_ID}` ДО `db-clean-install.sh`, `OUT_DIR`, валидный `contracts compat` jq, `.phpstan.scanned_php_files > 0`, две верифицированные run-scoped БД `db_clean_install_database="edufy_clean_${TEST_RUN_ID}"` [`db-clean-install.sh`, `db grants`, `db matrix`, PG19 probes] и нативная `db_proofs_database="edufy_${TEST_RUN_ID}_test"` с in-process K1/K2 DB receipts [`K1_RECEIPT_OUT`/`K2_RECEIPT_OUT` напрямую из `$admin` PDO-соединения внутри `k1-canonical-reference.php`/`k2-binding.php`], изолированная чистая установка `.private`, точные директории `junit/batch-1` и `junit/batch-2` с криптографической проверкой `receipt.json` каждого tuple + `packs-int-scenario-manifest.json` + `verify-packs-int-matrix.php`, 15 репозиториев со строгим `\A[0-9a-f]{40}\z` SHA-предикатом, привязкой `edufy` к `EDUFY_BASE_SHA..CANDIDATE_SHA`, `agelto` к `$AGELTO_BASE_SHA` и `has("base_sha") and (.base_sha == null)` для `controllm`, динамический `summary.json`, `S13` split, полный `S25` UUID+CSV и **NO-amend `CANDIDATE_SHA` fast-forward протокол двойного ревью `Gemini 4 Neon` [:ro sandbox] + `GPT-6.2-Astra`**).

**Опорные материалы:**
- [specs/10-bff-crm-readiness-and-verification.md](../../specs/10-bff-crm-readiness-and-verification.md)
- [examples/manifests/batch-phase-09.json](../../examples/manifests/batch-phase-09.json)
- [examples/manifests/packs-int-scenario-manifest.json](../../examples/manifests/packs-int-scenario-manifest.json)

---

## Состав и порядок подзадач фазы 9

> **Ограничение параллельности (`parallel=1` в `edufy`):** `P9.1`, `P9.2`, `P9.3` и `P9.4` изменяют репозиторий `edufy` (причём `P9.2` и `P9.3` разделяют `apps/public/service.json` и `modules/public/Showcase/`). Выполнение **строго последовательное (`P9.1 → P9.2 → P9.3 → P9.4`)** — `P9.2` всегда завершается ДО старта `P9.3`!

| Подзадача | Файл | Репозиторий | Исполнитель (`codex`) | Effort | Независимый ревьюер (`исполнитель != ревьюер`) | Зависимости |
|---|---|---|---|---|---|---|
| **P9.1** | [P9.1-admin-bff-packman-panels.md](P9.1-admin-bff-packman-panels.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P3.4`, `P6.4`, `P7.3`, `P8.4` |
| **P9.2** | [P9.2-student-and-public-portal-bffs.md](P9.2-student-and-public-portal-bffs.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P9.1` |
| **P9.3** | [P9.3-school-crm-readiness-pack.md](P9.3-school-crm-readiness-pack.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P9.2`, `P3.5`, `P7.3` |
| **P9.4** | [P9.4-e2e-symbiosis-and-full-release-gate.md](P9.4-e2e-symbiosis-and-full-release-gate.md) | `edufy` | `gpt-6.2-sol` | `high` | **Двойное ревью (БЕЗ single-signer waiver): `Gemini 4 Neon` (`high`) + `GPT-6.2-Astra` (`high`)** | `P9.1`, `P9.2`, `P9.3` |

---

## Гейт выхода Фазы 9 (финальный гейт всей программы!)

Все 6 обязательных блоков верификации запускаются через исполняемый скрипт `bash tools/tests/packs-int-acceptance.sh` с сохранением `stdout`, `stderr`, имён выбранных тестов, счётчиков и кодов выхода в `storage/hybrid/packs-int/P9.4/` — см. [P9.4-e2e-symbiosis-and-full-release-gate.md](P9.4-e2e-symbiosis-and-full-release-gate.md) и [specs/10-bff-crm-readiness-and-verification.md](../../specs/10-bff-crm-readiness-and-verification.md).
