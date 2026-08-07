# 2026.07.12-EDUFY-SCHOOL — Edufy v2: учебное ядро школы

## 0. Meta

| Поле | Значение |
|:--|:--|
| Plan ID | 2026.07.12-EDUFY-SCHOOL |
| Title | Edufy v2 — учебное ядро: модульный скелет, multi-school identity/членства/переходы, расписание, журнал/ДЗ, файлы/уведомления, секции |
| Version | 0.1.0 |
| Status | 🟡 In progress |
| Document Type | Executable Master Plan |
| Authoring Model | fable/high |
| Last Updated | 2026-07-12 |
| Repository | ~/projects/edufy |
| Related Packages | axioma-studio/azguard-core (RBAC), StateMachine/statecraft (FSM), qossmic/deptrac (границы), pestphp/pest-plugin-arch (arch-тесты) |
| Execution Mode | phase-first |
| Target Operator Models | sonnet (exec CRUD/миграции) · fable/opus (инварианты/координаторы/backfill) · opus (design/audit) |
| Approval Owner | dv.vostrikov (основатель) |
| Home | repo:~/projects/edufy |
| visibility | private |
| supersedes | — |
| Paused By | 2026.08.06-EDUFY-BUILD, 2026-08-06 (план поглощён: фазы P0/P1 перенесены, D-лог перечитан — `plans/2026.08.06-EDUFY-BUILD/research/02-inherited-decisions.md`) |

## 1. Context

Первый план-потомок волны EDUFY-2 (реестр `~/Vaults/Brain/plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`, потомок №1, codename **EDUFY-SCHOOL**). Прежний PLAN-ID `EDUFY-CORE` superseded (D2 EDUFY-2): занят слитым/архивированным планом; done-факты carried-forward (§6 реестра) — вход этого плана, не переделываются. ID датовый по plan-protocol 2.0.

Строим учебное ядро частной школы-пилота (roadmap Ф1 MVP): орг-структура, двухзерновая модель членства (школьное + класс-зерно, инв. 91–96), движение контингента (FSM-01/02/04/05/07/08/09/10), верификация учителя (FSM-20), расписание, журнал/ДЗ-поток, файлы/уведомления, секции first-class (WD-2, поздний срез). Capability M0/M1/M2/M3/M12 (`05_CAPABILITY_MAP`).

Стек: Laravel 13 / PHP 8.3, Postgres, azguard-core (RBAC). Репо СЕЙЧАС плоский (`app/…`), НЕ модульный, без Deptrac/Pest. P0 обязан ввести модульный скелет `Modules/<Name>` (ADR-mega-portal, D15) + enforcement с первого слоя. Ветка `feat/edufy-core` (carried-forward, НЕ пересоздавать), additive-only guard + CI-шаг уже стоят (§6 реестра). Все инварианты волны 74–96 — enforcement-реестр §5 БД-спеки; реализация пишет инвариант-тесты **первым слоем W1** (D10).

Границы: F-1 EDUFY-2 (safety-инварианты 25/26/29/30 на `msg_*`-носителях) принадлежит потомку EDUFY-COMMS — этот план его НЕ трогает. Министерство (80–84) и маркетплейс (97–102) — другие потомки.

## 2. Execution Rules

- Один item за раз; статус — 6 канонических строк байт-в-байт; обновляется В ПЛАНЕ до завершения работы.
- **Commit-гейт закрытия:** 🟢/🟠 не ставить без коммита диффа item'а (Conventional Commits ru, атомарно); `validate.sh`/тесты зелёные ДО коммита; в дереве не остаётся незакоммиченного диффа scope item'а.
- **Репо несёт посторонние незакоммиченные docs-sync файлы** (35 шт, §6 реестра) — коммитить ТОЛЬКО явными путями своего item'а, **никогда `git add -A`**.
- **Additive-only дисциплина:** новые миграции проходят `scripts/check-additive-migrations.sh` (carried-forward); DDL as-is-таблиц — только через маркер `// additive-exempt:` с обоснованием.
- **D15 enforcement:** любой новый код — внутри `Modules/<Name>`; Deptrac + Pest-arch зелёные ДО коммита (границы модулей — read-only §5 реестра).
- План разошёлся с кодом/схемой → НЕ импровизировать, эскалировать (plan-protocol §10): plan-design правит план.
- После закрытия item/фазы — перезаписать `handoff.md` целиком; `/clear` перед следующим item.
- **Program-note:** это реализационный план (код пишется), НЕ program-plan — `/task:plan-exec` разрешён.

