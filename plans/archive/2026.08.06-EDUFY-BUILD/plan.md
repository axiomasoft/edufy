# План

## 0. Meta

| Поле | Значение |
|:--|:--|
| Plan ID | 2026.08.06-EDUFY-BUILD |
| Title | Edufy v2 — ревизия дизайн-канона по 114 находкам аудита, greenfield-сброс legacy и сквозная реализация 12 волн мега-портала одним планом |
| Document Type | Executable Master Plan |
| Authoring Model | post-audit remainder D250: Codex / gpt-5.6-sol/high (provider turn observed; exact Task invocation absent, no journal mutation); P7.4 D248: Codex / gpt-5.6-sol/high (provider-thread-state, owner-authorized scoped design); P7.2 D246: Codex / gpt-5.6-sol/high (provider-thread-state, owner-approved scoped design); remainder D245: Codex / gpt-6-astra (Task mapping unavailable; no product execution); исходный дизайн: frontier/high (opus); аудит готовности и исправления 2026-09-12: Codex / GPT-6, механические ссылки: gpt-5.6-sol/high; roadmap D236: gpt-5.6-sol/high (provider-thread-state); roadmap D237 от 2026-09-13: gpt-5.6-sol/high (provider-thread-state) |
| Repository | `~/projects/edufy` (Laravel 13 / PHP 8.3, **PostgreSQL 16**, AzGuard RBAC, Reverb) |
| Database | **PostgreSQL 16** — минимальная и целевая версия, запинена D190. Основание: `docker/postgres/Dockerfile`:6 (`postgres:16-alpine`). Механизмы, на которые опирается план и которые версия обязана покрывать: декларативное партиционирование (P0.4), `EXCLUDE USING gist` и темпоральные ключи (P0.6/F-23/F-26/F-27), `UNIQUE NULLS NOT DISTINCT` (**PG ≥15**, P0.6/F-27), advisory-локи (P3.3), `SERIALIZABLE` (P0.5/P9.2). Прод/стенд ниже 16 = стоп-фактор миграций, а не «настройка». RAG:— (repo-grounded: `docker/postgres/Dockerfile`:6) |
| Related Packages | azguard-core (RBAC) · statecraft (FSM) · SocKit (соцсеть) · Chatom (мессенджер) · ModKit (модерация) · AgenTools (AI-seam) · Loqum (голос) · ControLLM · Tariffler (биллинг) · `deptrac/deptrac` (`qossmic/deptrac` abandoned — D23) · ~~pestphp/pest-plugin-arch~~ (**НЕ подключается — вердикт P0.14(д)/D205**) · corex (**в периметр плана не берётся — вердикт P0.14(б)/D202; OQ-8 остаётся владельцу, `P1` не блокирует**) |
| Execution Mode | dependency-first (remaining P7–P16, D245; historical phase-first preserved) |
| Target Operator Classes | implementation (exec волн) · economy (LOW-срезы, recon) · frontier (ревизия канона, инварианты, безопасность, аудиты) |
| Approval Owner | Dmitry Vostrikov |
| Home | repo:~/projects/edufy/plans |
| visibility | private |
| supersedes | EDUFY-2 (🟢 Done → `plans/archive/EDUFY-2/`), 2026.07.12-EDUFY-SCHOOL (🟡, 0 items исполнено → поглощён) |
| Paused By | — |
| Design Passes | 3/3 — кросс-репо (Edufy ↔ FlexCRM) + ядро экосистемы (канон 21 модуля, схема ~140 таблиц) + высокая неопределённость брифа (8 открытых вопросов владельца) → SKILL §5 даёт N=3. Прогон 1 ✅ (вид сверху + P0). Прогон 2 ✅ (детализация ядра: P1 ✅, P2 ✅, P3 ✅, P4 ✅, P5 ✅, P6 ✅, P7 ✅). Прогон 3 🟡 (детализация P8–P14: **P8 ✅**, **P9 ✅**, **P10 ✅**, **P11 ✅**, **P12 ✅**, **P13 ✅**, **P14 ✅** — все **16** фаз детализированы, включая **P15**, заведённую D187 в заходе доработки по аудиту) + остался режим `finish` (сквозной reconcile, DoR-свип, сборка `roadmap.md`) — **выполнен 2026-08-07 (v0.16.0)**; три захода доработки по аудиту дизайна — v0.17.0 (13 находок RED), v0.18.0 (11 находок RED) и мехпатч заходa 3 внутри v0.18.0 (8 находок, вердикт ATTENTION; AUDIT-CAP — четвёртый заход не гоняется) |
| Layout | v2 |
<!-- migration-version: 0.18.0 -->

## 1. Context

Edufy v2 — мега-портал школьного образования (электронный журнал, AI-разгрузка учителя,
коммуникации, министерский контур, маркетплейс репетиторов). Дизайн-волна `EDUFY-2`
(🟢 Done, 2026-07-11) произвела полный канон: 19 спек, ADR модульной архитектуры, 13
доменных проходов DP, 21 FSM-спека, research R-00..R-08, БД-спека на ~140 таблиц с
реестром инвариантов 1–102. Реализация была нарезана на 8 планов-потомков, из которых
bootstrap'нут один (`2026.07.12-EDUFY-SCHOOL`, 0 items исполнено).

Этот план заменяет всю конструкцию одним живым планом (бриф §4/D2): 8 потомков сливаются,
фазы = волны. Перед нарезкой волн выполняется **ревизия канона** (бриф §4/D3) по
adversarial-аудиту `findings/canon-revision-audit.md` — 114 находок (24 Blocker · 68 Major
· 20 Minor · 2 Nit), маршрутизация которых по items — `research/01-audit-triage.md`.

Одновременно принят **greenfield-сброс** (бриф §4/D1): legacy июньского MVP (`app/**` —
185 файлов, `database/migrations/**` — 57 миграций, старые тесты) удаляется, продакшна и
данных нет. Это снимает целый пласт канона, написанного ради совместимости с as-is:
additive-only дисциплину, реестр 56 as-is-таблиц, backfill-спеку, deprecated-поля.

Канон EDUFY-2 — **нормативный вход, а не черновик** (бриф §2): он правится точечно по
якорям аудита и никогда не переписывается «своими словами». Сохранность 156 файлов канона
защищена машинным гейтом `scripts/check-carry-forward.sh`.

Отдельный вход — **FlexCRM** (READ-ONLY, бриф §6): работающие практики модульности,
контрактов и доменных событий берутся оттуда готовыми, **пять расхождений экосистемы**
закрываются явными вердиктами (четыре названы брифом §6, пятое — enforcement-инструментарий —
вскрыто разведкой; вердикты (а)–(д) сдаёт P0.14).

**Периметр плана — данные, домен и инварианты, но НЕ презентационный слой (D189).**
Проектирование и реализация HTTP-API (маршруты, контроллеры, ресурсы, публичные политики) и
UI **вне периметра**: единственная HTTP-поверхность плана — входящий вебхук платёжного
провайдера (P9). Это следствие приоритета владельца от 2026-08-06 («сейчас — только на уровне
базы данных»), распространённого на весь презентационный слой. Адресат — план-преемник,
bootstrap которого предписан по закрытии волновых фаз; нормативным входом для него служит
отревизованная в P0.16 `docs/03_Dev/API_Endpoints (Edufy).md`. Каталог `Presentation/` в модулях
скаффолдится (P1.2) и остаётся пустым — это заявленная граница, а не забытая работа.

**Отложенные долги канона разведены на два носителя (D186/D187).** Расхождения, чей предмет уже
зафиксирован разведкой и D-логом, чинит `P0.15` ДО волн (56 позиций, реестр в его ТЗ; D186 + D193 + D222).
Расхождения,
чей вход есть Completion Notes item'а волны, физически не существуют в момент закрытия фазы P0 —
их берёт **фаза P15 «вторая ревизия канона»** после P14 (16 записей).

## 2. Execution Rules

- Один item за раз; статус — 6 канонических строк байт-в-байт; обновляется В ПЛАНЕ до
  завершения работы.
- **⛔ Анти-переделка (бриф §2, D5):** канон правится по якорю, не переписывается. Перед
  созданием ЛЮБОГО нового документа проверить `docs/03_Dev/design/**` (нормативный канон
  ПОСЛЕ P0.1), `docs/03_Dev/**`, `plans/archive/EDUFY-2/20_research/**`,
  `plans/archive/EDUFY-2/findings/**`, FlexCRM. **До закрытия P0.1** те же материалы лежат по
  до-переносным путям `plans/EDUFY-2/root/10_design/**` · `plans/EDUFY-2/20_research/**` ·
  `plans/EDUFY-2/findings/**` — карта соответствия и два исключения зеркала: D183.
  Есть готовое — переиспользовать/дополнить дельтой с пометкой источника. Поле
  `Deliverables` каждого документо-производящего item'а обязано назвать: **что
  переиспользовано и что действительно ново**. Дублирование существующего = дефект item'а.
