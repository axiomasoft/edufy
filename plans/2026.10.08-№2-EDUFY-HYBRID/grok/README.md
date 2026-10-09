# Передача разработки Grok Bot

Дата: 2026-10-09. Это текущая исполнительная инструкция для **всего остатка
гибридной программы**, а не предложение заново исследовать архитектуру.
Codex в этой передаче готовит план и очищает материалы; реализацию делает Grok,
независимую проверку его результата — Codex. Публикация продукта не входит в задание.

## Откуда продолжать

Рабочая ветка: `feat/edufy-hybrid-2026-10-08`. Последний код до этой передачи:
`1362f225` (A2 incomplete). Используй HEAD ветки с этим документом; не переключайся
на старый commit и не создавай заново FOUNDATION. В свежем клоне исходная папка
может быть любой: абсолютные пути старых отчётов не являются входами.

Чтение при старте: `AGENTS.md` → `plans/ACTIVE.md` → этот файл →
`../status.json` → нужная итерация. Нормативные протоколы: `../contracts.md`,
поправки V1–V7: `../architecture-verification.md`. По конкретному владельцу читай
его `Modules/<Domain>/CONTEXT.md` и реальные файлы из ledger. Исторические
`execution/cheap-models`, LIVE/lease/checkpoint и STOP документы не назначают задачи.

| Уже сохранено в коде | Что этим **не** закрыто |
|---|---|
| A1: карта 21 модуля / 15 профилей, data/code ledger, FOUNDATION crosswalk, budgets | Runtime и межсервисное поведение |
| Закрытый kernel, `packages/contracts`, `app/Runtime`, selected providers/registries | Полный bootstrap всех профилей |
| Runtime source-record/callback guards, owner guards, builder-derived DI | Полнота source consumers и реальные бизнес-адаптеры |
| Native CLI output и независимый fresh repeat; сохранены digest/record/review | Доступность image на машине Grok, FPM/server и продуктовые сценарии |
| Compiler finite family join и analysis cache — WIP | Independent acceptance, direct/staged/reused на полном stage |
| Launch controller и каталог 56 пар | `REVIEWED_RELEASE = None`, запуск пока закрыт |

Фактическая приёмка A2 на входе: **0/15 source closures, 0/15 конечных artifacts,
0/56 process pairs, 0/112 cold/cached boots**. A3–D4 ещё не реализованы.
Число assertions, размер scan и успешный синтетический кейс эти числа не меняют.

## Фиксированные решения

1. Один monorepo и один Laravel root. Доменные реализации остаются в
   `Modules/<Domain>/`; не копируй Laravel по `apps/` и не переноси домены в kernel.
2. Точная карта владельцев/ролей — `architecture/manifests/profiles.json` и
   `modules.json`: 14 владельцев + admin BFF, 21 модуль, 56 process compositions.
   Country/ministry/school/club — экземпляры, не deployment profiles.
3. `APP_RUNTIME` + `APP_PROCESS` выбирают закрытую композицию. Чужой executable
   source физически отсутствует в конечном artifact; autoload guard дополняет это.
4. Одна PostgreSQL 16: schema и runtime LOGIN каждого владельца, отдельный
   migrator. Runtime не получает DDL/чужой CRUD/SELECT/role escalation.
5. Внутри сервиса — локальные Contracts; между сервисами — versioned HTTP и
   PostgreSQL events. Никаких foreign ORM/provider callbacks и broad SQL views.
6. Только два бизнес-SQL исключения: K1 — Identity canonical reference,
   K2 — Files atomic binding. Они имеют одного владельца реализации.
7. Government владеет jurisdiction; school projection не авторизует доступ.
   School suppresses aggregates до передачи, Government не читает school PII.
8. Outbox/inbox/audit записываются локально с бизнес-изменением. Per-consumer
   retries/fence/recipient pinning; внешние email/LLM не объявляются exactly-once.
9. Commerce владеет ledger и денежными блокировками; AI работает через durable
   intent/reserve/capture/release/status. Сеть и LLM выполняются вне SQL locks.
