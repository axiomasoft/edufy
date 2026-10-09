# Передача разработки Grok Code — 2026-10-09, редакция 4

Текущая инструкция: [grok/README.md](grok/README.md). Ветка
`feat/edufy-hybrid-2026-10-08`. Реализует Grok, проверяет Codex.

## Что изменилось в редакции 4

По указанию владельца («микросервисы в одном репозитории без
переиспользования кода, `apps/` и модули отдельно») механизм изоляции заменён
[ADR-006](../../docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md):
15 тонких Laravel-приложений `apps/<service>` с собственными Composer-графами и
образами, модули — пакеты `modules/<service>/<Module>`, chassis — `packages/*`,
межсервисные схемы — `contracts/`. Переиспользуемый шаблон для других проектов:
[Service_Monorepo_Standard](../../docs/03_Dev/Service_Monorepo_Standard.md).
Карта 14 владельцев + admin, одна PostgreSQL со schema/ролями, K1/K2,
outbox/inbox, протоколы B–D и поправки V1–V7 сохранены.

## Состояние

A1 done (ownership, ledger 5697 code links/5189 межсервисных, budgets,
FOUNDATION crosswalk). Прежний A2 (один root, компилятор замыкания, launch
controller, native authority) выведен из эксплуатации: его код удаляется в
A2.5, числа 0/15 closures, 0/56 pairs, 0/112 boots — история. Новая A2 не
начата: 0/15 приложений, 0/21 модулей в `modules/`, 0/56 ролей из образов.
A3–D4 не выполнялись.

## Дальше

1. P0: tooling, legacy baseline, закрепление private пакетов. Private refs в
   `composer.lock` не проверены как commits, CI клонирует плавающие ветки.
   У Grok есть доступ ко всем сторонним/private пакетам (AzGuard, Chatom,
   SocKit): получить их, закрепить точные commits, не выдавать за blocker.
2. A2.1–A2.3: chassis-пакеты, перенос модулей, 15 приложений → review A2.3.
3. A2.4–A2.5: изоляция до 0 чужих классов, 56 ролей из образов, удаление
   legacy → review A2.5.
4. A3–A5 → review A5.2; B → review B5.1; C (Moderation первой) → review C6.2;
   D → финальное review D4.1.

## Очистка и история

Тяжёлые артефакты прежнего A2 удалены в `c144021b`
([cleanup](grok/cleanup.json)); оставшиеся 505 retained inputs читает только
legacy tooling и удаляются в A2.5. Что из прежних идей переносится, а что
отменено — [unfinished-notes](grok/unfinished-notes.md). История Git не
переписывалась; три остановленных BuildKit-контейнера не трогать.

## P0 — done (2026-10-09)

- Private sources pinned: `architecture/manifests/private-packages.json` —
  `axiomasoft/azguard-private@de09959e` (core+context, 0.3 line), `axiomasoft/chatom@2c453552`.
  Lock references `bc51b4dd…/541444cc…/73fac310…` are not commits (full fetch); per-app locks are
  regenerated in A2.3. CI now uses `php tools/bin/fetch-private` (secrets `AZGUARD_TOKEN`,
  `CHATOM_TOKEN`) instead of the floating `feat/core-morph-type` (absent on the remote).
- Tooling: `tools/composer.json`+lock (phpstan/larastan, deptrac, pint, rector,
  composer-dependency-analyser, testbench 11, opis); container `docker/compose.tools.yaml`
  (`tools`, profile `baseline` = `legacy` + disposable `pgsql`). fetch-private runs on host/CI (needs git).
- Legacy baseline (`grok/results/P0-legacy-baseline.json`): root at HEAD does not boot
  («APP_RUNTIME is required and must be explicit.»); pre-hybrid `94bae3c5`: 1826 tests,
  1785 pass (each with a missing-.env warning) / 11 fail / 30 error; 24 errors are
  `no partition of relation "notifications"` for the current date. Boot: console 182 ms, http 175 ms, 0 SQL.
- Legacy marked (`LEGACY.md` in app/Runtime, scripts/hybrid, architecture/{composition,authority};
  comment in bootstrap/runtime.php); `scripts/hybrid/artifacts.py` still refers to the renamed
  compose file — legacy, removed in A2.5.
- Open for later: SocKit repository not reachable with the provided token (C5.2).
- Next: **A2.1** (chassis packages kernel/runtime/testing).
