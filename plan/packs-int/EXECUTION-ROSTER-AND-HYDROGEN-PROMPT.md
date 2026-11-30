# Ростер исполнителей, протокол ревью и `/goal`-промпт для Gemini 4 Hydrogen (`plan/packs-int/`)

---

## 1. Сводка ростера (42 задачи — строго сверено с таблицей ниже)

| Роль | Модель | Количество задач | Профиль задач |
|---|---|---:|---|
| **Супервизор-оркестратор** | **Gemini 4 Hydrogen Low** *(или **Gemini 4 Neon**)* | 42 (оркестрация) | Запуск по DAG, параллельный fan-out до 4 воркеров по независимым внешним package-репозиториям, 3-уровневая верификация (длинные прогоны вынесены в конец), подготовка read-only container/mount snapshots, ведение `PROGRESS.md`, эскалации |
| **Старший исполнитель** | **`gpt-6.2-astra`** | **23** | PG19, `Packman`/`new-service`, `Tenant` chassis, `ControLLM` математика/ledger/Agelto, upstream-PR всех 5 `vaulter*` + `tariffler`/`billium`/`commerz`/`sockit`, `Vaulter` CAS & satellites, `Billium` wiring/payment/cutover, `Tariffler` concurrency/Wire v2/cutover, `Commerz` pre-PSP refund & split fulfillment, `SocKit` panel |
| **Линейный исполнитель** | **`gpt-6.2-sol`** | **19** | PHP 8.6 alignment, `SchoolOrg`/`Billing` CRUD & валидаторы, `ControLLM` scaffold & `P4.6` bridge, `Vaulter Drive` профили & Wire contracts, `Billium` налоги/документы, `Tariffler` seeds, `Commerz` wiring/sellables, `Chatom`/`Reverb`/gating, `Admin`/`Student`/`Public` BFF, CRM pack, `P9.4` acceptance harness |
| **Независимый ревьюер** | **`Gemini 4 Neon`** *(когда автор `gpt-6.2-astra`)* / **`GPT-6.2-Astra`** *(когда автор `gpt-6.2-sol`)* | **42** (+ Double Review на `P9.4`) | **Строгий инвариант `executor != reviewer` на КАЖДОЙ задаче!** |

---

## 2. Полная матрица назначений и граф зависимостей (42 задачи)

> [!IMPORTANT]
> **Параллелизм по репозиториям (до 4 воркеров одновременно):**
> - Внутри `/home/vostrikov/projects/edufy` всегда **`parallel = 1`** (строго последовательная запись).
> - Между **разными внешними репозиториями пакетов** при отсутствии зависимостей по DAG допускается параллельный запуск (`max_parallel_workers = 4`):
>   - **После `P0.4`:** цепочка `P2.1 → P2.2 → P2.3 → P2.4` (`controllm`) может идти параллельно с `P1.1 → P1.2 → P1.3 → P1.4` (`edufy`).
>   - **После `P0.4` (4-way fan-out):** `P4.1` (`tariffler`), `P4.3` (`billium`), `P4.4` (`commerz`), `P4.5` (`sockit`) не зависят друг от друга и работают в 4 разных git-репозиториях — их можно запускать **параллельно**.

