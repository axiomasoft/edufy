# E17 — hosted CI gate (Q01)

- Дата: 2026-09-21T09:10Z (локальная сессия Composer 2.5, audit-handoff)
- HEAD PR: `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (совпадает с локальным `git rev-parse HEAD` на момент push)
- Product producer (committed): `8af4a433d8dc184d9deaf2128570882c71b85e85` (`8af4a43`)
- Ветка: `feat/edufy-core` → base **`main`** (default branch repo)
- Локальный dirty: **148** paths (`git status --short`); product delta vs HEAD ~**81** files under `Modules/`, `tests/`, `deptrac.yaml`, `docs/03_Dev/design/19_MODULE_MAP.md` — **не в PR**

## Решение владельца: commit перед CI

| Вариант | Статус сессии | Примечание |
|---|---|---|
| **A. PR только на закоммиченный snapshot** (`8f2ac44`) | **Выполнено** (push + PR) | Hosted CI проверяет **не** uncommitted E17-repair / P16.12 / clock-fix |
| **B. Commit(ы) dirty scope, затем push + обновить PR** | **Рекомендуется после первого CI-сигнала** | Локальные gates 0 failed снимались на dirty tree; владелец: «на усмотрение агента» — **не коммитить в этой сессии** без отдельной фразы «сделай commit» |

Held hashes (Guard не менялся в сессии): TenantSqlGuard `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3`; EnsureTaskPartitions `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804`; AiCoreSchemaTest `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2`.

## Pull request

| Поле | Значение |
|---|---|
| URL | https://github.com/axiomasoft/edufy/pull/13 |
| Номер | **#13** |
| State | **OPEN** |
| `headRefOid` | `8f2ac44c698fda429e30b03eabecdfc3164f9f31` |
| Remote до push | `origin/feat/edufy-core` был `08a5994…`; push `08a5994..8f2ac44` |

Команды:

```sh
git push -u origin feat/edufy-core   # exit 0
gh pr create --base main --head feat/edufy-core  # → PR #13
```

## Workflow runs (первый триггер PR)

### Tests (обязательный gate Q01)

| Поле | Значение |
|---|---|
| Workflow | **Tests** (`.github/workflows/tests.yml`) |
| Run URL | https://github.com/axiomasoft/edufy/actions/runs/35576304149 |
| Trigger | `pull_request` на PR #13 |
| Итог run | **FAIL** (инфраструктура, не PHPUnit) |
| Jobs | `PHP 8.4`, `PHP 8.5` (matrix) |

| Check / job | Status | Conclusion | Доказательство |
|---|---|---|---|
| PHP 8.5 | completed | **failure** | Job не стартовал: billing |
| PHP 8.4 | completed | **cancelled** | Strategy canceled после fail 8.5 |

Annotation (GitHub Actions):

> The job was not started because recent account payments have failed or your spending limit needs to be increased. Please check the 'Billing & plans' section in your settings

**Вердикт Q01 hosted CI:** **BLOCKED** (billing / spending limit). Это **не** локальный PASS и **не** FAIL продукта на раннере — тесты **не выполнялись**.

Ожидаемые check names при успешном billing: `PHP 8.4`, `PHP 8.5` (workflow **Tests**). Шаги внутри job: AzGuard/Chatom vendoring → `composer install` → `php artisan test` → Deptrac/PHPStan/Pint (`continue-on-error: true`).

### Pull Requests (вспомогательный)

| Run URL | Итог |
|---|---|
| https://github.com/axiomasoft/edufy/actions/runs/35576305229 | **FAIL** (`pull_request_target`, jobs `uneditable / …`) |

Не заменяет gate **Tests** для Q01.

## Сводка PASS/FAIL/NOT_RUN

| Gate | Итог |
|---|---|
| PR создан | **PASS** |
| Push `feat/edufy-core` @ `8f2ac44` | **PASS** |
| Hosted **Tests** (PHP 8.4/8.5) | **BLOCKED** (billing) |
| Q01 → PASS | **нет** (CI не зелёный на SHA PR) |
| E17 VERIFIED | **запрещён** (CI + REOPENED owners) |

## Next

1. Владелец: **Billing & plans** org `axiomasoft` / `academici` — восстановить Actions minutes; **Re-run all jobs** на run `35576304149` или закрыть/обновить PR после fix.
2. Политика (владелец «на усмотрение»): **сначала** re-run **Tests** на `8f2ac44` после billing; если FAIL по продукту — scoped commit (вариант B) + push + новый CI run; не маскировать локальный dirty PASS.
3. После зелёного **Tests** на том же `headRefOid` (или новом SHA после commit): обновить этот файл + `final-report.md` Q01; E17 остаётся IN_PROGRESS до политики VERIFIED.
