---
parent: "[[Edufy]]"
type: adr
tags: [edufy, adr, architecture, monorepo, services, composer, postgresql]
created: 2026-10-09
status: accepted
supersedes-part-of: ADR-005 (механизм композиции и сборки)
---

> Частично заменён [ADR-007](ADR-007_service_cells_target_architecture.md) в части состава сервисов: 13 приложений; academy сливается со school (Clubs), learning — с content (Tutoring).

# ADR-006: сервисы как отдельные Laravel-приложения `apps/` над модулями-пакетами

## Статус

**Accepted — 2026-10-09.** Направление задал владелец: «микросервисная
архитектура в одном репозитории, без переиспользования кода; разные контейнеры
запускаются по-своему; `apps/<service>` и модули отдельно». Решение заменяет
**механизм композиции и сборки** из [ADR-005](ADR-005_hybrid_service_architecture.md)
(один Laravel root + `APP_RUNTIME` + собственный компилятор замыкания исходников).
Данные, протоколы, K1/K2, outbox/inbox, карта 14 владельцев + admin и поправки
V1–V7 из ADR-005 и плана №2 сохраняются. Переиспользуемый стандарт для других
проектов — [Service_Monorepo_Standard.md](../Service_Monorepo_Standard.md).

## Контекст

1. Цель плана №2: каждый из 15 сервисов (14 владельцев + admin BFF)
   разрабатывается, тестируется, запускается и выпускается отдельно; чужой
   исполняемый код **физически отсутствует** в сервисе (V1), кеши и package
   discovery не смешиваются (V2).
2. Выбранный в ADR-005 путь — один Laravel root, а состав сервиса выводится
   статическим анализом PHP-исходников и проверяется собственным launch
   controller. Фактический итог A2 на 2026-10-09: **0/15 source closures,
   0/15 artifacts, 0/56 process pairs, 0/112 boots**; ~20.9 тыс. строк
   `scripts/hybrid`, ~3.5 тыс. строк `app/Runtime`, 16.7 тыс. файлов и ≈2.4 GB
   промежуточных артефактов. Незакрытые темы (finite language families,
   analysis cache, inert runner, native authority) — признаки открытой задачи:
   доказывать замыкание динамического Laravel-кода статически.
3. Composer уже решает замыкание декларативно: autoloader приложения содержит
   только объявленные пакеты. Если у сервиса собственный `composer.json`,
   чужой модуль не попадает в его `vendor/` и classmap без явного `require`.
4. Ledger A1 остаётся точной картой работ: 5189 межсервисных ссылок, из них
   ≈3000 — технические контракты Platform (TenantContext, FSM, settings, audit,
   events, lifecycle), ≈1200 — бизнес-вызовы других владельцев, 23 — K1/K2.
