# Фаза 0 — Апгрейд окружения (PHP 8.6 + Node 26.13.1 + PostgreSQL 19) и фундамент `Packman 0.1.2`

**Цель фазы:** привести `edufy` и все 11 локальных пакетных репозиториев Axioma к единому воспроизводимому рантайму **PHP 8.6 + Node 26.13.1 + PostgreSQL 19 + Laravel 13 + `axiomasoft/packman` `0.1.2` + `brick/math ^1.0`**, закрыть все инфраструктурные гейты (`fetch-private` с локальным зеркалом, транзитивное замыкание `new-service`, allowlist `composer.lock` в `isolation`, запрет авто-миграций `S21` в рантайме и upstream-провайдерах, N−1 база для `contracts compat`) до начала интеграции бизнес-пакетов.

**Опорные материалы:**
- [specs/01-runtime-packman-and-workspace.md](../../specs/01-runtime-packman-and-workspace.md)
- [examples/manifests/private-packages.target.json](../../examples/manifests/private-packages.target.json)

---

## Состав и порядок подзадач Фазы 0

| Подзадача | Файл | Целевые репозитории | Исполнитель (`codex`) | Effort | Независимый ревьюер | Зависимости | Покрытие |
|---|---|---|---|---|---|---|---|
| **P0.1** | [P0.1-php86-runtime-and-docker.md](P0.1-php86-runtime-and-docker.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) | `—` | PHP 8.6, Node 26.13.1, `ext-sodium`, `W1–W11` |
| **P0.2** | [P0.2-pg19-docker-and-clean-install.md](P0.2-pg19-docker-and-clean-install.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P0.1` | **`S3`**, PG 19, `C1–C15`, `V1–V6`, `K1`/`K2` |
| **P0.3** | [P0.3-packman-and-private-pins-governance.md](P0.3-packman-and-private-pins-governance.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P0.2` | **`S21`**, `Packman 0.1.2`, `W4/W6/W7/W10`, `contracts compat` |
| **P0.4** | [P0.4-upstream-php86-and-brick-math-alignment.md](P0.4-upstream-php86-and-brick-math-alignment.md) | `tenant`, `vaulter`, `vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`, `tariffler`, `tariffler-E3.1`, `chatom`, `sockit`, `commerz` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) | `P0.3` | PHP 8.6, PG 19, `brick/math ^1.0`, upstream **`S21`** |

> **Порядок выполнения в Фазе 0 (`P0.3 → P0.4`):** `P0.4` **строго зависит от `P0.3`** (параллельное выполнение `P0.3` и `P0.4` запрещено): `P0.4` валидирует обновлённые PHP `<8.7` / `brick/math ^1.0` / upstream `S21` ветки (включая две раздельные compat-ветки worktree `tariffler`: `chore/php86-pg19-compat-e2` и `chore/php86-pg19-compat-e3`) через правила управления `tools/bin/fetch-private`, транзитивного `tools/bin/new-service` и схемы `architecture/manifests/private-packages.json`, введённые в `P0.3`. Внутри Фазы 0 все 4 подзадачи выполняются последовательно: **`P0.1 → P0.2 → P0.3 → P0.4`**.

---

## Гейт выхода Фазы 0

Все логи прогонов складываются в `storage/hybrid/packs-int/phase-00/`. Каждая команда ниже должна завершиться с `exit 0`:

```bash
set -euo pipefail
cd /home/vostrikov/projects/edufy
mkdir -p storage/hybrid/packs-int/phase-00

docker build --target runtime -t edufy/tools:local -f docker/php/Dockerfile .
docker build --target development -t edufy/dev:local -f docker/php/Dockerfile .
docker run --rm edufy/tools:local php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 6 ? 0 : 1);'
docker run --rm edufy/dev:local node -e 'const [a,b,c]=process.versions.node.split(".").map(Number); if (a<26||(a===26&&b<13)||(a===26&&b===13&&c<1)) process.exit(1);'

php tools/bin/compose-prod --check
php tools/bin/compose-prod --check --files
php tools/bin/new-service --check
EDUFY_PRIVATE_LOCAL_ROOT=/home/vostrikov/projects/packages EDUFY_PRIVATE_OFFLINE=1 php tools/bin/fetch-private --only=packman
php tools/bin/fetch-private --check
bash tools/tests/fetch-private-negatives.sh
php tools/bin/workspace check
php tools/bin/workspace manifest --check
bash tools/tests/lock-branch-independence.sh
DB_TEST_OUT=storage/hybrid/packs-int/phase-00/db-clean-install TEST_RUN_ID=p0_exit bash tools/tests/db-clean-install.sh
bash tools/tests/compose-prod-hardening.sh
TEST_RUN_ID=p0_exit packages/runtime/vendor/bin/phpunit -c packages/runtime/phpunit.xml --filter=PackmanAutoMigrationsDisabledTest
```

Дополнительно для выхода из Фазы 0:
1. Все 11 sibling-репозиториев из `P0.4` имеют чистый git commit, прошли валидацию, статический анализ и тесты на **PHP 8.6 + PostgreSQL 19**, и их 40-символьные SHA зафиксированы в отчёте `P0.4`.
2. Совместная dry-run установка `commerz + billium + tariffler + packman 0.1.2 + brick/math 1.0.x` на PHP 8.6 прошла без `--ignore-platform-reqs`.
3. Все 4 подзадачи (`P0.1`–`P0.4`) получили независимый `PASS` от назначенного ревьюера (`reviewer != executor`).