## 3. Routing

Отклонения от SSOT-матрицы (per-item; дефолт exec = sonnet/medium):

| Items | Model/effort | Почему |
|:--|:--|:--|
| Инвариант-тесты схемы (P1.2), кросс-табличные (91/95), partial-unique гонки (D12) | fable/high ИЛИ opus/high | несущие safety/целостность-инварианты; ошибка = молчаливая порча контингента |
| Двухзерновой сервис зачисления, консенты append-only + OQ-3 (P1.3) | fable/high ИЛИ opus/high | инв. 91–96 + 152-ФЗ consents; last-writer-wins-семантика |
| Backfill idt_school_enrollments (P1.4) | fable/high ИЛИ opus/high | восстановление истории по эвристике, постусловие инв. 92 |
| Координаторы переходов FSM-04/05, idt_staff_verifications FSM-20 (P5) | fable/high ИЛИ opus/high | многошаговые FSM, close+open членств, кросс-стык ModKit |
| set_ резолвер каскада (P0.3) | fable/high ИЛИ opus/high | фундамент конфигурируемости, override-by-precedence |
| Миграции, CRUD, фабрики, сиды, Deptrac/Pest-конфиг, скаффолд | sonnet/medium | механика по готовой спеке |

## 4. Phase Index & Status Board

| Phase | Title | Items 🟢/всего | Status |
|:--|:--|:--|:--|
| P0 | Модульный скелет + enforcement (D15) | 0/4 | ⬜ Not started |
| P1 | W1 identity/членства: инвариант-слой первым (D10) | 0/4 | ⬜ Not started |
| P2 | W2 расписание (sch_) + материализация | 0/3 | ⬜ Not started |
| P3 | W3 журнал/ДЗ-поток (jrn_) | 0/3 | ⬜ Not started |
| P4 | W4 уведомления/файлы + M12 erasure (сквозное) | 0/4 | ⬜ Not started |
| P5 | Координаторы переходов (FSM-02/04/05/07/08/09/10) + верификация учителя FSM-20 | 0/5 | ⬜ Not started |
| P6 | WD-2 секции first-class (org_club*, FSM-06) | 0/3 | ⬜ Not started |

## 5. Decision Log

