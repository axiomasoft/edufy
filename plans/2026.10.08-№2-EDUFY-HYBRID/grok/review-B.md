# Пакет ревью — волна B (B5.1 / конец B), по `grok/review.md`

- **Волна:** B (B1.1–B5.1). Статус: `ready_for_review`. Grok себе `done` не ставит.
- **Base:** `896636926a1db6b4d29dec668ce252b00165eb22` (родитель B5.1). Волна B начинается с base B1.1 `5e3fd1f3ab98269d91f652695a16c3f47efd3865`.
- **Head:** `5957c02274846f6ea7ab4217268a841d1b4e4d76` (`status.json` → `iterations.B5.1.head`).
- Факты по итерациям: `grok/results/<ID>.json`, `grok/iteration.md`, `handoff.md`.
- Codex в сессии B5.1 не запускался. Красный GitHub Actions на draft PR #14 (биллинг) не ставит B5.1 в `blocked`.

## 1. Что проверять на конце B

| Тема | Где | Последний локальный факт |
|---|---|---|
| Fencing, fan-out, replay транспорта | B1.1, B1.2 | delivery-fence 20/0 (`b12fence2`); outbox-transport 8/8; db-clean-install 36/36 |
| Identity и K1 | B2.1, B2.2 | principal integration 33/188; `k1b22c` 15/0; canonical application/integration 12/73 |
| Files и K2, одна connection, rollback | B3.1, B3.2 | `k2-binding.sh` `b32bind5` 19/0; Files application/integration 14/100 |
| Settings, audit, lifecycle | B4.1, B4.2 | application `b42suite` 98/0; owner checks Files/Identity/School/Notifications без skip |
| Неопределённый исход внешней доставки | B5.1 | Notifications application `b51app6` 15/15, deferred 9; Identity contacts `b51id` 2/2 |

Команды и counts — в `grok/results/<ID>.json`. Self-claimed PASS не является приёмкой.

## 2. B5.1 — изменённые пути

`modules/notifications/Notifications`, `modules/identity/Identity`, адаптеры `HttpNotificationIntent` в Journal, Contingent и Clubs, `contracts/notifications/http/v1` (`intents.submit`), `contracts/identity/http/v1` (`contacts.resolve`), `apps/notifications` (composer, service.json, catalog), `apps/academy/service.json`, ledger и capabilities.

Схемы: submit теперь требует `purpose_version`, `recipient_ids` и `delivery_key`. Ответ contacts различает active/merged и missing/revoked и не содержит профиля. Оба разрыва черновика сняты waiver `breaking_changes` итерации B5.1. `contracts compat` против HEAD до правки: breaking 0, waived 10.

## 3. Не выполнено

- GitHub Actions и образы сервисов не запускались.
- `tools/bin/db verify` и container-sweep не запускались.
- Полные сьюты Identity, Journal, Clubs и Contingent не запускались. Фильтры: ContactResolve 2/2, AppendOnlyConsent 5/5, три адаптера по 1/1.
- Девять файлов уведомлений по-прежнему строят модели чужого сервиса и не исполнялись (ledger: pending C1.1, C1.2, C2.1, C3.1). Они не считаются пройденными.
- Dev-БД не менялась. Проект `edufy-k1b22a` и база `edufy_clean_k1clean2` не использовались.

## 4. Откат

`git revert` коммита B5.1. `down()` миграции внешних intent не снимает таблицу, пока в ней есть pending, submitting, confirmed, uncertain или operator_needed. Откат кода не отменяет уже подтверждённую отправку и не возвращает такую строку в новую отправку.

## 5. Результат ревью

Заполняет Codex: `accepted` / `needs_changes` / `blocked` и предел проверки — в `iteration.md`, `status.json`, `handoff.md`. Проверка точки B5.1 по review.md §6 идёт на свежем clone и ссылается на зелёный GitHub Actions `ci-gate`. Зелёного run нет: это внешний биллинг PR #14, не дефект этого коммита.