10. Mandatory prescreen предшествует exposure; optional AI не блокирует crisis.
    Library/Tutoring остаются честными каркасами, University не создаётся.
11. API/schema, реальные grants и поддержанные N/N+1 версии ограничивают
    независимый release. Общая PostgreSQL остаётся общей точкой восстановления.
12. RabbitMQ/Kafka/Kubernetes, новый продукт и переписывание UI не добавляются.
    Существующие use cases получают transport boundary; admin показывает capabilities.

## Итерации и порядок

| Документ | Итерации | Итог |
|---|---|---|
| [01-A.md](01-A.md) | P0, A2.1–A2.5, A3.1–A3.2, A4.1–A4.2, A5.1–A5.2 | Bootstrap, DB, runner, wire/CI всех владельцев |
| [02-B.md](02-B.md) | B1.1–B1.2, B2.1–B2.2, B3.1–B3.2, B4.1–B4.2, B5.1 | Общие владельцы и надёжные протоколы |
| [03-C.md](03-C.md) | C1.1–C1.2, C2.1–C2.2, C3.1–C3.2, C4.1–C4.3, C5.1–C5.2, C6.1–C6.2 | Реальные продуктовые сценарии |
| [04-D.md](04-D.md) | D1.1, D2.1–D2.2, D3.1–D3.2, D4.1 | Изоляция, отказы, релизы и восстановление |
| [wire.md](wire.md) | Применяется с A5 | Единый формат границ, ошибок и операций |
| [review.md](review.md) | После launch implementation и каждой волны | Задание независимому reviewer |
| [commands.md](commands.md) | При исполнении | Существующие CLI и целевые интерфейсы runner |

Всего **40 итераций**. Выполняй A/B/D по порядку таблицы и внутри документов;
точный порядок C указан в начале `03-C.md`, чтобы Moderation появился до
integration acceptance Content/Community.
Начни с P0; A1 не выполняй повторно. Переход к следующей волне — после проверки
предыдущей Codex. Для launch есть существующий независимый gate A2.2:
подготовь код/проверки для review, не выставляй себе `independently_accepted`.
Пока review ожидается, можно закрывать source/provider часть A2.3.
Blocked SocKit не мешает независимым C6/D проверкам остальных профилей,
но не разрешает GREEN зависимым сценариям или программе целиком.

## Один и тот же рабочий цикл для каждой итерации

1. Запиши ID, исходный Git SHA, разрешённые пути, выбранные ledger IDs и
   зависимости в **один** `iteration.md` в этой папке. Это текущий отчёт,
   не новый журнал на каждый запуск. Сохрани посторонние worktree changes.
2. Реализуй перечисленные шаги в указанном порядке. Новые файлы размещай в
   существующих слоях owning module; exact basename выбирай по его паттернам.
   Новый adapter принадлежит consumer, API/schema — owner. Меняй только
   перечисленные владельцы/общие технические файлы, необходимые данному шагу.
3. Обработай **все** относящиеся к итерации ledger записи, включая dynamic/SQL,
   а не только пример класса. Исторический ledger A1 — baseline: не меняй его
   хеши ради PASS. Веди dispositions по ID в `architecture/ledger/hybrid-progress.json`
   (создать с A5): `local`, `api`, `event`, `K1`, `K2`, `removed`, `blocked`;
   для каждой — actual source, contract version, test path и причина.
   Новая найденная связь получает ID/owner/срез; неизвестная связь — ошибка CI.
4. Запусти scoped проверки из итерации. Перед SQL/files mutation используй
   `Tests/Support/TestResourceGuard.php`: одноразовый target и `TEST_RUN_ID`.
   Нулевой discovery, skip, fake и лаборатория не дают business/integration PASS.
5. При конкретной ошибке исправь причину и повтори затронутый check. Не делай
   новые detail/recheck/re-review пакеты и не запускай неизменённую полную matrix.
   После двух одинаковых неудач зафиксируй точную причину и выбери иной способ
   реализации в этих границах; внешний недоступный input назови `blocked`.