| ID | Файл задачи | Репозиторий(и) | Зависимости | Исполнитель | Ревьюер |
|---|---|---|---|---|---|
| `P0.1` | [P0.1-php86-runtime-and-docker.md](phases/phase-00-runtime-and-packman/P0.1-php86-runtime-and-docker.md) | `edufy` | `—` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P0.2` | [P0.2-pg19-docker-and-clean-install.md](phases/phase-00-runtime-and-packman/P0.2-pg19-docker-and-clean-install.md) | `edufy` | `P0.1` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P0.3` | [P0.3-packman-and-private-pins-governance.md](phases/phase-00-runtime-and-packman/P0.3-packman-and-private-pins-governance.md) | `edufy` | `P0.2` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P0.4` | [P0.4-upstream-php86-and-brick-math-alignment.md](phases/phase-00-runtime-and-packman/P0.4-upstream-php86-and-brick-math-alignment.md) | `tenant`, `tariffler*` (2 compat-ветки), `chatom`, `sockit`, `commerz`, `vaulter*` (5) | `P0.3` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P1.1` | [P1.1-tenant-laravel-scoped-chassis.md](phases/phase-01-tenancy-org-and-legal-entities/P1.1-tenant-laravel-scoped-chassis.md) | `edufy` | `P0.3`, `P0.4` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P1.2` | [P1.2-school-ownership-and-hierarchy-contracts.md](phases/phase-01-tenancy-org-and-legal-entities/P1.2-school-ownership-and-hierarchy-contracts.md) | `edufy` | `P1.1` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P1.3` | [P1.3-billing-legal-entities-and-requisites.md](phases/phase-01-tenancy-org-and-legal-entities/P1.3-billing-legal-entities-and-requisites.md) | `edufy` | `P1.2` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P1.4` | [P1.4-actor-segments-and-tutor-contract-seams.md](phases/phase-01-tenancy-org-and-legal-entities/P1.4-actor-segments-and-tutor-contract-seams.md) | `edufy` | `P1.2`, `P1.3` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P2.1` | [P2.1-controllm-workspace-and-contracts.md](phases/phase-02-controllm-standalone-package/P2.1-controllm-workspace-and-contracts.md) | `controllm` | `P0.3`, `P0.4` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P2.2` | [P2.2-controllm-conversion-clamping-and-normalizers.md](phases/phase-02-controllm-standalone-package/P2.2-controllm-conversion-clamping-and-normalizers.md) | `controllm` | `P2.1` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P2.3` | [P2.3-controllm-ledger-reconciliation-and-analytics.md](phases/phase-02-controllm-standalone-package/P2.3-controllm-ledger-reconciliation-and-analytics.md) | `controllm` | `P2.2` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P2.4` | [P2.4-controllm-agelto-legacy-compat-and-replay.md](phases/phase-02-controllm-standalone-package/P2.4-controllm-agelto-legacy-compat-and-replay.md) | `controllm` (+ read-only `agelto`) | `P2.3` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P3.1` | [P3.1-vaulter-upstream-legal-hold-and-pin-bump.md](phases/phase-03-vaulter-and-crm-vault/P3.1-vaulter-upstream-legal-hold-and-pin-bump.md) | `vaulter`, `vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`, `edufy` | `P0.4`, `P1.1` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P3.2` | [P3.2-files-live-vaulter-cas-custody.md](phases/phase-03-vaulter-and-crm-vault/P3.2-files-live-vaulter-cas-custody.md) | `edufy` | `P3.1` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P3.3` | [P3.3-vaulter-drive-billing-and-crm-profiles.md](phases/phase-03-vaulter-and-crm-vault/P3.3-vaulter-drive-billing-and-crm-profiles.md) | `edufy` | `P3.2` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P3.4` | [P3.4-files-document-vault-wire-contracts.md](phases/phase-03-vaulter-and-crm-vault/P3.4-files-document-vault-wire-contracts.md) | `edufy` | `P3.3` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P3.5` | [P3.5-vaulter-satellites-editor-sheets-collab-ai.md](phases/phase-03-vaulter-and-crm-vault/P3.5-vaulter-satellites-editor-sheets-collab-ai.md) | `edufy` | `P3.1`, `P3.3`, `P2.4` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P4.1` | [P4.1-tariffler-merge-and-core-e3-e4.md](phases/phase-04-upstream-package-customizations/P4.1-tariffler-merge-and-core-e3-e4.md) | `tariffler` (+ `tariffler-E3.1`) | `P0.4` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P4.2` | [P4.2-tariffler-edufy-clean-extensions.md](phases/phase-04-upstream-package-customizations/P4.2-tariffler-edufy-clean-extensions.md) | `tariffler` | `P4.1` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P4.3` | [P4.3-billium-credit-unit-and-closing-docs.md](phases/phase-04-upstream-package-customizations/P4.3-billium-credit-unit-and-closing-docs.md) | `billium` | `P0.4` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P4.4` | [P4.4-commerz-multi-seller-split-coordinator.md](phases/phase-04-upstream-package-customizations/P4.4-commerz-multi-seller-split-coordinator.md) | `commerz` | `P0.4` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P4.5` | [P4.5-sockit-readmany-outbox-erasure-schema.md](phases/phase-04-upstream-package-customizations/P4.5-sockit-readmany-outbox-erasure-schema.md) | `sockit` | `P0.4` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P4.6` | [P4.6-controllm-tariffler-bridge-package.md](phases/phase-04-upstream-package-customizations/P4.6-controllm-tariffler-bridge-package.md) | `controllm` | `P2.4`, `P4.1`, `P4.2` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P5.1` | [P5.1-billium-package-wiring-and-runtime-spis.md](phases/phase-05-billium-integration/P5.1-billium-package-wiring-and-runtime-spis.md) | `edufy` | `P1.3`, `P4.3` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P5.2` | [P5.2-billium-taxes-documents-and-vaulter-storage.md](phases/phase-05-billium-integration/P5.2-billium-taxes-documents-and-vaulter-storage.md) | `edufy` | `P5.1`, `P3.4` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P5.3` | [P5.3-billium-payment-and-fiscal-drivers.md](phases/phase-05-billium-integration/P5.3-billium-payment-and-fiscal-drivers.md) | `edufy` | `P5.2` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P5.4` | [P5.4-billium-usage-rating-and-stub-promotion.md](phases/phase-05-billium-integration/P5.4-billium-usage-rating-and-stub-promotion.md) | `edufy` | `P5.3` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P6.1` | [P6.1-tariffler-wiring-authority-and-catalog-seeds.md](phases/phase-06-tariffler-and-ai-credits/P6.1-tariffler-wiring-authority-and-catalog-seeds.md) | `edufy` | `P1.4`, `P4.6`, `P5.4` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P6.2` | [P6.2-hierarchy-delegation-spillover-and-sublimits.md](phases/phase-06-tariffler-and-ai-credits/P6.2-hierarchy-delegation-spillover-and-sublimits.md) | `edufy` | `P6.1` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P6.3` | [P6.3-controllm-in-aicore-and-wire-v2-reservations.md](phases/phase-06-tariffler-and-ai-credits/P6.3-controllm-in-aicore-and-wire-v2-reservations.md) | `edufy` | `P6.2` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P6.4` | [P6.4-billable-overage-relay-and-legacy-cutover.md](phases/phase-06-tariffler-and-ai-credits/P6.4-billable-overage-relay-and-legacy-cutover.md) | `edufy` | `P6.3`, `P5.4` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P7.1` | [P7.1-commerz-wiring-stores-channels-and-isolation.md](phases/phase-07-commerz-storefronts-and-portals/P7.1-commerz-wiring-stores-channels-and-isolation.md) | `edufy` | `P4.4`, `P5.4`, `P6.1` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P7.2` | [P7.2-edufy-sellables-vaulter-assets-and-b2b.md](phases/phase-07-commerz-storefronts-and-portals/P7.2-edufy-sellables-vaulter-assets-and-b2b.md) | `edufy` | `P7.1`, `P3.4`, `P6.1` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P7.3` | [P7.3-billium-gateway-fulfillment-and-marketplace-split.md](phases/phase-07-commerz-storefronts-and-portals/P7.3-billium-gateway-fulfillment-and-marketplace-split.md) | `edufy` | `P7.2`, `P6.4` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P8.1` | [P8.1-chatom-upgrade-and-packman-migration.md](phases/phase-08-chatom-sockit-realtime/P8.1-chatom-upgrade-and-packman-migration.md) | `edufy` | `P0.4`, `P1.1`, `P3.4` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P8.2` | [P8.2-reverb-realtime-and-cross-service-notifications.md](phases/phase-08-chatom-sockit-realtime/P8.2-reverb-realtime-and-cross-service-notifications.md) | `edufy` | `P8.1`, `P6.4`, `P7.3` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P8.3` | [P8.3-sockit-panel-surfaces-and-driver.md](phases/phase-08-chatom-sockit-realtime/P8.3-sockit-panel-surfaces-and-driver.md) | `edufy` | `P4.5`, `P8.1` | `gpt-6.2-astra` | `Gemini 4 Neon` |
| `P8.4` | [P8.4-tariff-gated-community-and-forum-comments.md](phases/phase-08-chatom-sockit-realtime/P8.4-tariff-gated-community-and-forum-comments.md) | `edufy` | `P8.1`, `P8.2`, `P8.3`, `P6.1` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P9.1` | [P9.1-admin-bff-packman-panels.md](phases/phase-09-bff-crm-and-qualification/P9.1-admin-bff-packman-panels.md) | `edufy` | `P3.4`, `P6.4`, `P7.3`, `P8.4` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P9.2` | [P9.2-student-and-public-portal-bffs.md](phases/phase-09-bff-crm-and-qualification/P9.2-student-and-public-portal-bffs.md) | `edufy` | `P9.1` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P9.3` | [P9.3-school-crm-readiness-pack.md](phases/phase-09-bff-crm-and-qualification/P9.3-school-crm-readiness-pack.md) | `edufy` | `P9.2`, `P3.5`, `P7.3` | `gpt-6.2-sol` | `GPT-6.2-Astra` |
| `P9.4` | [P9.4-e2e-symbiosis-and-full-release-gate.md](phases/phase-09-bff-crm-and-qualification/P9.4-e2e-symbiosis-and-full-release-gate.md) | `edufy` + all touched repos | `P9.1`, `P9.2`, `P9.3` | `gpt-6.2-sol` | **Double Review: `Gemini 4 Neon` + `GPT-6.2-Astra`** |

---

## 3. Протокол оркестрации, эскалации и Read-Only Review

### 3.1 Предполётная проверка (Preflight перед `P0.1`)
1. **Версионированный baseline плана (14 предсуществующих репозиториев + 1 создаваемый `controllm` = 15 репозиториев, Audit B4 #19, #22; Audit A5 #23; Audit B5 #16):** `plan/packs-int/` фиксируется в git-коммите, и его SHA записывается как **единственная неизменяемая на всю программу** переменная `EDUFY_BASE_SHA` (ни `P0.3`, ни `Phase 1`, ни `P9.4` НЕ переопределяют её на более поздний `HEAD` и НЕ подставляют исторический pre-plan коммит!) вместе с независимо зафиксированным **`AGELTO_BASE_SHA`** (`git -C /home/vostrikov/projects/agelto/agelto rev-parse HEAD`) и `base_shas` всех **14 предсуществующих локальных репозиториев** (`edufy`, `agelto` [`/home/vostrikov/projects/agelto/agelto`, read-only: `base_sha == final_sha == AGELTO_BASE_SHA`], `packman`, `tenant`, `tariffler` [единый git-репозиторий, с метаданными `tariffler_worktree_e31_base_sha` для linked worktree `tariffler-E3.1` `work/E4.2`], `billium`, `commerz`, `chatom`, `sockit`, `vaulter`, `vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`) в `storage/hybrid/packs-int/preflight-baseline.json` и `storage/hybrid/packs-int/PROGRESS.md`. Новый репозиторий `/home/vostrikov/projects/packages/controllm` (которого ещё нет на диске до `P2.1`) явно фиксируется в baseline-манифесте как `{"status": "created_in_P2.1", "base_sha": null}` — его `created_sha` записывается при завершении `P2.1`, а `final_sha` фиксируется в `P9.4` (итого **15 репозиториев**).
2. **Проверка доступности всех назначенных моделей (без молчаливого fallback!):** проверить `gpt-6.2-sol`, `gpt-6.2-astra` и `gemini-4-neon`. Если любая модель недоступна — ОСТАНОВИТЬСЯ и сообщить пользователю (автоматический fallback на автора ЗАПРЕЩЁН!).

### 3.2 Точные CLI-команды запуска исполнителей и ревьюеров

#### Исполнение (`gpt-6.2-sol` или `gpt-6.2-astra`)
```bash
codex -a never exec \
  -s workspace-write \
  -m <gpt-6.2-sol|gpt-6.2-astra> \
  -c 'model_reasoning_effort="high"' \
  --ephemeral \
  -C /home/vostrikov/projects/edufy \
  --add-dir /home/vostrikov/projects/packages \
  "<Промпт с точным путём к карточке PX.Y, Write Set, Minimal Reads и гейтами>" < /dev/null
