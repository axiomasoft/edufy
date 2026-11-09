---
tags: [edufy, design, fsm, statecraft, moderation, teacher, sanctions, process-spec]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.4
process: sanctions
moved-from: plans/EDUFY-2/root/10_design/processes/FSM-21_teacher-sanctions.md
---

# FSM-21 — Санкционный цикл учителя: жалоба → разбор → санкция → восстановление/бан (`sanctions`)

## 1. Контекст процесса

Отдельный процессный контур разбора поведения УЖЕ допущенного учителя (§8 т.8): жалоба на
учителя → разбор → санкция по нарастающей → восстановление/апелляция/перманентный бан. Slug —
`sanctions`. Дополняет `FSM-20_teacher-vetting.md` (гейт ДО начала работы) — этот контур
разбирает ПОВЕДЕНИЕ post-factum, не сводится к общему `mod_`-слою UGC (DP-04 покрывает контент
сообщений/постов, не дисциплинарный разбор человека в роли учителя).

**Форма процесса:** композиция ТРЁХ машин (канон композиции — `00_FSM_PATTERN.md` §5,
прецедент FSM-03): **complaint** (жалоба, as-is `mod_reports.status`) → **sanction** (санкция,
`mod_sanctions` + Delta-candidate `status`) → **appeal** (апелляция, Delta-candidate новая
таблица `mod_appeals`, известная дыра — зафиксирована `root/delta-schema-v2.md` §6, этот item
её проектирует).

**Рыночный вывод (несущий, RAG:✅ `findings/P1-child-ugc-moderation.md`):** «прямых зрелых
аналогов "платформа автономно модерирует поведение учителя как контент-объект" не найдено» —
во всех источниках (США K-12, РФ/Сферум) авторитет разбора остаётся на школе/HR/регуляторе,
платформа даёт (а) технический guardrail и лог, (б) канал эскалации к школьному
администратору, (в) механизм временного ограничения доступа. Эта FSM моделирует ИМЕННО этот
периметр — школьный/платформенный административный разбор с санкцией уровня доступа, НЕ
имитацию независимого дисциплинарного трибунала.

**Границы с соседними FSM:**
- допуск учителя ДО начала работы — `FSM-20_teacher-vetting.md` (`vetting`), кросс-стык:
  активная `teaching_suspension`/`platform_ban` блокирует `vetting.fast_track_from_existing`
  (FSM-20 Guard, зафиксировано там);
- модерация UGC (посты/сообщения ЛЮБОГО пользователя, вкл. учителя как автора контента) —
  DP-04 §2 as-is (`mod_reports`/`mod_sanctions` тот же as-is слой, но ДРУГОЙ Guard/Policy:
  контентная санкция — за конкретное сообщение/пост; санкция этой FSM — за роль/допуск),
  разделены Guard-условием (см. §4);
- асимметричный канал «учитель → регулятор» (жалоба ОТ учителя на принуждение/нарушение прав,
  RAG:✅ P1.4, RU-паттерн чат-бот Рособрнадзора) — НЕ моделируется этой FSM (обратное
  направление, внешний регуляторный адресат) — явный вердикт «вне scope волны» (Edge-case №3).

**Источники:** `findings/P1-child-ugc-moderation.md` (RAG:✅ §«Модерация учителей», §«Конвейеры
модерации» — Roblox appeals-донор, Discord-in-education ролевая лестница, Сферум школьный
разбор), `domains/DP-04_messenger-moderation.md` §2.2 (эталон FSM `mod_reports.status`, as-is),
`root/delta-schema-v2.md` §6 (§B т.8 — «известная дыра `mod_appeals` — проектирует P3»),
`02_DATA_MODEL.md` §5 п.55 (ретроактивный автокаскад не существует), `FSM-20_teacher-vetting.md`
(кросс-стык fast-track Guard).

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1) | Участие |
|:--|:--|:--|
| Репортёр | пользователь с правом видеть учителя своей школы (родитель/ученик/коллега/сам школьный админ); `reporter_id=NULL` — системный источник (редкий для этого контура, допустим по as-is паттерну `mod_reports`) | `report` |
| Школьный проверяющий | `idt_school_staff(role=admin/director)` школы учителя | `take_in_review`, `dismiss`, `resolve_no_sanction`, `resolve_with_sanction` (уровни `warning`/`teaching_suspension`), `issue` (те же уровни), `revoke` (свой уровень) |
| Платформенный модератор/админ | платформенная роль (контур `mod_`) | `escalate`-разбор, `issue`/`revoke` (`platform_ban` — обязательная эскалация для полного бана) |
| Апелляционный ревьюер | платформенная роль, ОТЛИЧНАЯ от `issued_by` санкции (донор Roblox — «отдельная команда», RAG:✅ P1.4) | `take_in_review` (апелляция), `uphold`, `overturn` |
| Учитель (сторона санкции) | target `user_id` санкции, действующее или бывшее школьное членство | `sanctions.appeal_submit` |
| Система (nightly job) | job | `sanctions.expire` |