- **Гейт сохранности (бриф §3, D6):** `bash scripts/check-carry-forward.sh` — обязателен в
  `Validation` каждого item'а, двигающего файлы, и при закрытии каждой фазы. `MISSING` →
  красный стоп + восстановление из git; пересборка манифеста — только после GREEN.
- **Оговорка аудита:** `PLAUSIBLE` = «судьи не сошлись» (упал 1 судья из 3), НЕ
  «подтверждено». Item, забирающий `PLAUSIBLE`-находку, перепроверяет факт сам ДО правки
  и пишет вердикт в Completion Notes.
- **Commit-гейт закрытия:** 🟢/🟠 не ставить без коммита диффа item'а (Conventional Commits
  ru). **Никогда `git add -A`** — репо несёт посторонние docs-sync файлы; коммит только
  явными путями `Files` item'а.
- **SSOT планов — репо** (`~/projects/edufy/plans/`); `~/Vaults/Brain/05-Projects/01-Products/Edufy/plans/`
  — зеркало, правке не подлежит.
- **FlexCRM — read-only:** правка чужого проекта/пакета запрещена; предложение — только
  через `package-contribution-protocol`, обратный поток фиксируется в handoff.
- Внешние факты (регуляторика, версии стандартов, возможности пакетов) — только RAG с
  URL и датой; без источника — `[UNVERIFIED]`.
- План разошёлся с кодом/каноном → НЕ импровизировать, эскалировать (`plan-protocol` §10).
- **⚠ Переадресация отложенных долгов (D186).** В телах D-записей D39, D44, D50, D58, D67, D68,
  D74, D85, D95, D97, D134, D138, D144, D145, D157, D171 стоит форма «расхождение фиксируется в
  Completion Notes `<Pn.m>` и уходит долгом/входом **P0.15**». Адресат переназначен: эти
  шестнадцать записей читаются как **«уходит входом P15»** — фаза P0 закрывается ДО старта P1,
  и вход, производимый волной, физически не существует в момент исполнения P0.15. Тела D-записей
  D39…D171 **не переписываются** (append-only провенанс, `plan-protocol` §3): носитель
  переадресации — D186, читатель — эта строка. Исполнитель волны пишет долг в Completion Notes
  своего item'а КАК ПРЕДПИСАНО его ТЗ; менять формулировку в ТЗ он не обязан и не должен.
- **⛔ Производные проекции канона не правятся (D183/D194).** Шесть docs-файлов собраны синком
  2026-07-08 консолидацией нескольких спек с потерей текста и по P0.1 п.10 несут строку-заголовок
  «производная проекция»: `Agent_Design.md` (источник `design/07..10`), `Content_Engine.md`
  (`design/13/14/15`), `Security_Design.md` (`design/04_ACCESS_MODEL`), `BRD (Edufy).md`
  (`design/05_CAPABILITY_MAP`), `Eval_Design.md` (`design/11_EVAL_SAFETY`),
  `docs/02_Workflow/MVP и Roadmap.md` (`design/30_roadmap/01_IMPL_ROADMAP`). Долг, чей якорь
  указывает на проекцию, ИСПОЛНЯЕТСЯ ПРАВКОЙ ИСТОЧНИКА; ни один из шести путей не входит в `Files`
  items плана. Приведение проекций в соответствие источнику — долг docs-слоя после архивации плана.
- После закрытия item/фазы — перезаписать `handoff.md` целиком.
- **Приоритет владельца по AI-контуру (D32):** волны, касающиеся нейросетей (P8/P11/P12), кладут
  ТОЛЬКО носители данных и batch-механику (реестры, `ai_tasks`, профили обучения, привязка к
  материалам, метаданные прогонов). **Интерактив — протоколы общения в уроках/курсах, real-time
  tutor, голос, биометрия — целиком в финальной фазе P14** (trigger-gated по готовности пакетов
  Loqum и смежных). Реализовывать интерактив раньше = нарушение приоритета, а не опережение плана.
- Тексты артефактов/комментариев — русский; идентификаторы (таблицы/поля/классы) — англ.
- **Переходное правило Layout v2 (до P6):** закрытие пункта фиксируется записью в `journal.jsonl`, находкой или решением при необходимости и регенерацией видов; поля исхода в файле ТЗ запрещены и ловятся линтером.

### Готовность разработки — уточнение D235 от 2026-09-12

Перед item фиксируется исходный dirty-worktree. Требование «вне Files чисто» означает
отсутствие новых изменений исполнителя вне scope, не удаление чужих исходных правок.
Нельзя автоматически stage/commit чужие изменения, даже если они мешают проверке;
пересекающийся существенный конфликт — отдельный gate владельца.

Эти правила уточняют оставшиеся items P1.2–P15.3. Они не переоткрывают P0/P1.1 и не
меняют их исторические результаты. Аудит и проверяемые причины правок:
`findings/execution-readiness-2026-09-12.md`. При конфликте с прежним исследованием или
формулировкой будущего item применяется D235 и обновлённая спецификация item.

**Последовательность.** P1.2 — каркас и автозагрузка; P1.3 — проверки границ И безопасная
тестовая обвязка; P1.4 — tenancy, реестр ступеней, настройки и аудит; P1.5 — outbox/inbox;
P1.6 — полный seed и проверка фундамента. Затем каждая волна поставляет связанный срез:
таблица и модель → фабрика и ограничения БД → контракт и реализация сценария → проверка
инвариантов на этом сценарии. Проверки новых ограничений не откладываются до последнего
item фазы; заключительный item сводит покрытие. Порядок фаз и исключения P13/P14 — roadmap.

**Таблица и Laravel-модель.** Для каждой создаваемой доменной таблицы owner-item сдаёт
миграцию, модель в `Modules/<Owner>/src/Domain/Models`, точное имя таблицы, key type,
UUIDv7/identity по канону, timestamps, casts дат/enum/JSON/денег, фабрику с явной
привязкой и тест сохранения/чтения. Модели не объявляются `readonly`; правило readonly
относится к stateless Actions/Services/DTO. Денежные значения не проходят через float.
Внутримодульные Eloquent relations допустимы; чужая модель или Builder не пересекают
Contracts — передаются ID и типизированные DTO. Read-порты для списков предусматривают
batch-запрос, чтобы вызывающий код не делал один запрос на каждую строку.

**Составной PK партиций.** Схему не подгонять под `$primaryKey = ['id', 'created_at']`:
штатный Eloquent этого не поддерживает. Партиционные носители имеют модель для чтения,
casts и tenancy-проверки; запись/изменение/удаление выполняет repository владельца с
полным ключом `(id, partition_key)` и tenant-предикатом. Instance `save/update/delete`,
`find(id)`, route binding и сериализация такой модели в queued job не используются;
передаётся полный типизированный ключ. P1.4 задаёт образец на audit_log, P5.2/P8.1
повторяют его для своих партиций. Проверка: одинаковый id в разных партициях не приводит
к изменению второй строки; запрещённые instance-write пути отклоняются. Нового ORM-пакета нет.

**Миграции и зависимости.** Порядок задаётся глобально уникальными migration names,
не порядком providers. Создание целевых таблиц предшествует FK; отложенный FK имеет
producer/consumer item, файл ALTER в модуле-владельце изменяемой таблицы и проверку
физического наличия. Bootstrap-FK Platform→users/org_schools замыкает P2.2. Миграции
между модулями используют замороженные SQL-имена и значения CHECK из версии миграции:
импорт живого enum или чужой Eloquent-модели недопустим. Это проектное уточнение общего
навыка database, необходимое для DAG и воспроизводимого replay исторических миграций.
Изменение enum делается новой миграцией; свежая установка и последовательное обновление
должны дать одинаковые ограничения. Каждый DB-item проверяет apply→rollback→apply на
изолированной БД; `--pretend` не заменяет выполнение PostgreSQL DDL.

**Runtime/CI.** На 2026-09-12 composer.lock содержит Laravel 13.24.0, Pest 5.0.4,
PHPUnit 13.2.6 и runtime Symfony 8.1.2 (PHP ≥8.4.1); lane PHP 8.3 в tests.yml
не удовлетворяет lock. P1.3 согласует composer.json, lock, образ и CI, проверяет
check-platform-reqs с dev-зависимостями на каждой заявленной lane. Не обходить
ошибку через ignore-platform-reqs. D205 запрещает прямое применение pest-plugin-arch
как enforcement-инструмента, а не его транзитивное присутствие в Pest 5.

