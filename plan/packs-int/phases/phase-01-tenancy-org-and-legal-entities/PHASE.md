# Фаза 1 — Мультитенантность (`Tenant` `laravel-scoped`), оргструктура и реквизиты юрлиц

**Цель фазы:** встроить `axiomasoft/tenant` + `axiomasoft/tenant-laravel` в шасси `edufy/runtime` строго в профиле `laravel-scoped` (сохраняя единую 12-схемную PG 19, `TenantSqlGuard` и K1/K2, без `tenant-postgres`), добавить классификацию гос/частных школ (`ownership_kind`, `billing_mode`, `billing_profile_revision`, `school.billing_profile.read`) в `SchoolOrg`, создать реестр юридических лиц и типизированных РФ/казначейских реквизитов (`bil_legal_entities`, `bil_billing_profiles`) в `Billing` и зафиксировать единую каноническую адресацию акторов, плательщиков и контекстов (`school_lesson` / `home_homework` / `tutor_workspace`).

**Опорные материалы:**
- [specs/02-tenancy-org-and-legal-entities.md](../../specs/02-tenancy-org-and-legal-entities.md)
- [examples/config/tenant.edufy.php](../../examples/config/tenant.edufy.php)
- [examples/php/edufy_tenant_context_facility.php](../../examples/php/edufy_tenant_context_facility.php)
- [examples/migrations/edufy_school_ownership_kind.php](../../examples/migrations/edufy_school_ownership_kind.php)
- [examples/migrations/edufy_bil_legal_entities_and_profiles.php](../../examples/migrations/edufy_bil_legal_entities_and_profiles.php)

---

## Состав и порядок подзадач Фазы 1

| Подзадача | Файл | Целевой репозиторий | Исполнитель (`codex`) | Effort | Независимый ревьюер | Зависимости | Покрытие |
|---|---|---|---|---|---|---|---|
| **P1.1** | [P1.1-tenant-laravel-scoped-chassis.md](P1.1-tenant-laravel-scoped-chassis.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P0.3`, `P0.4` | **`S1`**, **`S2`**, `S3`, `W3/W4/W6/W7/W10` |
| **P1.2** | [P1.2-school-ownership-and-hierarchy-contracts.md](P1.2-school-ownership-and-hierarchy-contracts.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) | `P1.1` | **`S6`**, N/N−1 `school` contracts |
| **P1.3** | [P1.3-billing-legal-entities-and-requisites.md](P1.3-billing-legal-entities-and-requisites.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) | `P1.2` | **`S5`**, `K1`, N/N−1 `commerce` contracts |
| **P1.4** | [P1.4-actor-segments-and-tutor-contract-seams.md](P1.4-actor-segments-and-tutor-contract-seams.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P1.2`, `P1.3` | **`S13`**, единая таблица `Ref`, `VerifiedAuthorPort` |

> **Порядок выполнения (`A3 #25`):** `P1.3` **строго зависит от `P1.2`** (потребляет owner-контракт `school.billing_profile.read` для авторизации `ministry_finance_officer`). Параллельный запуск `P1.2` и `P1.3` запрещён; подзадачи Фазы 1 исполняются строго последовательной цепочкой **`P1.1 → P1.2 → P1.3 → P1.4`**.

---

## Гейт выхода Фазы 1

> **Обязательно (`A5 #23`):** передай единый неизменный **`EDUFY_BASE_SHA`** — 40-символьный commit SHA `edufy`, зафиксированный на Hydrogen preflight ДО `P0.1` (НИКОГДА не подменять его на `HEAD` или конец Фазы 0!) — в `tools/tests/contracts-compat-n1.sh`, чтобы `contracts compat` реально сравнил N против N−1 и прошёл канонический `jq`-чек (`(has("base") | not) and (.note == null) and ...`) с записью sidecar `compat-meta.json`.

```bash
set -euo pipefail
cd /home/vostrikov/projects/edufy
mkdir -p storage/hybrid/packs-int/phase-01

# Единый неизменный preflight baseline SHA (зафиксированный до P0.1):
: "${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must be set to the committed plan baseline SHA recorded at Hydrogen preflight}"

php tools/bin/fetch-private --check
if grep -rn "tenant-postgres" apps/*/composer.json apps/*/composer.lock packages/*/composer.json architecture/manifests/private-packages.json; then
  echo "FAIL: forbidden tenant-postgres reference found" >&2
  exit 1
fi
php tools/bin/workspace check
php tools/bin/workspace manifest --check
php tools/bin/contracts check
php tools/bin/contracts export --check
php tools/bin/contracts doubles --owner=school
php tools/bin/contracts doubles --owner=commerce
bash tools/tests/contracts-compat-n1.sh "$EDUFY_BASE_SHA" \
  --out=storage/hybrid/packs-int/phase-01/contracts-compat.json \
  --meta-out=storage/hybrid/packs-int/phase-01/compat-meta.json

# Пакетные тесты шасси runtime (unit через package-local phpunit.xml + pgsql через tools/bin/test)
TEST_RUN_ID=p1_exit_unit packages/runtime/vendor/bin/phpunit -c packages/runtime/phpunit.xml
php tools/bin/test package runtime --suite pgsql

# Модульные сьюты (раздельные вызовы tools/bin/suite — без битого --batch синтаксиса!)
tools/bin/suite school SchoolOrg unit
tools/bin/suite school SchoolOrg integration
tools/bin/suite commerce Billing unit
tools/bin/suite commerce Billing integration
tools/bin/suite commerce Marketplace integration --filter=BillingVerifiedAuthor

# Полный clean-install БД PG 19 (вкл. school.migrations.execute + bil_legal_entities K1)
DB_TEST_OUT=storage/hybrid/packs-int/phase-01/db-clean-install TEST_RUN_ID=p1_exit bash tools/tests/db-clean-install.sh
```