```

#### Независимое ревью через `GPT-6.2-Astra` (OS-гарантированный sandbox `-s read-only`)
```bash
codex -a never exec \
  -s read-only \
  -m gpt-6.2-astra \
  -c 'model_reasoning_effort="high"' \
  --ephemeral \
  -C <CANDIDATE_SNAPSHOT_DIR> \
  "<Промпт ревьюера: проверить changed_files.json, пары base..candidate SHA, карточку PX.Y и логи storage/hybrid/packs-int/<TaskId>/>" < /dev/null
```

#### Независимое ревью через `Gemini 4 Neon` (ТОЛЬКО через реальный read-only mount/sandbox!)
> [!CAUTION]
> Флаг `agy --mode plan`, локальный временный коммит и `chmod a-w` от того же владельца **НЕ создают файловой границы ОС** и не изолируют исходные рабочие деревья или общую `.git`-директорию (Audit B2 #47)!
> Поэтому перед запуском `Gemini 4 Neon` супервизор **ОБЯЗАН**:
> 1. Экспортировать иммутабельный `git archive` / копию кандидатного коммита (`CANDIDATE_SHA`, **без** writable-доступа к живым рабочим деревьям и `.git`!) для каждого затронутого репозитория в `/tmp/review-export-<TaskId>/<repo>` + скопировать туда `changed_files.json` и логи из `storage/hybrid/packs-int/<TaskId>/`.
> 2. Запускать `agy` внутри изолированного read-only sandbox / bind-mount (`bubblewrap --ro-bind /tmp/review-export-<TaskId> /review --unshare-all` либо `docker run --rm --read-only -v /tmp/review-export-<TaskId>:/review:ro ...`), чтобы у процесса Neon **физически отсутствовал** writable-доступ к оригиналам `/home/vostrikov/projects/{edufy,packages}`!
> 3. После завершения ревью сверить, что SHA живых репозиториев и `git status --porcelain` не изменились, и удалить `/tmp/review-export-<TaskId>`.

```bash
bwrap --ro-bind /tmp/review-export-<TaskId> /review --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib --ro-bind /lib64 /lib64 --tmpfs /tmp --dev /dev --proc /proc -- \
  agy -p \
    --model gemini-4-neon \
    --mode plan \
    --workspace /review/edufy \
    "<Промпт ревьюера с путями к карточке PX.Y, /review/changed_files.json и /review/logs/>" < /dev/null