## 3. Состояния

### 3.1 Машина complaint (`mod_reports.status`, as-is, `reportable_type=users`)

Наследует as-is enum DP-04 §2.2 буквально (структура не меняется, Guard/Policy — свои, §4):

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `open` | `status=open` | жалоба зарегистрирована | нет |
| `in_review` | `status=in_review` | в разборе (школьный/платформенный проверяющий) | нет |
| `resolved` | `status=resolved` | разбор завершён вердиктом (`resolution∈{none,sanction}`) | **да** |
| `dismissed` | `status=dismissed` | жалоба признана необоснованной | **да** |

```mermaid
stateDiagram-v2
  [*] --> open: sanctions.report
  open --> in_review: sanctions.take_in_review
  in_review --> dismissed: sanctions.dismiss
  in_review --> resolved: sanctions.resolve_no_sanction
  in_review --> resolved: sanctions.resolve_with_sanction
  resolved --> [*]
  dismissed --> [*]
```

### 3.2 Машина sanction (`mod_sanctions.status`, Delta-candidate — §7 №1)

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `active` | `status=active` | санкция действует (`ends_at` не наступил, `revoked_at IS NULL`) | нет |
| `expired` | `status=expired` | срок вышел естественно (`teaching_suspension` — временная) | **да** |
| `revoked` | `status=revoked` | отменена явным действием (админ либо апелляция) | **да** |

```mermaid
stateDiagram-v2
  [*] --> active: sanctions.issue
  active --> expired: sanctions.expire
  active --> revoked: sanctions.revoke
  expired --> [*]
  revoked --> [*]
```

### 3.3 Машина appeal (`mod_appeals.status`, Delta-candidate — §7 №2)

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `submitted` | `status=submitted` | апелляция подана | нет |
| `under_review` | `status=under_review` | у апелляционного ревьюера | нет |
| `upheld` | `status=upheld` | санкция подтверждена | **да** |
| `overturned` | `status=overturned` | санкция отменена | **да** |

```mermaid
stateDiagram-v2
  [*] --> submitted: sanctions.appeal_submit
  submitted --> under_review: sanctions.appeal_take_in_review
  under_review --> upheld: sanctions.appeal_uphold
  under_review --> overturned: sanctions.appeal_overturn
  upheld --> [*]
  overturned --> [*]
```

## 4. Рёбра

Неймспейс процесса един для трёх машин; синхронизация — только через Action (канон §5
паттерна), атомарно в транзакции.

### 4.1 Машина complaint

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `sanctions.report` | `[*]` → `open` | `reportable_type=users`; целевой `user_id` имеет (действующую ИЛИ историческую) `idt_school_staff`-запись — отличает этот контур от общей UGC-жалобы (Guard читает атрибут subject-цели, не актора) | репортёр (см. §2) | создать `mod_reports(reportable=users, reason)`; `ntf_` `category=moderation` школьному проверяющему |
| `sanctions.take_in_review` | `open` → `in_review` | — | школьный проверяющий (эскалация — платформенный модератор, `sanctions.escalate`-заметка внутри `review_notes`, не отдельное ребро — паттерн DP-04 §2.2 `resolution=escalated`) | — |
| `sanctions.dismiss` | `in_review` → `dismissed` | — | школьный/платформенный проверяющий | `resolved_at`; `ntf_` репортёру и учителю |
| `sanctions.resolve_no_sanction` | `in_review` → `resolved` | — | школьный/платформенный проверяющий | `resolution=none`, `resolved_at`; `ntf_` |
| `sanctions.resolve_with_sanction` | `in_review` → `resolved` | — | школьный проверяющий (`warning`/`teaching_suspension`) ИЛИ платформенный модератор (`platform_ban`) — уровень читается из выбранного `kind` в атомарном `sanctions.issue` | `resolution=sanction`, `resolved_at`; атомарно fire `sanctions.issue`; `ntf_` |

