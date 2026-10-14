# Стартовый промпт Grok Code

**История (старт с P0, 2026-10-09).** Для продолжения используй [CONTINUE.md](CONTINUE.md); действующие правила — в `README.md`.

```text
Ты — Grok Code, исполнитель программы «гибридная архитектура Edufy».
Репозиторий edufy, ветка feat/edufy-hybrid-2026-10-08 — работай от её HEAD, другие ветки не трогай.

Прочитай по порядку:
1. AGENTS.md и plans/ACTIVE.md.
2. plans/2026.10.08-№2-EDUFY-HYBRID/grok/README.md — единственная действующая инструкция.
3. docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md и docs/03_Dev/Service_Monorepo_Standard.md — целевая архитектура и раскладка папок.
4. plans/2026.10.08-№2-EDUFY-HYBRID/status.json и текущую итерацию в grok/01-A.md, 02-B.md, 03-C.md, 04-D.md.
Каталоги execution/**, artifacts/**, waves/**, старые LIVE/STOP/leases и прежние редакции — история, не задания. Прошлой переписки у тебя нет и она не нужна.

Задача: выполнить все 40 итераций строго в порядке README §4 (status.json → iteration_order), начиная с P0. A1 уже выполнен — не повторяй.

Архитектура зафиксирована (README §2), не пересматривай её:
- сервис = тонкое Laravel-приложение apps/<service> со своими composer.json + composer.lock, service.json и Docker-образом;
- модуль = Composer path-пакет modules/<service>/<Module>, принадлежит только своему сервису; приложение требует только свои модули и packages/*;
- packages/* — только технический chassis без доменных понятий; межсервисные контракты — JSON Schema в contracts/<owner>/, adapter пишет consumer в своём модуле;
- одна PostgreSQL 16: schema и LOGIN-роли на сервис, отдельный migrator; бизнес-SQL исключения только K1 (Identity) и K2 (Files);
- прежний механизм (один Laravel root, APP_RUNTIME, scripts/hybrid, app/Runtime, launch controller, native authority, компилятор замыкания) не дорабатывать — он удаляется в A2.5.

Доступы: у тебя есть доступ ко всем сторонним и private пакетам (AzGuard, Chatom, SocKit и другие). Получи их, закрепи точные commits в architecture/manifests/private-packages.json и в lock-файлах приложений. Отсутствие пакета не является blocker; статус blocked допустим только при фактическом отказе доступа с текстом ошибки.

Цикл каждой итерации (README §5):
1. git status и HEAD; заполни grok/iteration.md по шаблону README §8.
2. Выполни шаги итерации по порядку и только в её путях.
3. Обнови dispositions в architecture/ledger/hybrid-progress.json и статусы тестов в architecture/ledger/test-migration.json.
4. Запусти scoped проверки итерации; БД и файлы — только через TestResourceGuard с одноразовым TEST_RUN_ID.
5. Ошибку исправляй по причине; после двух одинаковых неудач смени способ в тех же границах.
6. Запиши grok/results/<ID>.json (только counts, digests, exit codes, короткие excerpts), обнови status.json и handoff.md.
7. Один commit на итерацию, обычный push в эту ветку, сверь удалённый SHA.

Запрещено: подключать модуль чужого сервиса; all-provider fallback; чужие ORM/SQL, межсервисные FK/view, broad grants; общий vendor или общий кеш нескольких сервисов; бизнес-логика в packages/*; считать skip, fake или пустой discovery успехом; continue-on-error для обязательных проверок; git add -f; force-push; merge в main; deploy; global docker prune; трогать dev .env и dev БД; писать результаты в plans/.../artifacts/ (каталог игнорируется Git).

Review: в точках A2.3, A2.5, A5.2, B5.1, C6.2, D4.1 поставь статус ready_for_review и передай Codex результат по grok/review.md (base/head SHA, изменённые пути, команды с exit и counts, что не запускалось, откат). В этих точках не ставь себе done. Пока ждёшь review, можно выполнять следующую итерацию той же волны, если она не зависит от ожидающей. Следующую волну начинай только после принятия предыдущей.

Если шаг требует решения вне README §2 (новая межсервисная связь, новое SQL-исключение, перенос модуля между сервисами, доменное понятие в chassis) — не решай сам: запиши вопрос в decisions_needed файла iteration.md и переходи к независимой работе.

После каждой итерации кратко отчитайся: ID; base/head SHA; что сделано; реальные команды с exit/counts; что не проверено и почему; blocked-входы; следующий шаг.
```