```

### 3.3 Оптимальная 3-уровневая верификация (длинные прогоны вынесены в конец)
Чтобы не тратить часы на повторные тяжёлые прогоны на каждой из 42 задач, супервизор применяет 3-уровневую стратегию верификации (приоритетнее повторяющихся тяжёлых блоков в промежуточных карточках `P0.1`..`P9.3` и `PHASE.md`):

| Уровень | Когда запускается | Что ОБЯЗАТЕЛЬНО прогонять | Что ОТКЛАДЫВАЕТСЯ на конец (`P9.4`) |
|---|---|---|---|
| **Tier 1 (Per-task)** | Каждая задача `P0.1`..`P9.3` | Только быстрые scoped-тесты затронутого модуля/пакета (`tools/bin/suite <svc> <Mod> <unit\|application\|integration> --filter=...` или `vendor/bin/phpunit --filter=...`) + быстрые проверки `workspace check` / `contracts check` / `fetch-private --check` (по затронутой области). **Исключения:** в `P0.1` выполняется первичный `docker build` (образы далее переиспользуются); в `P0.2` выполняется первичный PG 19 `db-clean-install.sh`. | `db-clean-install.sh`, полный `suite --batch`, `tools/bin/isolation`, полный `deptrac`, `contracts compat --base-dir`, повторные `docker build` без правок Dockerfile |
| **Tier 2 (Phase exit)** | Выход фаз `0, 3, 5, 6, 7, 8` | `php tools/bin/workspace check` + `php tools/bin/contracts check` + фазовый `tools/bin/suite --batch plan/packs-int/examples/manifests/batch-phase-0X.json`. **Единственный промежуточный `db-clean-install.sh`** — на выходе Фазы 5 (`P5.4`, после посадки 152 таблиц и RLS `Billium`). | Повторные `db-clean-install.sh` (кроме `P0.2` и `P5.4`), полный `deptrac`, `tools/bin/isolation`, `contracts compat --base-dir` |
| **Tier 3 (Final `P9.4`)** | Финальная `P9.4` на неизменяемом `CANDIDATE_SHA` | **ВСЕ отложенные длинные и тяжёлые прогоны единожды и полностью:** 6 блоков `EDUFY_BASE_SHA=<sha> AGELTO_BASE_SHA=<sha> bash tools/tests/packs-int-acceptance.sh` (clean-install `.private` + `W1–W11`, `db-clean-install.sh` + `db catalog/verify` + `K1/K2`, `contracts compat --base-dir`, полный `deptrac` + `isolation`, `batch-p94-e2e.json` + `batch-p94-stress.json`, 50 сценариев `E2E-01..24` + `S1..26`, 3 сквозных свидетельства) + Double Review. | — (ничего не откладывается, 100% full gate) |

### 3.4 Жизненный цикл, безамендная схема коммита `CANDIDATE_SHA` и эскалация (Audit B2 #46; Audit B3 #30)
1. **Исполнение → предварительная проверка → окончательный кандидатный коммит `CANDIDATE_SHA` → прогон доказательств НА `CANDIDATE_SHA`:**
   - Предварительные задачи (`P0.1`..`P9.3`) финализируются и коммитятся на рабочей ветке до старта `P9.4`.
   - Исполнитель реализует `PX.Y`; после готовности всех файлов задачи создаётся **окончательный неизменяемый кандидатный коммит** `CANDIDATE_SHA` на кандидатной ветке (например, `packs-int/candidate-<TaskId>`), содержащий все новые файлы задачи (внешние логи, `summary.json` и `PROGRESS.md` лежат в gitignored `storage/hybrid/packs-int/`).
   - **ОБЯЗАТЕЛЬНЫЙ ПОРЯДОК (Audit B3 #30):** Hydrogen запускает проверки соответствующего уровня (**Tier 1** для `P0.1`..`P9.3`, **Tier 2** на выходе фаз, **Tier 3** `EDUFY_BASE_SHA=<sha> AGELTO_BASE_SHA=<sha> bash tools/tests/packs-int-acceptance.sh` на `P9.4`) **НА УЖЕ СОЗДАННОМ `CANDIDATE_SHA`**, так чтобы `git rev-parse HEAD === CANDIDATE_SHA` совпадал с логами в `storage/hybrid/packs-int/<TaskId>/` (и `summary.json.candidate_sha` в `P9.4`)! Если гейт выявил проблему и потребовалась правка кода — создаётся новый `CANDIDATE_SHA` и гейт перезапускается на новом `CANDIDATE_SHA`.
   - Независимый ревьюер (а для `P9.4` — **ОБА** независимых ревьюера: в штатном потоке `Gemini 4 Neon` + `GPT-6.2-Astra`) инспектирует экспортированные `:ro` артефакты и подписывает **именно этот неизменяемый `CANDIDATE_SHA`**.
   - После получения `APPROVED` целевая ветка продвигается через **`git merge --ff-only <CANDIDATE_SHA>`** — **НИКАКОГО `git commit --amend` или нового коммита после подписей!** Затем внешняя квитанция подписей записывается в gitignored `storage/hybrid/packs-int/PROGRESS.md` с точным `verified_commit_sha === CANDIDATE_SHA`, и проверяется `git status --porcelain` (пусто!).
2. **Эскалация:**
   - При `NEEDS_FIXES` любая правка создаёт новый `CANDIDATE_SHA`, перезапускает проверки на новом `CANDIDATE_SHA` и аннулирует все предыдущие подписи.
   - После 2 неудачных попыток `gpt-6.2-sol` Hydrogen эскалирует исполнение на `gpt-6.2-astra` с автоматическим переключением ревьюера на `Gemini 4 Neon`.
   - Для `P9.4` нет single-signer waiver: если `P9.4` эскалирована на `gpt-6.2-astra`, требуется подпись `Gemini 4 Neon` + остановка для независимой второй подписи пользователя (или третьей не-авторской модели) до закрытия `/goal` (саморевью `gpt-6.2-astra` строго запрещено!).

### 3.5 Возобновление после обрыва сессии (Resume Protocol)
Если сессия оркестратора прервалась в любой момент:
1. Прочитай `storage/hybrid/packs-int/PROGRESS.md` и `storage/hybrid/packs-int/preflight-baseline.json` (восстанови `EDUFY_BASE_SHA` и `AGELTO_BASE_SHA` — **НИКОГДА** не пересчитывай их заново!).
2. Проверь `git status --short` и `git branch --list 'packs-int/*'` во всех затронутых репозиториях — уже влитые задачи со статусом `DONE` + `APPROVED` не перезапускай; незавершённые кандидатные ветки без `APPROVED` допроверь или пересобери.
3. Продолжи строго с первой незавершённой задачи по DAG.

---

## 4. Готовый `/goal`-промпт для запуска через Gemini 4 Hydrogen Low / Neon

```markdown
/goal Выполни полностью и по DAG план интеграции пакетов Axioma и standalone-пакета ControLLM из `plan/packs-int/` в репозитории `/home/vostrikov/projects/edufy` (и локальных репозиториях `/home/vostrikov/projects/packages/{packman,tenant,tariffler,tariffler-E3.1,billium,commerz,chatom,sockit,vaulter,vaulter-ai,vaulter-collaboration,vaulter-editor-pro,vaulter-sheets,controllm}` + read-only паритетный контроль `/home/vostrikov/projects/agelto/agelto`).