| D# | Дата | Решение | Почему |
|:--|:--|:--|:--|
| D1 | 2026-07-12 | Scope = roadmap Ф1: волны W1(+WD-1)/W2/W3/W4 + WD-2 (поздний срез) / capability M0/M1/M2/M3/M12; фазы нарезаны по критпути W1→W2→W3→W4 первыми, координаторы переходов и секции — позже. Источник scope — реестр `02_CHILD_PLANS.md` (EDUFY-SCHOOL) + `01_IMPL_ROADMAP.md`. RAG:✅ 2026-07-12 канон волны EDUFY-2 | не переизобретать волны/capability; критпуть даёт пилоту ценность раньше экзотических переходов |
| D2 | 2026-07-12 | PLAN-ID = `2026.07.12-EDUFY-SCHOOL` (codename EDUFY-SCHOOL). `EDUFY-CORE` НЕ используется — superseded/архивирован (supersedes D2 EDUFY-2). RAG:✅ реестр §0-Р п.1 | коллизия с архивным планом; date-based по plan-protocol 2.0 |
| D3 | 2026-07-12 | Constitution-гейт (axioma-doctrine → ecosystem-reuse-gate): reuse — statecraft (FSM), azguard-core (RBAC), Chatom/SocKit/ModKit (отложены дочерним планам). Модульность = **конвенция** (nwidart/laravel-modules + InterNACHI/modular отклонены, Rule-of-3 не сработал — ADR-mega-portal). Build-new — только доменные модули учебного ядра. RAG:✅ ADR-mega-portal-architecture | нет переизобретения фреймворков; граница reuse зафиксирована |
| D4 | 2026-07-12 | Модульный скелет: физ. корень `Modules/<Name>/src/{Domain,Application,Infrastructure,Presentation,Contracts}`; PSR-4 голое `<Name>\` (D18 ADR, БЕЗ обёртки `Modules\`), 21 отдельная composer-запись; вертикальные слайсы — только процессные модули (Contingent). RAG:✅ ADR п.2–4 (L69–104) | канон ADR; `app/` остаётся тонким бутстрапом |
| D5 | 2026-07-12 | Enforcement D15 = **оба** инструмента с P0: Deptrac (21 слой по namespace+dir-glob, DAG-ruleset «зависимости только влево», доступ к чужому модулю только через Contracts) + Pest-arch (граница публичной поверхности). Оба в CI. RAG:✅ ADR п.6 (L111–116, L186–187) | вендор-loader отклонён; границы enforce'ятся статически |
| D6 | 2026-07-12 | Инвариант-тесты схемы 74–96 — **первый слой W1** (D10), ДО сервисов; partial-unique (D12) — реальные Postgres partial-индексы, НЕ чисто сервисная проверка (гонки INSERT). RAG:✅ БД-спека §5 + §6 backfill | инвариант без теста/индекса = находка аудита; гонки закрываются на уровне БД |
| D7 | 2026-07-12 | Backfill idt_school_enrollments (D11) — одноразовый сервис-скрипт; маркер `entry_order_ref='backfill:<ISO>'`; НЕ для гос-сертификации; постусловие = предикат инв. 92; запуск ДО первого доменного зачисления. RAG:✅ БД-спека §6 (backfill) | ретро-история — эвристика, не первичные документы; честная граница |
| D8 | 2026-07-12 | D13 enum-гейт: SchoolEnrollmentStatus/EntryBasis/ExitBasis(additive)/ClassEnrollmentLeftReason/StudentTransferStatus(FSM-02)/ClubMemberStatus — финализированы, мигрировать/кодировать можно. **EducationForm** — значения финал, но юр-валидацию формы (документы/поля) НЕ хардкодить до юр-пакета. RAG:✅ БД-спека §4 D13-гейт | реализация не стартует на провизорном enum |
| D9 | 2026-07-12 | Координаторы FSM: FSM-01/02 используют существующие носители (заявка / `idt_student_transfers`); FSM-04 (выбытие) и FSM-05 (внутришкольный) требуют **новых additive-таблиц-координаторов** (99_PROCESS_COVERAGE §4 DC№1); FSM-20 — новая таблица `idt_staff_verifications`. RAG:✅ 99_PROCESS_COVERAGE + FSM-02/04/05/20 | многошаговый процесс без носителя неотличим от мгновенного UPDATE |
| D10 | 2026-07-12 | OQ-2 (COI-guard «учитель=родитель своего ученика») — owner-decision, реализация как toggle в Journal/Contingent, схему не меняет. OQ-3 (конфликт согласий) — last-writer-wins, юр-пакет J5; append-only готов на оба исхода. Оба → `open-questions.md`. RAG:✅ реестр §5 | молчаливая потеря OQ недопустима |
| D11 | 2026-07-12 | Кросс-потомковая заметка OQ-4: возрастной порог самосогласия консентов enforcement-ится в Identity (этот план), DM age-gate 13+ — в Messenger (EDUFY-COMMS); порог (число) — юр-пакет J6. Заметка обязательна в обоих plan-design. RAG:✅ реестр §5 OQ-4 | кросс-потомковое решение не теряется |

## 6. Update Log

| Дата | Кто (role/model) | Что |
|:--|:--|:--|
| 2026-07-12 | issue-planner/fable | План создан (bootstrap потомка №1 EDUFY-SCHOOL волны EDUFY-2); P0/P1 детализированы, P2–P6 — скелеты; findings/P1-invariants-enforcement.md |
| 2026-08-06 | issue-planner/opus | План поглощён `2026.08.06-EDUFY-BUILD` (его D2): `Paused By` проставлен, ACTIVE перехвачен. 0 items исполнено; тела P0.1–P0.4 → фаза P1 приёмника, P1.1–P1.3 → фаза P2, P1.4 (backfill) отменён greenfield-сбросом. Вердикты по D1–D11 — `plans/2026.08.06-EDUFY-BUILD/research/02-inherited-decisions.md` §1; физическая архивация — item P0.1 приёмника |