6. Обнови `iteration.md`, slices в `../status.json`, текущий handoff и readiness
   затронутых profiles. До независимого review результат — `ready_for_review`,
   после него — `done`; не записывай вычисленные по плану counts как actual.
   Review gate ставится в перечисленных точках `review.md`, не после каждого
   локального commit: внутри волны продолжай ready независимую итерацию.
7. Отдельный commit на итерацию, push обычным fast-forward в рабочую ветку.
   Сверь удалённый SHA. В PR/отчёте дай ID, поведение, реальные команды/results,
   непроверенное и rollback. Не force-push, не merge/deploy без отдельного поручения.

## Чистота и переносимость

Тяжёлые прошлые source trees, apt indexes, native exports, stdout и локальный
scratch удалены. Сохранённый [индекс](retained-inputs.json) перечисляет небольшие
fixtures/records, которые ещё читает код; [очистка](cleanup.json) даёт объём и границы.
Предыдущие отчёты описывают историю: отсутствующий старый raw путь не требуется
восстанавливать. Их ссылки не являются обещанием наличия всех сырых байтов в HEAD.

Все **новые** generated stages, vendor snapshots, Docker/OCI/cache и scan output
пиши только в ignored `storage/hybrid/<iteration>-<run-id>/`. До первых запусков
исправь legacy evidence defaults в P0. В Git — код, план, схемы и компактные
results: не более 1 MiB на новый result-файл, 10 MiB суммарно на итерацию.
Не обходи ignore через `git add -f`. Не сохраняй распакованный индекс/stdout;
сохраняй digest, count и небольшой error excerpt. Докажи нужное поведение один
раз; исходник и test command важнее копии всех исходников в отчёте.

Docker удаляется только по exact IDs/labels этой итерации. Не делай global prune,
не меняй default builder. Local `.env`, `Insiders` и соседние проекты не являются
источниками контекста; секреты берутся из предоставленного окружения/CI и не
попадают в Git/логи. Нет доступа к private package — назови package/ref и gate,
продолжай независимую работу; не заменяй package самодельной production копией.

## Связь с исходными требованиями

Исходный материал — `audits/2026-10-08-audit-1.md` (27 разделов). Его оценка и
принятые поправки — `../evidence.md`; нормативна редакция 3 основного плана.
Примеры путей/YAML и Government-only rollout из аудита не создают второй канон.

| Разделы аудита | Исполнение |
|---|---|
| 1–6: исходники, уровни, карта, kernel, repo | A1 уже сделан; P0/A2; `profiles/modules/kernel` manifests |
| 7: providers/caches/lifecycle | A2.1–A2.5, D3.1 |
| 8: ownership/DB/atomicity | A3, B1–B3, D2 |
| 9: Government | C1.2, C2.1–C2.2 |
| 10: School/Academy и будущие домены | C1/C3; University вне scope |
| 11: Docker/network/images | P0, A2.2/A2.5, D3 |
| 12: API/events/local | A5, B1, `wire.md`, все C |
| 13–15: transport/outbox/ordering | B1; PostgreSQL, RabbitMQ отложен осознанно |
| 16: auth/tenant | B2, A3, D2.1 |
| 17–18: admin/workers/scheduler | C6.2, B1/B5/C2/C4/C5, D3.2 |
| 19: нагрузка | существующие budgets A1, D2.2 |
| 20: migrations/releases/rollback | A3, D3/D4 |
| 21: Files/Notifications/Billing/AI | B3/B5/C4 |
| 22–24: разработка/CI/агенты | A4/A5, D1, этот workflow и `review.md` |
| 25–27: этапы/готовность/проверка связей | вся A–D, ledger, D4, review |

33 FOUNDATION obligations — `architecture/manifests/foundation-crosswalk.json`;
их исторические статусы не переписываются. Семь V-поправок закрываются только
проверками своих срезов. Конечный результат — разработка одного модуля без всей
платформы, отдельный запуск/релиз владельцев и доказанные существующие сценарии.