### Твоя роль
Ты — главный супервизор-оркестратор (**Gemini 4 Hydrogen Low** / **Gemini 4 Neon**). Ты НЕ пишешь продакшен-код задач руками вместо назначенных исполнителей: ты управляешь графом 42 задач (`P0.1`..`P9.4`), вызываешь назначенных исполнителей (`gpt-6.2-astra` — 23 сложные задачи, `gpt-6.2-sol` — 19 линейных задач), распараллеливаешь независимые внешние package-репозитории (до 4 воркеров одновременно), применяешь 3-уровневую верификацию (быстрые scoped-проверки на задачах, длинные прогоны вынесены в `P9.4`), организуешь строго независимое read-only ревью (`Gemini 4 Neon` / `GPT-6.2-Astra`, инвариант `executor != reviewer`), ведёшь `storage/hybrid/packs-int/PROGRESS.md` и доводишь программу до зелёного 6-блочного релиза (`P9.4`).

### Стартовые документы (прочитай сразу)
1. `plan/packs-int/README.md`
2. `plan/packs-int/00-MASTER-PLAN.md`
3. `plan/packs-int/EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md`
4. `plan/packs-int/AUDIT-CLOSURE-LEDGER.md`

### Обязательный предполётный протокол (до P0.1)
1. Проверь доступность `codex`, `agy`, `bwrap` и всех трёх моделей (`gpt-6.2-sol`, `gpt-6.2-astra`, `gemini-4-neon`). Если любая недоступна — ОСТАНОВИСЬ и сообщи пользователю; автоматический fallback на модель-автора СТРОГО ЗАПРЕЩЁН.
2. Зафиксируй `plan/packs-int/` в git-коммите (если есть незакоммиченные правки) и запиши **неизменяемые на всю программу** переменные **`EDUFY_BASE_SHA`** (`git rev-parse HEAD` — НИКОГДА не переопределяй её в `P0.3`/`Phase 1`/`P9.4`!) и **`AGELTO_BASE_SHA`** + `base_shas` всех **14 предсуществующих локальных репозиториев** (`edufy`, `agelto` [read-only], `packman`, `tenant`, `tariffler` [+ `tariffler_worktree_e31_base_sha`], `billium`, `commerz`, `chatom`, `sockit`, `vaulter`, `vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`), а новый `controllm` запиши как `{"status": "created_in_P2.1", "base_sha": null}` в `storage/hybrid/packs-int/preflight-baseline.json` и `storage/hybrid/packs-int/PROGRESS.md`.
3. **Параллелизм:** внутри `/home/vostrikov/projects/edufy` всегда `parallel = 1`. Между независимыми внешними package-репозиториями запускай до 4 воркеров параллельно (`P2.1..P2.4` в `controllm` параллельно с `P1.1..P1.4` в `edufy`; `P4.1`/`P4.3`/`P4.4`/`P4.5` в `tariffler`/`billium`/`commerz`/`sockit` — 4-way параллельно после `P0.4`).