### 4.2 Машина sanction

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `sanctions.issue` | `[*]` → `active` | связанный `mod_reports.resolution=sanction` существует (атомарно из `sanctions.resolve_with_sanction`) | школьный проверяющий (`kind∈{warning,teaching_suspension}`) ИЛИ платформенный админ (`kind=platform_ban` — обязательная эскалация, санкция максимальной тяжести не выдаётся школьным уровнем — «по нарастающей», донор Discord-лестница RAG:✅ P1.4) | создать `mod_sanctions(status=active, kind, report_id, starts_at, ends_at?)`; если `kind=teaching_suspension` — атомарно `idt_school_staff.is_active=false` ТОЛЬКО при наличии активного членства (Edge-case №2; инв. 55 — санкция сама явно меняет членство, не автокаскад); если `kind=platform_ban` — `school_id=NULL` (гасит все школьные контексты, паттерн as-is `mod_sanctions.kind` комментарий); `ntf_` `category=moderation` учителю+школе |
| `sanctions.expire` | `active` → `expired` | `ends_at` наступил (только `kind=teaching_suspension`, временная по построению) | система (nightly job) | если Guard подтверждает отсутствие более позднего активного `teaching_suspension`/`platform_ban` того же учителя (не перезаписать более свежую санкцию) — восстановить `idt_school_staff.is_active=true`; `ntf_` |
| `sanctions.revoke` | `active` → `revoked` | — | школьный/платформенный админ (тот же или вышестоящий уровень, что `issued_by`) ИЛИ система (атомарно из `sanctions.appeal_overturn`) | `revoked_at`; та же проверка восстановления членства, что `sanctions.expire`; `ntf_` |

### 4.3 Машина appeal

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `sanctions.appeal_submit` | `[*]` → `submitted` | связанная `mod_sanctions.status ∈ {active, expired}` (не `revoked` — отменять уже нечего); НЕТ предыдущей `mod_appeals` по той же `sanction_id` (одна апелляция на решение, донор Roblox RAG:✅ P1.4); подано в пределах окна `mod.teacher_appeal_window_days` от `starts_at` санкции (§7 №4) | учитель (сторона санкции) | `ntf_` `category=moderation` апелляционному ревьюеру |
| `sanctions.appeal_take_in_review` | `submitted` → `under_review` | — | апелляционный ревьюер, ОТЛИЧНЫЙ от `issued_by` санкции (Policy явно исключает issuer — донор Roblox «отдельная команда») | — |
| `sanctions.appeal_uphold` | `under_review` → `upheld` | — | апелляционный ревьюер | `resolved_at`; `ntf_` учителю (санкция остаётся в силе) |
| `sanctions.appeal_overturn` | `under_review` → `overturned` | — | апелляционный ревьюер | `resolved_at`; атомарно fire `sanctions.revoke` на связанной санкции; `ntf_` учителю+школе |

## 5. Edge-cases

1. **Multi-school (обязательный прогон, §A т.1)** — `mod_sanctions.school_id` school-scoped:
   `teaching_suspension` школы A НЕ гасит доступ школы B (тот же паттерн DP-09 сц.5 —
   переписка/санкции школ независимы); `platform_ban` (`school_id=NULL`) — единственное
   исключение, гасит все школьные контексты разом. Совместимо с identity-моделью P2 (N:N
   membership, инв. 74). Покрыт рёбрами `sanctions.issue` (Guard/Action по `kind`).
2. **Учитель без активного membership на момент санкции** (уже уволен из школы A, разбор идёт
   постфактум) — `sanctions.issue(kind=teaching_suspension)` Guard на Action-эффект не находит
   активного `idt_school_staff` → членство не трогается (нечего приостанавливать), но санкция
   СОЗДАЁТСЯ как исторический факт (значим для будущего `vetting.fast_track_from_existing`
   Guard в FSM-20 — кросс-школьная проверка санкций не зависит от текущего членства в
   конкретной школе). Разобрано до корня, зафиксировано явно, не молчаливый пропуск.