**Тестовый вход.** P1.3 создаёт `make test-artisan ARGS="..."`: выбирает testing connection
явно, проверяет фактическое имя БД `_test` и testing storage ДО boot/DDL. Только этот вход
используется для `migrate:fresh`, `migrate:rollback`, seed и иных DB-команд Validation.
Старые формы `make artisan ARGS="migrate..."` в незапущенных карточках читаются как
`make test-artisan`; `--env=testing` без проверки resolved connection недостаточно.
`make test ARGS=...` передаёт аргументы PHPUnit/Pest; отсутствие выбранных тестов — отказ.
Проверки не требуют чистоты посторонних путей: сравнивается начальный и конечный diff,
посторонние изменения сохраняются. Runtime PHP сверяется по composer.lock и CI;
заявление PHP ≥8.3 у Laravel не доказывает поддержку этого PHP всеми dev-зависимостями.

**Партиционный purge (P5.4).** В PG16 DETACH CONCURRENTLY запрещён внутри transaction
block и при DEFAULT-партиции; pending detach завершается FINALIZE. При DEFAULT
планируется обычный DETACH с ограниченным lock timeout вне общего DB::transaction;
незавершённая операция и hold проверяются повторно перед DROP. Требуются негативные
тесты DEFAULT/pending detach и конкурирующих purge. Это не атомарная DDL-транзакция
с Laravel outbox; журнал шага и повторяемость покрывают разрыв между DDL и записью статуса.
Источник: [PostgreSQL 16 ALTER TABLE](https://www.postgresql.org/docs/16/sql-altertable.html).

**Tenancy и длительные процессы.** TenantContext регистрируется scoped; отсутствие
контекста не означает доступ ко всем школам. Платформенный режим задаётся явно.
Job получает ID контекста, восстанавливает его до запросов и очищает в finally; relay,
scheduler и цикл школ не держат tenant в singleton/static. P1.4 и P2.4 проверяют A→B→без
контекста в одном worker, включая исключение в A; защита распространяется на read И write,
raw queries и транзитивные школьные носители. Scope обходится лишь через поимённый allowlist.

**Рабочие процессы и масштаб.** Owner-item сразу регистрирует свои команды/jobs в
scheduler, задаёт размер пачки, retry owner и timeout, проверяет восстановление после сбоя.
P1.5 владеет relay, P3.3 — материализацией, P5.3–P5.5 — digest/retention/erasure,
P8.3 — sweep задач, P9.4/P9.6 — billing jobs, P10.7/P13.3 — проекциями.
Нет `all()/get()` на неограниченном наборе, глобальной блокировки всех школ или сетевого
вызова под долгой DB-транзакцией. Для изменяемого набора — keyset/chunkById по стабильному
ключу; для горячего запроса — индекс и EXPLAIN на воспроизводимой фикстуре, с указанными
объёмом/числом запросов, без требования запретить любой seq scan. Параллельные writes
проверяются двумя реальными соединениями и барьером, а не двумя последовательными вызовами.
Операционные SLO, backup/restore и 10× нагрузка остаются release-gate G9 и обязательством
преемника: этот план не объявляет эксплуатационную готовность без измерений.

**Внешние гейты.** OQ с готовым fail-closed поведением не блокируют несвязанные с ними
срезы. Реальный пакет/юридическое решение/счёт не заменяется фейком для снятия release-gate.
P10.9 требует фактической совместимости Chatom и пина (OQ-26); P13/P14 требуют своих
owner-gates. Отсутствие ответа не считается решением пропустить. P15.3 передаёт преемнику
каждый остаток с owner, входом, критерием закрытия и гейтом, включая API/UI и G9.

RAG:✅ 2026-09-12: [Eloquent composite keys](https://laravel.com/docs/13.x/eloquent#composite-primary-keys),
[scoped bindings](https://laravel.com/docs/13.x/container#binding-scoped-singletons),
[PostgreSQL 16 partition constraints](https://www.postgresql.org/docs/16/ddl-partitioning.html#DDL-PARTITIONING-DECLARATIVE-LIMITATIONS).
Конкретная раскладка адаптеров/проверок — инженерное решение D235, не утверждение документации Laravel.

### Остаток после аудита реализованного кода — D245, 2026-09-15

P0–P6 сохраняют историю. Восемь находок уже исправлены пакетами 1/2; P7.1 частично
готов. Ремонты P16 исполняются перед адресованными потребителями, независимые items
не ждут всей P16. Обязательный вход остатка — `decisions/D245-remainder-after-implemented-audit.md`;
карта 26 находок и причин зависимостей — `research/19-remainder-after-implemented-audit.md`.
Следующий пакет P16.1; после design продукт здесь не исполняется.

### Согласование P7.2 — D246, 2026-09-15

Посекционный FSM-22/club_staff_id, independent membership/approval, mandatory
approved D84 и finite owner APIs/events/Files/DAG уточнены по явному согласию
владельца. Решение: decisions/D246-club-vetting-contract.md. Producer P16.5 GREEN;
реальные P10 drivers остаются default-deny. Этот design продукт не исполняет.

### Согласование P7.4 — D248, 2026-09-15

Владелец разрешил уточнить existing P7.4 без нового item: только Contracts-ребро
Clubs→Journal в нормативной карте P0.9/Deptrac, typed Journal read и supporting
Timetable owner read, tenant-safe scoped binding, школьная attendance Policy на
Identity SchoolMembershipReader и негативные тесты. Решение:
`decisions/D248-club-journal-attendance-boundaries.md`. D89 режимы/default и слепые
зоны, D246 canLead и separate admin fallback сохранены. P0/P3/P4/P16 не реопенятся;
правки product owner-путей выполняет отдельный P7.4 plan-run, design их не исполняет.

### Предохранители остатка после аудита исполнения — D250, 2026-09-21

Аудит `audits/2026-09-19-execution/` и его ремонты показали повторяемые классы
дефектов, которые нельзя оставлять только финальному P15: ложный GREEN при `Risky`/
ненулевом exit, неполный discovery, synthetic success, прямые foreign Model/SQL,
неатомарный owner write, потеря effective-date истории, guard после побочного эффекта и
неподключённый production path. Для P13.4–P16.16 действует обязательное решение
`decisions/D250-post-audit-remainder-guardrails.md`; оно дополняет `Validation` item'ов.

| Остаток | Обязательная дельта приёмки D250 |
|:--|:--|
| P13.4 | Реконсиляция существующего commit/evidence через Task lifecycle; реальные enrollment owner-facts, immutable historical snapshot, запрет synthetic source и ненулевого exit. |
| P13.5 | Effective-date юрисдикция M1→M2, deny до SQL, past snapshot unchanged, negative detector ritual, Government consumer family + Unit/Arch/static. |
| P13.6–P13.7 | DB constraints и duplicate races; только owner Contracts; три FSM атомарны с audit/outbox; real `PrescreenPort` registration; unknown/default deny; approve/resubmit/relist concurrency. |
| P13.8–P13.9 | Ledger/payment/recording idempotency и two-connection races; consent/sanction/parenthood до money/network/recording; реальные Files/Payments bindings; late attach/hold/purge и historical participant границы. |
| P13.10 | Полная ветка Marketplace + Government regression, Feature discovery с 0 failed/risky и exit 0, Unit/Arch/Pint/PHPStan/Deptrac strict; NOT_RUN не PASS. |
| P14.1–P14.4 | Миграционный round-trip; real `AgentRunner` output без factory/reflection/synthetic success; cost/residency/consent preflight до provider; FSM/outbox/concurrency и production registration. |
| P14.5–P14.7 | Unknown consent/age/residency = deny; tenant/consent/cross-border guard до SQL/network; crisis persist до ответа; один owner write path; worker A→B→no-context. |
| P14.8 | Полный discovered Feature + сквозной сценарий на production bindings/fake drivers с честным классом evidence; 0 failed/risky, exit 0, strict static/architecture. |
| P15.1–P15.3 | Только проверяемые snapshot-carriers: audit E17, terminal item evidence, generated views owning tool; любой stale/NOT_RUN/BLOCKED остаётся поимённым остатком и запрещает archive GREEN. |
| P16.10–P16.16 | Не переобъявлять результаты аудита автоматически: formal reconciliation по владельцам; P16.15 доказывает discovery/zero-risky, P16.16 связывает full local gates и отдельный hosted-CI carrier с одним SHA. |

Минимальный per-item порядок: isolation preflight → targeted acceptance → изменённая
producer/consumer семья → Unit/Arch → Pint/PHPStan/Deptrac strict → для P13.10/P14.8/
P16.16 полный Feature. Успех — только при exit 0 и нуле failed/risky; skipped/missing
discovery/blocked external gate отражаются буквально. Full Feature не повторяется после
каждого малого item, если релевантные inputs не менялись; фазовый gate всегда живой.

## 3. Routing

Отклонения от SSOT-матрицы `plan-protocol` §9. Историческая раскладка до D245 — items **шестнадцати фаз**
(P0–P15): диапазон-строк-черновиков в таблице не осталось, детализация завершена
2026-08-07 (заход 7 прогона 3; заход доработки по аудиту дизайна добавил P0.16 и фазу P15).

**Историческая раскладка 112 items (до добавления P16); через `task:plan-exec` идут пять items** — `P0.1`, `P1.1`, `P1.2`, `P1.6`, `P2.1`
(единственные с `implementation/medium`); остальные 107 — `Exec = manual` (деривация SKILL §9:
`effort > medium`), то есть `task:plan-run` под моделью/effort текущей сессии. Распределение тиров:
`implementation/high` **57** · `frontier/high` **50** · `implementation/medium` **5** = 112 строк
(якорь — коммит доработки v0.17.0; счёт воспроизводится подсчётом значений колонки
`Model class/effort` в таблице ниже, дублей `Items` нет).

| Batch | Items | Model class/effort | Exec | Review | Почему |
|:--|:--|:--|:--|:--|:--|
| solo | P0.1 | implementation/medium | plan-exec | full | Механика планов по чёткой спеке (архив/синк/поглощение); тир не поднимаем — решений нет. Review `full`: двигаются 156 файлов канона под гейтом сохранности |
| B1 | P0.2 | frontier/high | manual | full | Снос нормативного as-is-слоя БД-спеки — открытое design-решение «что теперь норма»; effort high+ MANDATORY (конфликтующие требования) |
| B1 | P0.3 | frontier/high | manual | full | PK-конвенция и контракт пагинации замерзают на весь портал — необратимая цена ошибки |
| solo | P0.4 | implementation/high | manual | full | Директивы аудита прескриптивны (партиционный ключ/индексы названы), новых архитектурных решений нет → implementation; effort high — гранулярность партиций и retention-ключи |
| solo | P0.5 | frontier/high | manual | full | Финансовая целостность (балансовый гейт, сериализация ledger) — high-stakes по SKILL §7 |
| solo | P0.6 | frontier/high | manual | full | ON DELETE ~80 таблиц + носитель возрастных инвариантов — ядро схемы, ошибка стирает юр-значимую историю |
| B2 | P0.7 | frontier/high | manual | full | Новые доменные носители (ГИА/аттестаты/приказы/справки) — целина, готовой спеки нет |
| B2 | P0.8 | frontier/high | manual | full | То же: профильные группы/ИУП/схемы периодов — доменные решения без опоры |
| solo | P0.9 | frontier/high | manual | full | Контракт доменных событий — несущая ячейка всех 21 модуля, замерзает как публичная поверхность |
| solo | P0.10 | frontier/high | manual | full | Мультитенантность — единственный сквозной инвариант; иерархия `set_` переопределяет резолвер, который читают все волны |
| solo | P0.11 | frontier/high | manual | full | Enforcement-реестр инвариантов — канон, которому следуют все фазы; effort high+ MANDATORY (инварианты) |
| solo | P0.12 | frontier/high | manual | full | Детская безопасность + изоляция контуров: самая дорогая точка утечки (pre-mortem P2/D10 EDUFY-2) |
| solo | P0.13 | frontier/high | manual | full | Юр-позиции: внешние факты по RAG-лестнице, необратимая цена (штрафы/блокировки), часть — решения владельца |
| solo | P0.14 | frontier/high | manual | full | Кросс-репо вердикты (namespace / `corex` / события / именование) — ядро экосистемы |
| solo | P0.15 | frontier/high | manual | full | Пересборка roadmap = сквозной синтез итогов всей фазы плюс исполнение реестра адресатов класса A (56 позиций, D186 + D193 + D222) |
| solo | P0.16 | implementation/high | manual | full | Ревизия API-спеки: правки прескриптивны (снять утверждения о реализованности, свести с вердиктами P0.3/P0.6), новых архитектурных решений нет → implementation; effort high — конфликтующие требования (внешний контракт пагинации против keyset-вердикта) и заявление периметра, замерзающее как вход плана-преемника. **Исполняется ПЕРЕД P0.15** (D189) |
| solo | P1.1 | implementation/medium | plan-exec | full | Снос по пофайловому периметру (`research/04` §1, D19) — решений нет, восстановимо из git; Review `full`: работа деструктивная и соседствует с зонами гейта сохранности |
| solo | P1.2 | implementation/medium | plan-exec | full | Скаффолд 21 модуля по готовому ADR и карте; единственная развилка (папка) закрыта вердиктом P0.14(а), namespace не меняется ни при каком исходе. **Батч B3 распущен D191:** `Exec` и effort с P1.3 несовместимы (критерий SKILL §9 «совместимые Model/effort и Exec» не выполняется) |
| solo | P1.3 | implementation/high | manual | full | Инструмент задан вердиктом P0.14(д), новых решений нет; effort high — 42 слоя, ruleset по DAG и негатив-проверка каждого гейта (вакуумно-зелёный гейт — класс дефекта FlexCRM §7 п.6). `Exec = manual` — деривация SKILL §9: `effort > medium` → `manual` (исправлено D31). **Solo (D191 → D236):** отдельный invocation после P1.2; смена route проверяется до старта, контекст продолжения выбирает continuity reducer |
| solo | P1.4 | frontier/high | manual | full | Platform-ядро: tenancy — единственный сквозной инвариант, кэш резолвера читают все 21 модуля, аудит-контур юр-значим; цена ошибки сквозная и тихая (утечка через границу школы) |
| solo | P1.5 | frontier/high | manual | full | Семантика at-least-once: outbox/relay/DLQ/идемпотентность — дефекты доставки молчаливы, а шина событий замерзает как публичная поверхность всех модулей (F-48 Blocker) |
| solo | P1.6 | implementation/medium | plan-exec | full | Обвязка и сид по готовому реестру ключей канона; решений нет, расхождение с каноном эскалируется, а не решается item'ом |
| solo | P2.1 | implementation/medium | plan-exec | full | Прескриптивная схема орг-ядра по §1/§2/§3.1 канона, новых решений нет; Review `full` — таблицы несут `school_id` и обязаны получить tenancy-скоуп при создании |
| solo | P2.2 | implementation/high | manual | full | Формы ключей и ограничений пришли вердиктами P0.3/P0.6 (прескриптивно → implementation), но effort high+ MANDATORY: конфликтующие требования (re-enrollment × единственность активного), точный DDL partial-unique и `ON DELETE` юр-значимых сущностей |
| solo | P2.3 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера задан enforcement-реестром P0.11 → тир implementation. Негатив-ритуал на каждом индексном инварианте |
| solo | P2.4 | frontier/high | manual | full | Мультитенантность и школьный контекст — единственный сквозной инвариант; цена ошибки необратима и тиха (межшкольная утечка ПДн несовершеннолетних); форма резолвера контекста и отказа — открытое design-решение |
| solo | P2.5 | frontier/high | manual | full | Единственный write-путь к членствам + доменное событие зачисления замерзает как публичная поверхность (потребители — P5/P10/P13); границы FSM-01 (D27) требуют решений на стыке модулей |
| solo | P2.6 | implementation/high | manual | full | Правила консентов прескриптивны (DP-01 + OQ-10 «как есть»), новых архитектурных решений нет → implementation; effort high — юр-значимая семантика «последнего согласия» и точка расширения возрастного порога при открытом OQ-3 |
| solo | P3.1 | implementation/high | manual | full | Предусловия волны прескриптивны (состав `edu_disciplines`/`idt_class_subjects` — §1 канона, форма учебной группы — вердикт P0.8) → implementation; effort high — CHECK «класс XOR поток» замерзает на трёх таблицах, а модуль-владелец приходит гейтом (отсутствие = эскалация). `Exec = manual` — деривация SKILL §9 (`effort > medium`); P3.2 зависит от terminal-результата этого item, поэтому B4 недопустим |
| solo | P3.2 | implementation/high | manual | full | Состав `sch_`-таблиц задан §3.2 дословно, признак замещения — вердиктом P0.8/F-44 → implementation; effort high+ MANDATORY: конфликтующие требования (`class_id NOT NULL` канона × межклассовый поток F-39), денорм `school_id` под инв. 7 и точный DDL CHECK/индексов; исполняется после terminal-результата P3.1 |
| solo | P3.3 | frontier/high | manual | full | Материализация — открытое design-решение на стыке двух модулей и двух волн (D36: таблица `Journal` создаётся в фазе `Timetable`, запись через write-фасад); цена ошибки тихая и юр-значимая — затёртая `held`-сессия стирает основание оценок и посещаемости |
| solo | P3.4 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм приходит enforcement-реестром P0.11, форма предиката — вердиктом P0.8/F-42 → тир implementation. Негатив-ритуал и детектор-запрос на каждом номере |
| solo | P4.1 | implementation/high | manual | full | Состав таблиц — §3.3/§1/§2 канона дословно, формы ключей и индексов — вердикты P0.3/P0.4/P0.6 (прескриптивно → implementation); effort high — точный DDL восьми таблиц, минимальная целевая редакция снесённого носителя заданий (D41), денорм `school_id` (D42) и ключи цепочки коррекции в первичной миграции. `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| solo | P4.2 | frontier/high | manual | full | Расширение write-фасада `Journal\Contracts` замерзает как публичная поверхность (потребители — P5 рассылка, P10 витрина через read-политику видимости D48), а append-only-семантика оценки юр-значима и необратима: затёртая история оценок не восстанавливается. Открытые design-решения на стыке модулей → frontier |
| solo | P4.3 | implementation/high | manual | full | Формула, числовой контрольный вектор и инварианты 21–24 пришли каноном дословно (DP-03 §2.3), предикат агрегации закрыт D44 → implementation; effort high+ MANDATORY: конфликтующие требования (инв. 23 по класс-членствам × межклассовый поток D35) и ветвление расчёта по типу шкалы |
| solo | P4.4 | implementation/high | manual | full | Форма эпизода отсутствия приходит вердиктом P0.7/F-38 (прескриптивно → implementation); effort high — семантика ретро-применения, приоритета источников и обратного применения не выводится из формы носителя |
| solo | P4.5 | implementation/high | manual | full | FSM сдачи и контракт стыка с AI зафиксированы каноном дословно (DP-03 §2.1/§2.2), правило деградации закрыто D47 → implementation; effort high — атомарность инв. 20 и три ветки режима без исполнителя AI-контура |
| solo | P4.6 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм приходит enforcement-реестром P0.11 → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере |
| solo | P5.1 | implementation/high | manual | full | Состав `att_files` прескриптивен §3.8, индексы и guard-признак — директива P0.4/F-13, правила привязки/видимости/скана закрыты D55–D58 → implementation; effort high — точный DDL, реестр морф-целей, порт видимости носителя и deny-by-default машина скана не выводятся из формы таблицы |
| solo | P5.2 | implementation/high | manual | full | Формы `notifications`/`ntf_preferences` и партиции/индекс пришли §3.9 + вердиктом P0.4 (прескриптивно → implementation); effort high+ MANDATORY: конфликтующие требования (инв. 54 «структурно» × квалификация канона «в коде» × трансграничный канал для crisis) и точный DDL CHECK'а |
| solo | P5.3 | implementation/high | manual | full | Маршрутизация и sequence дайджеста заданы DP-08 §2.1 и составом событий закрытых фаз → implementation; effort high — идемпотентность инв. 58, детерминированный джиттер и обязательный вызов read-политики D48: дефекты доставки молчаливы |
| solo | P5.4 | frontier/high | manual | full | Необратимое удаление ПДн несовершеннолетних: ошибка стирает то, что не восстанавливается, либо тихо не чистит вовсе (F-13). Разделение tombstone/detach-drop и реестр обработчиков — открытые design-решения на стыке всех волн; effort high+ MANDATORY (конфликтующие требования: юр-пол × школьная настройка) |
| solo | P5.5 | frontier/high | manual | full | Право на забвение: контракт обхода контуров замерзает как публичная поверхность всех будущих волн, а пропущенный контур обнаруживается в разбирательстве, а не в тесте (F-92); прямое противоречие канона «каскад vs инв. 55» решается вердиктом фазы |
| solo | P5.6 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера приходит enforcement-реестром P0.11 → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере и на безномерных правилах С-10/С-4 |
| solo | P6.1 | frontier/high | manual | full | Фундамент восьми процессов: публичная поверхность write-пути членств и рантайм машин замерзают для всех переходов портала; форма исключения tenancy и состав контракта — открытые design-решения; effort high+ MANDATORY (декомпозиция + инварианты) |
| solo | P6.2 | implementation/high | manual | full | Состав носителей приходит вердиктом P0.7 (прескриптивно → implementation); effort high — юр-значимые документы об образовании, аудируемая выгрузка личного дела и жёсткий гейт с легальным исходом «под-scope снят вердиктом» |
| solo | P6.3 | implementation/high | manual | full | Топология, Guard, Policy и Action заданы FSM-04/FSM-05 дословно → implementation; effort high+ MANDATORY: конфликтующие требования (два носителя состояния `expelled`, терминал `reassigned` против `completed`) и два гейта владения (карта P0.9, контракт носителя подгрупп P3) |
| solo | P6.4 | frontier/high | manual | full | Легальное переходное двойное членство ломает enforcement инв. 91 (F-75), а самый нагруженный Action фазы затрагивает контуры трёх будущих фаз: граница «событие против синхронного write» и честность AC — открытые решения на стыке модулей; цена ошибки юр-значима и тиха (потерянное/задвоенное членство) |
| solo | P6.5 | implementation/high | manual | full | Три спеки прескриптивны, ветка условного перевода приходит вердиктом P0.7 → implementation; effort high+ MANDATORY: конфликтующие требования (close+open `leave.return` против partial-unique, невыразимый Guard `graduate`, batch-rollover тем же ребром) |
| solo | P6.6 | frontier/high | manual | full | Допуск взрослого к детям: обе зависимости приходят фазой P10, поэтому форма портов и безопасных дефолтов — открытое design-решение, а машина становится образцом, который тиражирует P7 (F-86); ошибка необратима и тиха |
| solo | P6.7 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера приходит enforcement-реестром P0.11, редакция инв. 91 — вердиктом F-75 → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере |
| solo | P7.1 | implementation/high | manual | full | Состав шести таблиц — §3.15 канона дословно, формы ключей и CHECK приходят вердиктами P0.6/P0.12 (прескриптивно → implementation); effort high+ MANDATORY: конфликтующие требования (close+open × partial-unique на `is_active`, CHECK-связка двух носителей состояния), денорм `school_id` и правило видимости «школа ∨ NULL». `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| solo | P7.2 | frontier/high | manual | full | Допуск взрослого к детям: форма собственного носителя верификации, переиспользование портов и граница «тиражировать образец vs абстрагировать» — открытые design-решения на стыке модулей; ошибка необратима и тиха (непроверенный руководитель с ПДн чужих детей, F-86 `[Blocker]`) |
| solo | P7.3 | implementation/high | manual | full | Рёбра, Guard, Policy и AC — FSM-06 дословно, форма носителя родительской отмашки — вердикт P0.12 → implementation; effort high+ MANDATORY: конфликтующие требования (fail-closed возрастной предикат × самозапись, судьбы школьных секций событием × неприкосновенность внешкольных) |
| solo | P7.4 | implementation/high | manual | full | Контракт материализации прескриптивен (P3.3 + инв. 88), форма темпорального ключа — вердикт P0.6/F-23 → implementation; effort high — идемпотентность на реальном календаре, межмодульные typed read/bindings и attendance Policy по конечному D248, честная unknown/mode матрица и проверка Contracts DAG |
| solo | P7.5 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера приходит enforcement-реестром P0.11 → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере, два номера — линтеры периметра |
| solo | P8.1 | implementation/high | manual | full | Составы таблиц прескриптивны §3.10 дословно, формы партиций/payload/резервационной записи приходят вердиктами P0.4/P0.5, ключи и CHECK — P0.6/P0.11 → implementation; effort high+ MANDATORY: конфликтующие требования (партиционирование `ai_tasks` × partial-unique инв. 40, H-2) и точный DDL девяти носителей с отложенными FK. `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| solo | P8.2 | frontier/high | manual | full | Контракт регистрации агента замерзает как публичная поверхность всех модулей-потребителей (Journal, Moderation, Social, ContentStudio, Tutoring), а autonomy через `set_` идёт ПРОТИВ явного отрицательного вердикта канона (H-3) — открытое design-решение на стыке модулей |
| solo | P8.3 | frontier/high | manual | full | `AgentRunner` — единственная поверхность запуска для пяти будущих волн (замерзает публично); форма деградации денежного плеча до P9, LLM-порт при разошедшемся радаре и метеринг без пакета — открытые design-решения; effort high+ MANDATORY (декомпозиция + инварианты 40–48) |
| solo | P8.4 | implementation/high | manual | full | Контракт стыка задан DP-03 §2.2 дословно, инверсия записи закрыта D98, атомарность — инв. 20/42 каноном → implementation; effort high — межмодульная транзакция «переход прогона + INSERT оценки» и три режима ключа не выводятся из формы контракта |
| solo | P8.5 | frontier/high | manual | full | Кризис-контур ребёнка: маршрут собран из трёх документов канона и нигде не существует целиком, форма read-событий по Sensitive-PII (F-87) — открытое решение; цена ошибки необратима и тиха (пропущенный сигнал) |
| solo | P8.6 | frontier/high | manual | full | Необратимое удаление и утечка person-level ПДн несовершеннолетнего: столбца person-level AI-артефактов в каскадной матрице нет вовсе (F-92), периметр изоляции дыряв на префиксах (F-90) — открытые design-решения; effort high+ MANDATORY (конфликтующие требования: юр-пол × школьная настройка) |
| solo | P8.7 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера приходит enforcement-реестром P0.11, редакция инв. 78 — вердиктом F-76 → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере |
| solo | P9.1 | implementation/high | manual | full | Составы четырёх таблиц — §3.11 канона дословно, ключи и CHECK приходят вердиктами P0.3/P0.5/P0.6 (прескриптивно → implementation); effort high+ MANDATORY: конфликтующие требования (директива F-24 `unique` × `external_id` nullable для `bank_transfer`/`manual`) и точный DDL семи носителей с двумя отложенными FK. `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| solo | P9.2 | frontier/high | manual | full | Механизм сериализации проводок приходит из ТРЁХ несогласованных источников (DP-07 §2.1 · директива F-6 · вердикт P0.5) — открытое design-решение; цена ошибки необратима и признана самим каноном невосстановимой (разрыв цепочки = SEV, инв. 53 запрещает починку); ledger замерзает как публичная поверхность денег всех волн |
| solo | P9.3 | frontier/high | manual | full | Прямое противоречие нормативных текстов: директива F-5 требует TTL для `awaiting_confirmation`, инв. 43 его запрещает, и фаза P8 исполнила инв. 43 — форма разрешения (что именно истекает) есть design-решение на стыке двух фаз; item снимает релизный гейт прод-выката AI-контура |
| solo | P9.4 | implementation/high | manual | full | Механика reset/rollover/plan-change прескриптивна (DP-07 §2.2 дословно, инв. 47/49/50), носитель закрыт вердиктом D109 → implementation; effort high — восстановление грант-контура на снятом пакете (H-1) и точный порядок операций в reset-транзакции |
| solo | P9.5 | frontier/high | manual | full | Внешняя денежная граница: повторная нотификация провайдера создаёт вторую покупку необратимо (F-24), инварианта возврата в каноне нет вовсе (H-7), а граница «свой контур vs `BillKit`» открыта (OQ-21); `bil_invoices`/`bil_payments` замерзают как поверхность, переиспользуемая P13 без дельты |
| solo | P9.6 | implementation/high | manual | full | Уравнения A/B и тест-план T-1…T-4 заданы DP-07 §2.5 дословно, разложение детекторов по владению закрыто D112 → implementation; effort high+ MANDATORY: конфликтующие требования (реконсиляция трёх учётов × снятый третий учёт) и инв. 53 (запрет автопочинки) |
| solo | P9.7 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера приходит enforcement-реестром P0.11 (сегодня покрывает только 74–102 → эскалация по молчанию) → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере и на двух безномерных правилах |
| solo | P10.1 | implementation/high | manual | full | Составы шестнадцати таблиц — §3.4/§3.5/§3.6/§3.7/§3.13 канона дословно, ключи и CHECK приходят вердиктами P0.3/P0.4/P0.6 (прескриптивно → implementation); effort high+ MANDATORY: конфликтующие требования (волна §6 через умершие таблицы × приставная W12 под снятым гейтом) и два enum'а, чьи нормативные машины шире носителя. `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| solo | P10.2 | frontier/high | manual | full | Точка доступа взрослого к ребёнку: правила deny-by-default канон не даёт **нигде** (F-94), seed-роли вне школьного контура отсутствуют, а REST-создание канала в пакете не авторизуется вовсе — открытые design-решения; цена ошибки необратима и тиха |
| solo | P10.3 | frontier/high | manual | full | Пакета SocKit не существует как код: форма порта, граница доказуемости без драйвера и проекция floor-матрицы приватности несовершеннолетних на чужой контракт — открытые решения на стыке модулей; ошибка публикует ПДн ребёнка публично |
| solo | P10.4 | implementation/high | manual | full | Маппинг вердиктов, политика per-surface, режим «HELD без кейса» и три машины FSM-21 заданы каноном дословно, форма портов закрыта D71/D83 → implementation; effort high+ MANDATORY: конфликтующие требования (DDL `dismissed` × FSM `overturned`, fail-closed без провайдера × работоспособность школы) и запрет авто-эскалации как тестируемое свойство |
| solo | P10.5 | frontier/high | manual | full | Кризис-контур ребёнка: маршрут пересекает три модуля, форма read-событий по Sensitive-PII в каноне отсутствует (F-87) — открытое решение; цена ошибки необратима и тиха (пропущенный сигнал) |
| solo | P10.6 | implementation/high | manual | full | Топология FSM-01, шесть рёбер с Guard/Policy/Action — спека дословно, write-фасад закрыт D27 → implementation; effort high — два состояния без носителя и межмодульная граница «координатор процесса ≠ носитель факта» не выводятся из формы таблицы |
| solo | P10.7 | implementation/high | manual | full | Составы витрин и перечень источников — §3.13 и DP-08 §2.4 дословно, контракт инкрементальности задан директивой F-12, чтения закрыты D48/D112 → implementation; effort high — окно пересчёта, идемпотентность и неизменность прошлых строк доказываются числами, а не формой |
| solo | P10.8 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера приходит enforcement-реестром P0.11 (сегодня покрывает только 74–102 → эскалация по молчанию), тела инвариантов — вердиктом F-73 → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере, два линтера периметра |
| solo | P10.9 | implementation/high | manual | full | Параметры панели и типы каналов — спека дословно, состав пайплайна — код донора; новых архитектурных решений нет → implementation; effort high — вставка host-пайпов в чужой пайплайн, транзакционная граница и закрытие REST-поверхности пакета. Item закрыт внешним гейтом совместимости (D119) |
| solo | P11.1 | implementation/high | manual | full | Составы четырёх таблиц — §9.1 БД-спеки и §1 дока 13 дословно, ключи/индексы/`ON DELETE` — вердикты P0.3/P0.4/P0.6 (прескриптивно → implementation); effort high — точный DDL частичного unique публикации, конверт `content` и решение «ступень без носителя не регистрируется». `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| solo | P11.2 | frontier/high | manual | full | Reconcile директивы F-50 при отклонённом судьями fix_hint: где проходит граница «единый механизм» между `set_` и `kb_` — открытое design-решение на стыке Platform и домена; плюс изоляция контура **без** `school_id`, которую arch-тест мультитенантности не видит вовсе — цена ошибки тиха (методика школы A в выдаче школы B) |
| solo | P11.3 | frontier/high | manual | full | Юр-контур каталога: состав правообладательских фактов канон не даёт, а тезис R-08 о работодателе опровергнут внешней проверкой — открытое решение при необратимой внешней цене (претензия правообладателя); effort high+ MANDATORY (конфликтующие требования: буква инв. 59 × охраноспособность современного учебника по R-08 §a) |
| solo | P11.4 | implementation/high | manual | full | Тела инв. 61/62 и семантика версий заданы каноном дословно, контур модерации переиспользуется из P10.4 (D122) → implementation; effort high — атомарность смены версии под частичным unique и два раздельных рубежа гейта модерации не выводятся из формы таблицы |
| solo | P11.5 | frontier/high | manual | full | Person-level ПДн несовершеннолетнего + межмодульная граница: форма привязки профиля к материалу и владение путём записи — открытые решения на стыке AiCore/ContentStudio; периметр изоляции уже один раз оказался дыряв на префиксах (F-90), ошибка необратима и тиха |
| solo | P11.6 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера приходит enforcement-реестром P0.11 (сегодня покрывает только 74–102 → эскалация по молчанию) → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере |
| solo | P12.1 | implementation/high | manual | full | Составы десяти таблиц — `Content_Engine.md` §1 / `14_CONTENT_PIPELINE.md` §1 дословно, ключи/индексы/`ON DELETE` — вердикты P0.3/P0.4/P0.6 (прескриптивно → implementation); effort high — разрыв циклической FK двухфазной записью, порядок миграций и отложенный FK `video_ref` не выводятся из формы таблиц. `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| solo | P12.2 | frontier/high | manual | full | Носителей возрастной категории, AI-маркировки и журнала генераций в каноне НЕТ вовсе (W11-3), при том что roadmap четырежды считает их существующими — форма носителя есть открытое design-решение при необратимой внешней цене (436-ФЗ + доказательство творческого вклада); effort high+ MANDATORY (конфликтующие требования: манифест как снимок × партиционированный `ai_tasks` со своим retention) |
| solo | P12.3 | frontier/high | manual | full | Стык права и архитектуры: критерий data-residency канон не несёт ни в одной форме (W11-4), а цена ошибки внешняя и денежная (штраф за нарушение локализации 1–6 / 6–18 млн ₽); граница «архитектурный критерий здесь vs полный трансграничный контур в P14» — открытое решение на стыке фаз |
| solo | P12.4 | implementation/high | manual | full | Диаграмма FSM, правило «переход не пропускает ступень», таблица `job_type → agent_code`, списание и алгоритм ротации заданы каноном дословно → implementation; effort high+ MANDATORY: конфликтующие требования (`attempt` в строке × инв. 41 «retry = новый прогон» × односоставный `ai_task_id` инв. 63) и деньги (прогон способен исчерпать бюджет школы) |
| solo | P12.5 | implementation/high | manual | full | Тела инв. 64/67 каноном дословно, оба гейта-источника приходят готовыми (P11.3, P8.3) → implementation; effort high — доказуемый порядок четырёх Guard'ов, атомарность снятия манифеста и честный исход `n/a` инв. 45 не выводятся из формы ребра |
| solo | P12.6 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера приходит enforcement-реестром P0.11 (сегодня покрывает только 74–102 → эскалация по молчанию) → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере, шесть строк о незакрываемых 68–73 |
| B-GOV | P13.1 | implementation/high | manual | full | recommended: Схема WD-3 прескриптивна (§3.14 + §3 `org_` дословно), формы ключей — вердикты P0.3/P0.6 → implementation; effort high — greenfield-воссоздание двух as-is-реестров, разрыв взаимного FK `regions ↔ ministries` ALTER-миграцией, два долга плана (D25 колонки, D132 ступень) в одной волне. `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| B-GOV | P13.2 | frontier/high | manual | full | recommended: Панели `gov` и каталога permission-кейсов, на которых стоит инв. 81, **в каноне не существует** (WD-10 п.4/5) — форма поверхности допуска взрослого к данным школ есть открытое design-решение; механизма автоистечения полномочий нет при существующих колонках (F-97), а read-only-контур замерзает как публичная поверхность |
| B-GOV | P13.3 | frontier/high | manual | full | recommended: Механизма k-подавления канон не несёт вовсе (WD-1), вторичного подавления против differencing нет ни в одной формулировке, а источник витрин описан двумя взаимоисключающими способами (WD-9) — открытые решения при необратимой и тихой цене (деанонимизация ребёнка в гос-выдаче) |
| B-GOV | P13.4 | implementation/high | manual | full | recommended: Состав снапшота §3.14 дословно, источник счётчиков (`entry_basis`/`exit_basis`) назван каноном, маппинг бланка — под гейтом P0.7 → implementation; effort high+ MANDATORY: конфликтующие требования (реквизит сменившейся редакции формы × «снапшот — зафиксированный факт») и закрытая json-schema против catch-all (F-89) |
| B-GOV | P13.5 | implementation/high | manual | full | recommended: Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера 80–84 задан enforcement-реестром **полностью** → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере, линтер периметра по списку моделей |
| B-MKT | P13.6 | implementation/high | manual | full | recommended: Шесть таблиц §3.19 дословно, ключи/CHECK/`ON DELETE` — вердикты P0.3/P0.6 (прескриптивно → implementation); effort high+ MANDATORY: конфликтующие требования (директива F-24 два сверх-канонных unique × nullable `payment_id`) и точный DDL трёх частичных unique — носителей инвариантов. `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| B-MKT | P13.7 | frontier/high | manual | full | recommended: Машины верификации автора в каноне нет вовсе (WD-10 п.8), а механизм пре-скрина описан тремя несовместимыми способами при спеке-владельце, не знающей о маркетплейсе (WD-5) — открытые решения на стыке модулей; допуск взрослого к детской аудитории необратим и тих (F-85 `[Blocker]`) |
| B-MKT | P13.8 | frontier/high | manual | full | recommended: Внешняя денежная и правовая граница: guard связи покупателя с учеником канон не несёт (F-84 `[Blocker]`), а 289-ФЗ (вступает 01.10.2026) не отражён в каноне вовсе — доказательная база уведомлений и редакций оферты невосстановима задним числом; ledger замерзает как поверхность денег автора |
| B-MKT | P13.9 | frontier/high | manual | full | recommended: Детская безопасность: правовой класс записи занятия определяется тем, куда она попадает (граница биометрии — машинная), retention записи канон не задаёт нигде (§D п.13), консент не скоупирован (F-98) — открытые решения при необратимой цене |
| B-MKT | P13.10 | implementation/high | manual | full | recommended: Инварианты (SKILL §9 — effort high+ MANDATORY); механизм каждого номера 97–102 задан enforcement-реестром **полностью** → тир implementation. Детектор-запрос и негатив-ритуал на каждом номере, две строки о неполной редакции инв. 97/98 |
| solo | P14.1 | implementation/high | manual | full | Состав носителей задан каноном дословно (§1 as-is DDL + additive-дельты `(P7 D-16..D-20)`) → implementation; effort high — greenfield-воссоздание в ЦЕЛЕВОЙ редакции с отказом от трёх FK на несуществующие волны, три долга плана (D141 тема, D143/D152 медиа-режим и консент) и шесть ключей `set_` в одном узле. `Exec = manual` — деривация SKILL §9 (`effort > medium`) |
| solo | P14.2 | frontier/high | manual | full | Машины интерактивной сессии **канон не описывает вовсе** (WI-6), а инв. 60 адресован документу, не носителю, и в enforcement-реестре отсутствует — механизм сократ-гейта есть открытое design-решение; цена ошибки педагогическая и репутационная (кейсы Turnitin/Character.AI/Forbes), проявляется тихо и поздно |
| solo | P14.3 | implementation/high | manual | full | Контур диктовки и граница Loqum↔Edufy заданы каноном дословно (`09_VOICE_LOOP.md` §2/§3), приём «порт без драйвера + релизный гейт» отработан пятикратно → implementation; effort high — two-phase раннер с человеческим подтверждением intent и текста плюс hard-floor раскрытия с носителем факта показа |
| solo | P14.4 | implementation/high | manual | full | Четыре режима, лестница и гранулярность списания заданы `15_REALTIME_TUTOR.md` §3.1/§3.2/§6 дословно → implementation; effort high+ MANDATORY: инварианты (68/69/71/73) + конфликтующие требования (приоритет аудио × соседние ступени × потолок консента) + деньги (агрегат сессии против слота идемпотентности инв. 40) |
| solo | P14.5 | frontier/high | manual | full | Необратимая юр-цена и опровергнутый вход: липсинк аватара биометрией не является, а собственный контур идентификации запрещён ст. 15 572-ФЗ — гейт G4 описывал несуществующую развилку; форма машинной границы правового класса есть открытое решение, штраф за утечку биометрии 15–20 млн ₽, за обработку без аккредитации 1–2 млн ₽ |
| solo | P14.6 | frontier/high | manual | full | Внешняя правовая граница: обязанности оператора при трансграничной передаче не отражены в схеме ни одной таблицей, доказательства (дата оценки получателя, редакция DPA, факт подачи уведомления) **невосстановимы задним числом**, а критерий адекватности юрисдикции изменился 26.07.2026 — открытые решения при внешней и денежной цене |
| solo | P14.7 | frontier/high | manual | full | Детская безопасность в точке, где ребёнок один на один с алгоритмом: порядок «кризис раньше ответа», независимость ветки от консента и минимизация живой стенограммы — необратимая и тихая цена ошибки; F-87 `[Blocker]` требует логировать чтение фрагмента, канон такого инварианта не несёт |
| solo | P14.8 | implementation/high | manual | full | Инварианты (SKILL §9 — effort high+ MANDATORY); механизма ни у одного номера 60/68–73 в enforcement-реестре **нет** (покрыты только 74–102) → эскалация поимённо семью строками, тир implementation. Детектор-запрос и негатив-ритуал на каждом номере, retention контура, которого канон не назначал нигде |
| solo | P15.1 | frontier/high | manual | full | Шестнадцать долгов класса B правятся в нормативном тексте канона: часть требует ПЕРЕФОРМУЛИРОВКИ тела инварианта (D134 инв. 59, D140 инв. 80) и решения «что теперь норма» при расхождении реализации с буквой — открытые design-решения на замерзающем каноне → frontier; effort high+ MANDATORY (инварианты, конфликтующие требования) |
| solo | P15.2 | implementation/high | manual | full | Сверка «реализация ↔ канон» по позициям с двойным адресом: нормативная форма уже записана P0.15, здесь — сопоставление с фактом закрытых волн по Completion Notes → прескриптивно, новых решений нет; effort high — сквозной проход по четырнадцати фазам и реестрам H-*/W10-*/W11-*/WD-*/WI-* |
| solo | P15.3 | implementation/high | manual | full | Свод и закрытие: счёт исходов, финальный гейт сохранности, вердикт готовности плана к архивации. Решений нет — механика по чёткому критерию; effort high: вывод «долгов не осталось» делается против шестнадцати + сорока пяти позиций сразу, и ошибка здесь тихая (план уходит в архив с непокрытым долгом) |
| solo | P16.1 | implementation/high | manual | full | recommended: Итоговые оценки: период, область преподавателя, year/exam; отдельный owner-контракт и набор регрессий, граница scope B01 B02 B03 B07 B08; допустим независимый запуск по Inputs. |
| solo | P16.2 | implementation/high | manual | full | recommended: Расписание: эффективный день и атомарная длительная замена; отдельный owner-контракт и набор регрессий, граница scope B04 B05 B06 A06; допустим независимый запуск по Inputs. |
| solo | P16.3 | implementation/high | manual | full | recommended: Оценивание урока замещающим учителем; отдельный owner-контракт и набор регрессий, граница scope B09; допустим независимый запуск по Inputs. |
| solo | P16.4 | implementation/high | manual | full | recommended: История и конкурентное назначение в подгруппы; отдельный owner-контракт и набор регрессий, граница scope C05 C06; допустим независимый запуск по Inputs. |
| solo | P16.5 | implementation/high | manual | full | recommended: Повторная верификация и единое распознавание ролей; отдельный owner-контракт и набор регрессий, граница scope C09 C10; допустим независимый запуск по Inputs. |
| solo | P16.6 | implementation/high | manual | light | recommended: Детекторы истории переводов; отдельный owner-контракт и набор регрессий, граница scope C08; допустим независимый запуск по Inputs. |
| solo | P16.7 | implementation/high | manual | full | recommended: Durable digest и отложенная родительская доставка; отдельный owner-контракт и набор регрессий, граница scope D02 D03 D04; допустим независимый запуск по Inputs. |
| solo | P16.8 | implementation/high | manual | full | recommended: Учебный archive hold из реального owner workflow; отдельный owner-контракт и набор регрессий, граница scope D05; допустим независимый запуск по Inputs. |
| solo | P16.9 | implementation/high | manual | light | recommended: Именованные FK и morph-связь файлов; отдельный owner-контракт и набор регрессий, граница scope D06; допустим независимый запуск по Inputs. |
| solo | P16.10 | implementation/high | manual | light | recommended: Восстановление ownership-анализатора; отдельный owner-контракт и набор регрессий, граница scope A02; допустим независимый запуск по Inputs. |
| solo | P16.11 | implementation/high | manual | full | recommended: Один владелец ParentLink/Consent; отдельный owner-контракт и набор регрессий, граница scope A03; допустим независимый запуск по Inputs. |
| solo | P16.12 | implementation/high | manual | full | recommended: Contracts-only и устранение реальных обходов tenant; отдельный owner-контракт и набор регрессий, граница scope A01; допустим независимый запуск по Inputs. |
| solo | P16.13 | implementation/high | manual | light | recommended: Типы и форматирование: устранение диагностик в их владельцах; отдельный owner-контракт и набор регрессий, граница scope инструментальный свод; допустим независимый запуск по Inputs. |
| solo | P16.14 | implementation/high | manual | light | recommended: SQL guard: ограниченный кэш metadata и owner-регистрация; отдельный owner-контракт и набор регрессий, граница scope A04; допустим независимый запуск по Inputs. |
| solo | P16.15 | implementation/high | manual | light | recommended: Полный test discovery и актуальные инструкции исполнения; отдельный owner-контракт и набор регрессий, граница scope A05 A07; допустим независимый запуск по Inputs. |
| solo | P16.16 | implementation/high | manual | light | recommended: Свод доказательств устранения 26 находок; отдельный owner-контракт и набор регрессий, граница scope инструментальный свод; допустим независимый запуск по Inputs. |

## 5. Decision Log

Решения находятся в `decisions/`; собрать или проверить их виды: `python3 packages/task/scripts/plan-views.py decisions --plan-dir <plan-dir> [--check]`.

## 7. Contracts

План **не экспортирует** замороженных контрактов наружу: `docs/03_Dev/design/contracts/domain-events-v1.md`
(производит P0.9) — внутренний контракт этого репозитория, потребители — фазы **P1–P14** того же
плана (**P14.2** производит доменные события `ai.session.started`/`ai.session.closed` —
`phases/P14.md`:275, :348 — то есть интерактивная фаза подчинена тому же конверту),
кросс-планных потребителей нет.

### Consumed

| Контракт | Донор-план | Pinned | Замечено | Реакция |
|:--|:--|:--|:--|:--|
| `artifacts/contract-privacy-scopes.md` + `privacy-scopes.schema.json` | SOCKIT (`Brain/05-Projects/03-Packages/SocKit/plans/SOCKIT/`) | v1.1.0 | сверено 2026-08-07 при детализации P10: фактическая версия артефакта **v1.1.0** — совпадает | **закрыто** — P10.3 проецирует floor-матрицу на эту редакцию (D121) |
| `artifacts/contract-sockit-chatom-events.md` + `.schema.json` (в прежней редакции §7 значился как `contract-events`) | SOCKIT | v1.1.0 | сверено 2026-08-07: фактическая версия **v1.1.0** — совпадает; уточнено физическое имя артефакта | **закрыто** — P10.2 строит bridge-inbox под эту редакцию |
| `artifacts/contract-sockit-moderation-prescreen.md` + `.schema.json` (в прежней редакции — `contract-prescreen`) | SOCKIT | v1.2.0 | сверено 2026-08-07: фактическая версия **v1.2.0** — совпадает с pinned; канон FSM-20 по-прежнему ссылается на **v1.1** (расхождение замечено 2026-08-06 при детализации P6, подтверждено фактом 2026-08-07). Разведка сняла ложную тревогу «пяти вердиктов»: enum'ы (`allow/hold/reject` синхронно, `allow/reject` асинхронно) в v1.1 и v1.2 ОДИНАКОВЫ, пять — это строк маппинга контракт→ребро; дельта v1.2 — floor поверхности, закрытие HELD без кейса, обязательность `reasons[]` при `reject` | **P10.4 реализует по v1.2.0** (D122); **P6.6/P7.2** при расхождении значений enum'а ЭСКАЛИРУЮТ (правка контракта — сторона донора); правка ссылки канона FSM-20 — **P0.15** |

Версии унаследованы от `EDUFY-2` (правки SOCKIT D16–D22, источник — P4.3 волны) и **проверены по
физическим артефактам донора 2026-08-07** при детализации P10 — все три совпадают с pinned
(`findings/P10-packages-contracts-recon.md` §4). Донор живёт в **другом репозитории**, поэтому
машинной сверки `plan-lint` в этом корне не будет (`plan-protocol` §11, честная граница).
**Дыра в контракте чинится на стороне донора** новым D# SOCKIT, не самоправкой Edufy.

**Честная граница по Loqum** (добавлено при детализации P14, D178): замороженного межпакетного
контракта у **Loqum** не существует — `20_research/A-03_loqum-contract.md` есть исследовательская
выжимка EDUFY-2 о контрактной поверхности пакета, а не запинненный артефакт донора; собственные
`ADR-018`/`ADR-019`/`ADR-020` донора на 2026-08-07 либо в разработке, либо decision-pending
(транспорт видео). Поэтому фаза P14 строит **`VoiceSessionPort` как контракт потребителя** и
фиксирует расхождение с фактическим API донора как повод к эскалации, а не к самоправке
(`phases/P14.md` item P14.3, Implementation Rules). Строка `Consumed` для Loqum сознательно
**не заводится** — пинить нечего.

**Честная граница по двум другим пакетам** (исправление формулировки контракт-блока P10, D122):
замороженного межпакетного контракта у **Chatom** не существует вовсе — есть библиотечная
документация живого кода и архивный план заморозки его собственного REST/событийного API; у
**ModKit** заморожен только внутренний `stage-engine-contract` v1.0.0 (контракт самого пакета, не
контракт с Edufy) — стороной-провайдером он выступает в контракте донора SOCKIT. То есть план
потребляет **один** комплект замороженных контрактов, а не три.