5. Источники: Composer path repositories и `COMPOSER_MIRROR_PATH_REPOS`
   ([getcomposer.org/doc/05-repositories.md](https://getcomposer.org/doc/05-repositories.md));
   microservices.io — Microservice Chassis и Database per Service со
   schema-per-service на общем сервере
   ([chassis](https://microservices.io/patterns/microservice-chassis.html),
   [database-per-service](https://microservices.io/patterns/data/database-per-service.html));
   shipmonk composer-dependency-analyser (shadow dependencies), Deptrac
   (направление зависимостей).

## Решение

1. **`apps/<service>/` — 15 тонких Laravel-приложений (composition roots).**
   У каждого свои `composer.json` + `composer.lock`, `artisan`,
   `bootstrap/{app.php,providers.php}`, `config/` (только отличия),
   `public/index.php` (если есть HTTP), `service.json`, `tests/{Boot,Component}`.
   Бизнес-кода в `apps/` нет. Состав providers — явный список; discovery
   сторонних пакетов выключен (`dont-discover: ["*"]`) и включается поимённо.
2. **`modules/<service>/<Module>/` — доменные модули как Composer path-пакеты.**
   Модуль принадлежит ровно одному сервису (каталог = владелец). Он может
   требовать только модули того же сервиса и пакеты `packages/*`. Внутри
   сервиса модули общаются через `Contracts/` соседнего модуля (локальный
   PHP-вызов). PSR-4 namespaces модулей (`Journal\`, `SchoolOrg\`…) сохраняются.
3. **`packages/<name>/` — технический chassis без бизнес-правил:**
   `kernel` (IDs, Clock, scope/tenant/actor контекст, envelope, FSM/audit/
   lifecycle/settings/event интерфейсы), `runtime` (сборка приложения, health,
   `CapabilityUnavailable`, JSON-ошибки), `testing` (TestResourceGuard,
   Testbench-основа), позже `wire` (A5) и `outbox` (B1). Пакеты не зависят от
   модулей и приложений.
4. **`contracts/<producer>/` — межсервисные контракты как данные, не код:**
   JSON Schema 2020-12 операций HTTP и событий, версии `v1/`, `v2/`;
   прежняя версия заморожена до конца окна совместимости. Consumer пишет свой
   adapter/DTO внутри своего модуля. Общих PHP-пакетов бизнес-DTO между
   сервисами нет.
5. **Сборка:** один параметризованный `docker/app.Dockerfile` (`ARG SERVICE`).
   Build stage получает только `packages/`, `contracts/<service>/`,
   `modules/<service>/`, `apps/<service>/`; `composer install --no-dev
   --classmap-authoritative` с зеркалированием path-пакетов. Final stage
   содержит только `/app` сервиса. Отсутствие чужого кода обеспечено
   конструкцией и проверяется инвентаризацией образа.
6. **Процессы:** роль задаётся командой контейнера (http, worker с очередями
   сервиса, scheduler, realtime у community, console/migrate job).
   `APP_RUNTIME`/receipts/launch controller не нужны. Кеши config/routes/events
   строятся в контейнере своего сервиса, общие тома кешей запрещены.
7. **Данные — без изменений ADR-005:** одна PostgreSQL 16, schema и LOGIN-роли
   на сервис, отдельный migrator, K1 (Identity) и K2 (Files) — единственные
   бизнес-SQL исключения; outbox/inbox/audit локальны; технический транспорт
   в schema `integration`.
8. **Проверки вместо компилятора замыкания:** правила workspace (кто кого
   требует), PHPStan в контексте каждого приложения (класс чужого сервиса
   = неизвестный класс = ошибка), composer-dependency-analyser на модуль,
   Deptrac для слоёв, boot каждой роли из образа, снимок регистраций
   (routes/commands/listeners/schedules/morph/policies) против `service.json`,
   инвентаризация образа.
9. **Выводится из эксплуатации:** `app/Runtime` preflight/receipts,
   `scripts/hybrid` (compiler, launch, native authority), manifests
   `composition/activation/artifacts/launches/registrations`, `architecture/
   {composition,authority}`, root Laravel-приложение после переноса тестов.
   История Git сохраняет их; повторно не применять.

## Рассмотренные варианты

| Вариант | Итог | Почему |
|---|---|---|
| Один root + статический компилятор замыкания (ADR-005) | Отклонён | Открытая задача доказательства; 0/15 после значительной работы; инструменты не переиспользуемы |
| Один root и общий образ, только runtime guard профиля | Отклонён | V1/V2: чужой класс загружается без provider, guard — не sandbox |
| Отдельный Git-репозиторий на сервис | Отложен | Стоимость синхронизации и релизов chassis; пакетные границы позволяют разделить позже без переписывания |
| `apps/` + плоский `modules/<Module>` | Отклонён | Владение не видно в пути; правило «модуль ровно у одного сервиса» требует внешнего реестра |
| Общие PHP-пакеты контрактов между сервисами | Отклонён | Скрывают wire-несовместимость (обе стороны собираются из одного commit), противоречат требованию «без переиспользования кода» |
| Один общий `composer.lock` на все приложения | Отклонён | `vendor/` содержит всё — физической изоляции нет |

## Последствия

- V1/V2 закрываются структурно; скрытая зависимость проявляется как ошибка
  анализа или boot, а не как «доказательство» в отчёте.
- Задача агенту ограничивается `modules/<service>/<Module>/**`; проверка
  запускается в контексте одного приложения без остальной платформы.
- 15 lock-файлов: обновления автоматизируются (Dependabot/Renovate с
  несколькими каталогами) и проверяются выравниванием версий сторонних пакетов;
  расхождение — только явным исключением с причиной и сроком.
- Lock не фиксирует содержимое path-пакетов. Идентичность релиза:
  `service + Git SHA + хеш app composer.lock + digest базового образа +
  digest итогового образа`. Rollback — прежний digest.
- Переезд 21 модуля и переименование технических namespace — механическая
  работа с проверкой неизменности тестовой базы до/после.
- K1/K2 и транспорт в общей БД привязывают сервисы к одному кластеру
  PostgreSQL. Вынос сервиса в отдельную БД потребует замены этих протоколов;
  это зафиксированное ограничение, а не скрытое обещание.
- Связанные bounded результаты прежнего A2 (native authority, launch
  controller, compiler) выводятся из эксплуатации; их идеи, применимые к новой
  схеме (CapabilityUnavailable, owner guards, registration backlog), переносятся.

## Наблюдаемая приёмка

1. В корне нет `Modules/` и root Laravel-приложения; `apps/` содержит 15
   сервисов, `modules/<service>/` — все 21 модуль ровно один раз.
2. `tools/bin/workspace check` зелёный; PHPStan каждого приложения без
   неизвестных классов других сервисов.
3. Образ каждого сервиса содержит только разрешённые пакеты; 56 ролей
   стартуют из образов в production-режиме, регистрации совпадают с `service.json`.
4. Задача «только Journal» выполняется и проверяется без установки и запуска
   других сервисов.

Реализация и обязательные проверки: [Service_Monorepo_Standard](../Service_Monorepo_Standard.md),
[Test_Strategy](../Test_Strategy.md) и [Agent_Task_Envelope](../Agent_Task_Envelope.md).
Актуальную работу выбирают через общий `plans/ACTIVE.md`; этот ADR не зависит
от существования конкретного временного плана. Независимая изоляция, полный
затронутый checkpoint и исходные нагрузка/образы/восстановление требуют своего
доказательства; завершение реорганизации файлов не закрывает их.