3. **Асимметричный канал «учитель → регулятор»** (RAG:✅ P1.4, Рособрнадзор-бот) — жалоба ОТ
   учителя на администрацию/принуждение — вердикт: вне scope волны (обратное направление,
   внешний адресат — регулятор, не платформенный разбор). НЕ Delta-candidate (внешняя система,
   не носитель Edufy).
4. **Повторная жалоба на того же учителя** — новая `mod_reports`-строка (as-is паттерн, не
   мутация старой); `sanctions.issue` вправе выбрать следующую ступень лестницы, ЧИТАЯ историю
   предыдущих `mod_sanctions(user_id, kind IN (warning, teaching_suspension, platform_ban))` —
   но НЕ автоматически: каждая ступень требует нового цикла `report → resolve_with_sanction →
   issue` (инв. 55 — автокаскад/автоэскалация без нового разбора запрещены).
5. **Кросс-стык с FSM-20** — активная (`status=active`) `mod_sanctions(kind IN
   (teaching_suspension, platform_ban))` блокирует `vetting.fast_track_from_existing` в
   `FSM-20_teacher-vetting.md` (Guard там читает эту таблицу) — санкционированный учитель не
   получает ускоренный допуск ко второй школе по факту прежней верификации; обычный полный
   цикл `vetting.submit → …` остаётся доступен (школа вправе решить самостоятельно, включая
   отказ).
6. **`platform_ban` без права восстановления в этой FSM** — `sanctions.expire` Guard требует
   `kind=teaching_suspension` буквально: перманентный бан не истекает автоматически; выход —
   только `sanctions.revoke` (административное решение) либо `sanctions.appeal_overturn`.

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Жалоба | `mod_reports` (as-is, `reportable_type=users`) | `02_DATA_MODEL.md` §3.5 |
| Санкция | `mod_sanctions` (as-is + Delta-candidate `status`, новые значения `kind`) | §7 №1 |
| Апелляция | `mod_appeals` (Delta-candidate, новая таблица) | §7 №2 |
| Школьное членство (Action-эффект) | `idt_school_staff.is_active` (as-is) | `02_DATA_MODEL.md` §2 |
| Кросс-стык допуска | `FSM-20_teacher-vetting.md` Guard `vetting.fast_track_from_existing` | Edge-case №5 |
| Уведомления | `ntf_` `category=moderation` | канон §3.9 |

**Вердикт по статус-наборам:** `mod_reports.status` (4 значения, as-is DP-04 §2.2) —
подтверждён без изменений, топология переиспользована буквально. `mod_sanctions.kind` —
требует 2 новых значения (`warning`, `teaching_suspension`) сверх as-is
(`mute/post_ban/messaging_ban/community_ban/platform_ban`) — финализация §7 №1.

## 7. Delta-candidates (для P6)

| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `mod_sanctions.+status str(10)=active (active/revoked/expired)` + 2 новых значения `kind` (`warning`, `teaching_suspension`) | Носитель машины `sanction`; as-is таблица не несёт явного статуса (только `revoked_at`/`ends_at`), а `kind` не различает «предупреждение без функционального ограничения» и «приостановка допуска к преподаванию» от UGC-санкций (`mute`/`post_ban`/…) | additive колонка + additive enum-значения |
| 2 | `mod_appeals` (`sanction_id → mod_sanctions · submitted_by → users · status str(15)=submitted (submitted/under_review/upheld/overturned) · reviewed_by? → users · resolution_notes text? · resolved_at ts? · ts`, частичный/полный `unique(sanction_id)` — одна апелляция на решение) | Носитель машины `appeal`; известная дыра, зафиксированная `root/delta-schema-v2.md` §6 («известная дыра `mod_appeals` — проектирует P3») | новая таблица |
| 3 | `set_definitions` (seed) — `mod.teacher_appeal_window_days` int, дефолт 30 (донор Roblox, RAG:✅ P1.4: «30 дней (6 мес. в ЕС по DSA)», платформенный дефолт-ориентир) | Edge-case «окно подачи апелляции» (`sanctions.appeal_submit` Guard) — носителя-константы в схеме нет | seed-данные |

## 8. AC (Given / When / Then)

