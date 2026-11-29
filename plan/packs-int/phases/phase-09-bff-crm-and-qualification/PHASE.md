# Фаза 9 — BFF-слои (`admin`, `student`, `public`), готовность школьной CRM (5-репо `vaulter*`) и финальная квалификация (`E2E-01..24`, `S1..26`)

**Цель фазы:** активировать `apps/admin` BFF с единым production PSR-4 autoload **`App\ → src/`**, **`App\Providers\AdminBffServiceProvider`**, `edufy/wire` в `require`, делегированным single-audience `identity.principals.exchange` (с конкретными `permissions` вида `app.admin.<domain>.<action>` + `ExchangeActorCredential` allowlist + тестом `403` на подстановку чужой audience) и 1:1 привязкой маршрутов к реальным owner-операциям (включая `moderation.queue.{list,resolve}`, `ai.controllm.rate_cards.{list,upsert}`, `ai.controllm.reconciliations.{list,resolve}` и операции `Files`), разблокировать `apps/student` (`edufy/wire` в `require`, 4 relay-порта 1:1 со `Spec 10` и schema-валидным `AgentRunRequest`, унифицированная схема двух кошельков, `service_context` и проксирование WS-подписи на `community.realtime.authorize_channel`) и `apps/public` (`Showcase`), внедрить долговечную CRM-сагу (`ApproveRequest` → `ActivateRequest` [`shw_enrollment_order_sagas`] → `Showcase` `showcase.enrollment.activated` v1 → `files.crm_vault.ensure_folder` с `drive_profile: 'crm_school_vault'` + 5-репо `vaulter*` [включая LIVE `E2E-24` в `AiCore` + `Commerce`!] → `SchoolOrg` + K2 → `Marketplace` `mkt_crm_enrollment_orders` [`UNIQUE(enrollment_request_id)`] → `Billium`), и закрыть программу единым `tools/tests/packs-int-acceptance.sh` (изолированный `bash -euo pipefail "$0" --run-block "$n"`, `EDUFY_BASE_SHA`, `OUT_DIR`, валидный `contracts compat` jq, `.phpstan.scanned_php_files > 0`, единая run-owned БД `edufy_clean_${TEST_RUN_ID}` для `db-clean-install.sh` + K1 + K2 + `db grants`/`matrix`, изолированная чистая установка `.private`, `examples/manifests/batch-p94-{e2e,stress}.json`, `packs-int-scenario-manifest.json` + `verify-packs-int-matrix.php`, динамический `summary.json`, `S13` split, полный `S25` UUID+CSV и **NO-amend `CANDIDATE_SHA` fast-forward протокол двойного ревью `Gemini 4 Neon` [:ro sandbox] + `GPT-6.2-Astra`**).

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