### Оптимальный цикл исполнения и 3-уровневая верификация (`P0.1`..`P9.4`)
1. Прочитай карточку `plan/packs-int/phases/<phase>/<PX.Y>.md` и связанные спецификации/примеры.
2. Запусти назначенного исполнителя через `codex -a never exec -s workspace-write -m <model> -c 'model_reasoning_effort="high"' --ephemeral -C /home/vostrikov/projects/edufy --add-dir /home/vostrikov/projects/packages ...`, передав путь к карточке, строгое ограничение `Write Set`, пояснение что `Reads` — минимальный стартовый набор (плюс `tools/bin/ctx locate/slice` и `context-pack --compact`), и указание запускать только **Tier 1** scoped-проверки.
3. Создай неизменяемый кандидатный коммит `CANDIDATE_SHA` на кандидатной ветке **ДО прогона верификации** (Audit B3 #30).
4. **3-уровневая верификация (длинные прогоны вынесены в конец!):**
   - **Tier 1 (каждая задача `P0.1`..`P9.3`):** лично прогони на `CANDIDATE_SHA` с `set -euo pipefail` **ТОЛЬКО быстрые scoped-тесты** затронутого модуля/пакета (`tools/bin/suite <svc> <Mod> <unit|application|integration> --filter=...` или `vendor/bin/phpunit --filter=...`) + быстрые `workspace check` / `contracts check` / `fetch-private --check`. **НЕ запускай** на каждой задаче повторные `db-clean-install.sh`, полный `suite --batch`, `tools/bin/isolation`, полный `deptrac`, `contracts compat --base-dir` и повторные `docker build` (исключения: первичный `docker build` в `P0.1` и первичный PG 19 `db-clean-install.sh` в `P0.2`).
   - **Tier 2 (выход фаз `0, 3, 5, 6, 7, 8`):** `php tools/bin/workspace check` + `php tools/bin/contracts check` + фазовый `tools/bin/suite --batch plan/packs-int/examples/manifests/batch-phase-0X.json`. **Единственный промежуточный `db-clean-install.sh`** — на выходе Фазы 5 (`P5.4`).
   - **Tier 3 (финальная `P9.4`):** на неизменяемом `CANDIDATE_SHA` прогони **ВСЕ отложенные тяжёлые и длинные прогоны единожды и полностью** через `EDUFY_BASE_SHA=<sha> AGELTO_BASE_SHA=<sha> bash tools/tests/packs-int-acceptance.sh` (все 6 блоков, включая `db-clean-install.sh`, `db catalog/verify`, `contracts compat --base-dir`, `deptrac`, `isolation`, `batch-p94-e2e.json` + `batch-p94-stress.json`, все 50 сценариев `E2E-01..24` + `S1..26`).
   Сохрани логи и `git rev-parse HEAD === CANDIDATE_SHA` в `storage/hybrid/packs-int/<TaskId>/`.
5. Сформируй `changed_files.json` по затронутым репо и запусти назначенного независимого ревьюера (`executor != reviewer`):
   - `GPT-6.2-Astra` — через `codex -s read-only`;
   - `Gemini 4 Neon` — ТОЛЬКО через `git archive` + `bwrap --ro-bind ... /review` + `agy -p --model gemini-4-neon --mode plan`.
6. При `NEEDS_FIXES` верни замечания исполнителю, создай новый `CANDIDATE_SHA`, перезапусти проверки и ревью. После 2 неудач `gpt-6.2-sol` эскалируй на `gpt-6.2-astra` с ревьюером `Gemini 4 Neon`.
7. После `APPROVED` продвинь рабочую ветку через `git merge --ff-only <CANDIDATE_SHA>` (БЕЗ amend!), проверь `git status --porcelain` (пусто!) и запиши `verified_commit_sha === CANDIDATE_SHA` в `storage/hybrid/packs-int/PROGRESS.md`.
8. При возобновлении после обрыва сессии читай `storage/hybrid/packs-int/PROGRESS.md` и `preflight-baseline.json` — уже принятые `DONE` задачи не перезапускай.

### Незыблемые архитектурные инварианты
- PHP 8.6 + `ext-sodium`, PG 19 (mount `/var/lib/postgresql`, `data_directory /var/lib/postgresql/19/*`), Node `>=26.13.1` + `libatomic1`, Packman `0.1.2` (`packages/core`), `brick/math ^1.0`, NO `CoreX`, NO `tenant-postgres`, `dont-discover: ["*"]`, `packman.schema.auto_load_migrations = false` (проверено по `Migrator::paths()`).
- Zero `public.billium_*` (вкл. `LockSet` и `OnlineDdl`), zero `V1–V6`, 51 роль + K1/K2 сохранены, C10 `migrate:reset` (с run-bound `TEST_RUN_ID` + DB comment guard) проходит на всех owner-сервисах, 2x `db grants commerce` сохраняет единую таблицу ACL в `db matrix`.
- Zero `float` в деньгах/кредитах/токенах; zero `WireClient::call()` внутри SQL-транзакций (P-3); `DatabaseOperationRunner::run()` вызывается на Tx0; `WireResult::$replayed === false` на `authorize_dispatch`; пре-PSP блокировка возврата E2E-14; побитовые 7 поверхностей `PrivacyFloor` с реальным fail-closed `EdufySocKitRoleAuthorizer`; zero строк `edufy` в upstream-пакетах.

### Критерий завершения (НЕ завершай `/goal`, пока не выполнены все 4 условия!)
1. Все 42 задачи (`P0.1`..`P9.4`) имеют статус `DONE` в `storage/hybrid/packs-int/PROGRESS.md` с валидными подписями на финальные `verified_commit_shas`.
2. На финальном неизменяемом `CANDIDATE_SHA` задачи `P9.4` единый скрипт `EDUFY_BASE_SHA=<sha> AGELTO_BASE_SHA=<sha> bash tools/tests/packs-int-acceptance.sh` прошёл все 6 независимых блоков (`block-<1..6>.exit === 0`, динамический `summary.json` с `candidate_sha === CANDIDATE_SHA`, все 50 сценариев `E2E-01..24` + `S1..26` с `zero_test_scenarios == 0` и `missing_scenarios == 0`, строгая привязка всех 15 репозиториев).
3. Подтверждены и сохранены все 3 сквозных свидетельства: (a) чистая установка по пинам в изолированном каталоге + `W1–W11` + `db catalog/verify`; (b) финансовый crash-recovery replay на реальных форматах `Agelto`, `Tariffler` и `Billium`; (c) файловый цикл `store → read → legal_hold → delete/purge` на зашифрованных байтах под реальными ролями `files_runtime`.
4. На финальный неизменяемый `CANDIDATE_SHA` задачи `P9.4` получены ОБЕ независимые подписи Double Review (`Gemini 4 Neon` + `GPT-6.2-Astra`), выполнен `git merge --ff-only <CANDIDATE_SHA>` без amend, и все 15 репозиториев имеют чистое рабочее дерево.
```