- **AC-1 (happy-path — приостановка и восстановление).** Given жалоба на учителя школы A с
  активным членством; When исполнены `sanctions.report` → `sanctions.take_in_review` →
  `sanctions.resolve_with_sanction`(kind=teaching_suspension, атомарно `sanctions.issue`) →
  (по истечении `ends_at`) `sanctions.expire`; Then `mod_sanctions.status=expired`,
  `idt_school_staff.is_active` восстановлен в `true`, школе и учителю ушло `ntf_`
  `category=moderation`.
- **AC-2 (отказ Guard — повторная апелляция).** Given по санкции уже есть `mod_appeals`
  (любой терминальный статус); When учитель повторно исполняет `sanctions.appeal_submit`; Then Guard
  отклоняет (unique `sanction_id`, §7 №2), вторая апелляция не создаётся.
- **AC-3 (отказ Policy — issuer не ревьюер собственной апелляции).** Given апелляция
  `submitted` по санкции, выданной школьным проверяющим X; When X пытается исполнить
  `sanctions.appeal_take_in_review`; Then Policy отклоняет (ревьюер обязан быть отличным от `issued_by`),
  апелляция остаётся `submitted`.
- **AC-4 (эскалация уровня — школа не банит платформенно).** Given разбор `in_review` с
  вердиктом «максимальная тяжесть»; When школьный проверяющий пытается
  `sanctions.issue(kind=platform_ban)`; Then Policy отклоняет (только платформенный админ),
  доступный школе максимум — `teaching_suspension`.
- **AC-5 (мультишкольная изоляция).** Given учитель с активным членством в школах A и B;
  When школа A исполняет `sanctions.issue(kind=teaching_suspension)`; Then
  `idt_school_staff(school=B).is_active` не меняется (Guard/Action школы A не касается школы
  B), доступ в школе B сохраняется.

## 9. Открытые вопросы

— (нет. Точный состав ролей «апелляционного ревьюера» (отдельная платформенная команда vs
дежурный модератор) — делегирован реализационному пакету по аналогии DP-04 §5 п.1
(«продуктовое решение, не блокирует схему/топологию»); численные пороги «нарастающей»
лестницы (сколько жалоб → какой `kind`) — конфигурационная деталь вне топологии, читаемая
Guard'ом как история, не хардкод.)

## 10. Отметки чек-листа самопроверки (`00_FSM_PATTERN.md` §7)

| # | Проверка | Отметка |
|:-:|:--|:--|
| 1 | 10 канонических секций в порядке | ✅ |
| 2 | Уникальные имена рёбер `<process>.<verb>`, единый slug `sanctions` | ✅ — все три машины в неймспейсе `sanctions.*` (машина appeal — `sanctions.appeal_*`, единый неймспейс композиции по §5 паттерна, эталон FSM-03; исходный второй slug `appeal.*` устранён фиксом аудита P3) |
| 3 | Guard не упоминает акторов | ✅ |
| 4 | Policy не дублирует топологию/Guard | ✅ |
| 5 | Каждое состояние — носитель `таблица.поле=значение` либо Delta-candidate | ✅ (complaint — as-is; sanction/appeal — Delta-candidates №1–2, зафиксировано явно) |
| 6 | Каждое ребро с эффектом перечисляет Action (вкл. `ntf_`) | ✅ |
| 7 | Mermaid синхронен таблицам (3 диаграммы, по машине) | ✅ |
| 8 | Терминалы помечены; из каждого состояния достижим терминал | ✅ |
| 9 | Multi-school прогон в Edge-cases | ✅ (Edge-case №1, AC-5) |
| 10 | Комбинации — ссылки по именам рёбер, вложенных FSM нет | ✅ (кросс-ссылка на `vetting.fast_track_from_existing`, Edge-case №5) |
| 11 | ≥3 AC, покрыты happy-path/отказ Guard/отказ Policy | ✅ (5 AC) |
| 12 | Несущие внешние факты — RAG:✅/[UNVERIFIED] | ✅ (RAG:✅ `P1-child-ugc-moderation.md` — Roblox appeals/Discord-лестница/Сферум) |
| 13 | 0 маркеров-заглушек; «Открытые вопросы» решены/делегированы | ✅ |
| 14 | Судьбы данных сверены с DP-12 §2.3 (по аналогии); канон схемы не правился | ✅ (только Delta-candidates, DDL не менялся) |
