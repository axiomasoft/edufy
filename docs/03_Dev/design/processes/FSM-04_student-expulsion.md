---
tags: [edufy, design, fsm, statecraft, expulsion, process-spec]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.2
process: expulsion
moved-from: plans/EDUFY-2/root/10_design/processes/FSM-04_student-expulsion.md
---

# FSM-04 — Отчисление / выбытие ученика (`expulsion`)

## 1. Контекст процесса

Штатное завершение школьного членства ученика: по заявлению родителя, по
решению школы, или выпуск как терминальный штатный выход (§B т.6; DP-12 §5
№3 «готово (D-1)»; findings P1.1 №2 — «отчисление/выбытие», exit-коды
PowerSchool/Infinite Campus, ClassDojo Remove from school / Graduate). Slug —
`expulsion`.

**Форма процесса:** линейный онбординг «наоборот» — та же форма, что FSM-01
(эталон P3.1), тиражированная на закрытие членства вместо открытия.

**Границы с соседними FSM:**
- уход с известным школой-приёмником — `FSM-02` (`transfer.*`,
  `exit_basis=transfer`), НЕ этот процесс; здесь `exit_basis ∈ {parent_decision,
  school_decision, family_education, unknown, other, graduation}` (граница —
  FSM-02 §1: «уход в никуда... это FSM-04»);
- академический отпуск — `FSM-08` (P3.3): школьная строка НЕ закрывается
  (TR-3), это другой процесс, не ветка выбытия;
- смена класса внутри школы после выбытия не бывает (терминально) —
  граница неактуальна;
- членство в секциях при выбытии — закрывается ШАГОМ этого процесса
  (Action `expulsion.finalize`, по аналогии с матрицей DP-12 §2.3, донорская
  сторона), не отдельным FSM.

**Носитель состояния (одна машина):** субъект — строка `idt_school_enrollments`
самого ученика в школе (delta-schema §1.1 №11); процессные фазы ДО закрытия
(заявление/рассмотрение/решение) носителя в схеме не имеют → Delta-candidate
№1 (тот же приём, что FSM-01: состояние `approved` без структуры). Финальное
состояние — та же строка, `status=left`.

> **P15.1/D74.** Абзац выше — историческая формулировка, написанная до
> координатора. Норма: состояние процесса живёт на
> `idt_student_expulsions.status`. `idt_school_enrollments.status=left` —
> эффект Action'а, не второй источник истины о завершённости.

**Источники:** DP-12 (`domains/DP-12_transitions-data.md`) §0, §2.1, §5 №3
(вердикт «готово (D-1)»); `findings/P1-platform-process-inventory.md` №2
(RAG:✅ там: СГО «выбытие», PowerSchool exit code, Infinite Campus, ClassDojo
Remove from school / Graduate — «unknown destination» и «выпуск» как отдельные
коды); инварианты 91/92/93/96 (`root/delta-schema-v2.md` §2, D13). Юр-грань
дисциплинарного отчисления (273-ФЗ ст. 61: возраст 15+, согласование комиссии
по урегулированию споров, органа опеки, органа местного самоуправления) —
`[UNVERIFIED]`, адресат юр-пакет волны (прецедент делегирования — FSM-01
«Открытые вопросы», DP-12 §6.1); структурно эта FSM её не блокирует.

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1) | Участие |
|:--|:--|:--|
| Родитель / законный представитель | подтверждённый `idt_parent_links` к ученику | инициирует по заявлению (`expulsion.request`), отзывает (`expulsion.cancel`) |
| Школьный админ / секретарь | `idt_school_staff` школы | ведёт процесс: `request` (school-initiated), `take_in_review`, `approve`, `finalize`, `cancel` |
| Директор | `idt_school_staff` школы (руководитель) | утверждает решение (приказ, для school_decision — согласование комиссии/органов опеки, `[UNVERIFIED]`); платформа фиксирует `exit_order_ref`, внутришкольная цепочка — вне FSM (прецедент FSM-01/FSM-02) |
| Платформенный админ | платформенная роль | поддержка/разбор инцидентов; штатных рёбер не двигает |

## 3. Состояния

| State | Носитель | Семантика | Терминал |
|:--|:--|:--|:--|
| `active` | `idt_school_enrollments.status ∈ {active, academic_leave}` | штатное членство, процесс выбытия не запущен | нет |
| `requested` | `idt_student_expulsions.status` (P15.1/D74) | заявление подано родителем ИЛИ школа открыла кейс (дисциплина/комплектование/выпускной год) | нет |
| `in_review` | `idt_student_expulsions.status` | школа обрабатывает: документы, для `school_decision` — согласование [UNVERIFIED] | нет |
| `approved` | `idt_student_expulsions.status` | решение принято (приказ готовится), членство ещё активно | нет |
| `expelled` | `idt_student_expulsions.status=expelled`; членство `status=left` — эффект Action'а | членство закрыто, процесс завершён | **да** |
| `cancelled` | `idt_student_expulsions.status` | заявление отозвано / школа прекратила кейс без выбытия | **да** |

```mermaid
stateDiagram-v2
  [*] --> requested: expulsion.request
  requested --> in_review: expulsion.take_in_review
  in_review --> approved: expulsion.approve
  approved --> expelled: expulsion.finalize
  requested --> cancelled: expulsion.cancel
  in_review --> cancelled: expulsion.cancel
  approved --> cancelled: expulsion.cancel
  expelled --> [*]
  cancelled --> [*]
```

Начальное `[*]` = состояние `active` (штатное членство, вне этой машины —
носитель тот же субъект-строка, но семантически это «нет запущенного
процесса»); включено в диаграмму неявно, как в FSM-01.

## 4. Рёбра

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `expulsion.request` | `active` → `requested` | активная строка `idt_school_enrollments(status ∈ {active, academic_leave})` существует для этой школы; НЕТ нетерминальной строки `idt_student_transfers`, ссылающейся на эту строку как `from_enrollment_id` (комбинация с переводом — edge-case 7) | родитель (заявление); школьный админ/секретарь (school-initiated: дисциплина, выпускной год) | создать Delta-candidate №1 (кейс-запись: `initiator`, `basis_hint ∈ {parent_decision, school_decision, graduation}`, `reason?`); `ntf_` `category=enrollment` школьному админу (parent-initiated) или родителю (school-initiated) |
| `expulsion.take_in_review` | `requested` → `in_review` | — | школьный админ/секретарь | `processed_by` = взявший в работу |
| `expulsion.approve` | `in_review` → `approved` | для `basis_hint=graduation` — учебный год завершён/выпускной класс (детализация — вне структуры этой FSM, административный факт); для `school_decision` — согласование получено (`[UNVERIFIED]`, юр-пакет) | школьный админ/секретарь (внутришкольное утверждение директором/комиссией — вне FSM) | зафиксировать итоговый `exit_basis` (Guard-независимая детерминация — см. ниже) и `exit_order_ref` (носитель — Delta-candidate №1 до `finalize`); `ntf_` `category=enrollment` родителю |
| `expulsion.finalize` | `approved` → `expelled` | школьная строка ещё `is_active=true`; НЕТ нетерминальной строки `idt_student_transfers`, ссылающейся на неё как `from_enrollment_id` (edge-case 7) | школьный админ/секретарь | close `idt_school_enrollments` (`status=left`, `exit_basis`, `exit_order_ref`, `left_at`); close класс-строку (`left_reason` — `graduation` для выпуска [Delta-candidate №2] либо `withdrawal` для остальных ветвей, инв. 9); если эпизод был `academic_leave` — закрыть открытый `idt_enrollment_leaves` (`ended_at`, прецедент FSM-02 edge-case 8); ШКОЛЬНЫЕ секции `org_club_members` — close шагом процесса (по аналогии с матрицей DP-12 §2.3, донорская сторона), внешкольные не трогаются (DP-11 сц.8); `ntf_` `category=enrollment` родителю |
| `expulsion.cancel` | `requested \| in_review \| approved` → `cancelled` | — | заявитель/родитель (для parent-initiated); школьный админ (для school-initiated, либо по обращению семьи) | `ntf_` `category=enrollment` второй стороне |

Выбор итогового `exit_basis` — Guard-независимая детерминация в Action
`approve`, по `basis_hint` заявки: `parent_decision` (заявление родителя без
названного приёмника), `school_decision` (решение школы — Delta-candidate
№3, значения `EnrollmentExitBasis` не несут этой ветки), `graduation`
(выпускной класс), `family_education` (переход на семейную форму без
выбытия из школьного контингента — граница: если форма меняется БЕЗ
закрытия строки, это не `expulsion`, а `education_form` UPDATE, DP-12
сц.5/11 — эта FSM для случая, когда семья одновременно покидает школу),
`unknown` (адрес выбытия неизвестен, findings P1.1 №2). `transfer` этим
процессом НЕ ставится никогда — это `FSM-02` (`transfer.complete`).

## 5. Edge-cases

1. **Ребёнок ОДНОВРЕМЕННО в 2+ школах (§A т.3), отчисляется из ОДНОЙ —
   обязательный прогон против identity-модели P2.** Guard'ы `request`/
   `finalize` скоуплены парой (student, **эта школа**); членство другой
   школы не проверяется и не закрывается (инв. 74/75). После `expelled`
   ученик остаётся активен в остальных школах. **Вердикт: identity-модель
   P2 выдерживает; D5 не затронут.**
2. **Unknown destination** (findings P1.1 №2) — `exit_basis=unknown`
   покрыт as-is значением `EnrollmentExitBasis` (delta-schema §5); дыры нет.
3. **Выпуск (graduation) как штатный выход** (findings P1.1 №2, ClassDojo
   Graduate) — `basis_hint=graduation`; топология идентична остальным
   ветвям (никакого shortcut-ребра, канон §6 паттерна); единственная дыра —
   носитель причины закрытия класс-строки (см. Delta-candidate №2).
4. **Дисциплинарное отчисление по решению школы (273-ФЗ ст. 61)** —
   `basis_hint=school_decision`; юридический возрастной ценз (15+) и цепочка
   согласований (комиссия/опека/местное самоуправление) — `[UNVERIFIED]`,
   структурно НЕ enforced этой FSM (данных о возрасте/согласованиях в
   Guard нет — решение делегировано юр-пакету волны, прецедент FSM-01 п.
   «форма обучения»); Guard `finalize` проверяет только целостность
   членства, не юридическую полноту решения.
5. **Эпизод в `academic_leave` на момент выбытия** — Guard `request`
   допускает `is_active=true` для обоих значений (`active`/
   `academic_leave`, инв. 92); `finalize` закрывает и открытый эпизод
   отпуска тем же шагом (прецедент FSM-02 edge-case 8).
6. **Повторное зачисление после выбытия (re-enrollment)** — не эта FSM:
   восстановление — `FSM-01` (`enrollment.activate`, `entry_basis=
   re_enrollment`), ссылка по имени ребра, не новая топология здесь
   (инв. 96 — непрерывность выводится из смежности строк).
7. **Комбинация с активным переводом (FSM-02)** — если для той же
   школьной строки уже открыта нетерминальная `idt_student_transfers`
   (`from_enrollment_id` указывает на неё), Guard `request`/`finalize`
   блокирует запуск/завершение выбытия до `completed`/`cancelled` перевода
   (во избежание двойного закрытия одной строки двумя процессами); покрыт
   Guard'ами, новая топология не требуется.
8. **Отзыв после `approved`** — `expulsion.cancel` из `approved`; членство
   ещё не закрывалось, откатывать нечего (прецедент FSM-01 edge-case 9).
9. **Внешкольные секции не закрываются** — `org_clubs(school_id NULL)`
   членства ученика переживают полное выбытие из школы (DP-11 сц.8,
   секционная история не привязана к школе); только ШКОЛЬНЫЕ секции этой
   школы закрываются `finalize`.

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Членство (закрываемое) | `idt_school_enrollments`: `status=left`, `exit_basis`, `exit_order_ref`, `left_at` | delta-schema §1.1 №11 (DP-12 D-1) |
| Класс-строка | `idt_student_enrollments.left_reason` (`withdrawal` as-is; `graduation` — Delta-candidate №2) | delta-schema §1.2 №22 (DP-12 D-4) |
| Эпизод отпуска (если был) | `idt_enrollment_leaves.ended_at` | delta-schema §1.1 №13 (DP-12 D-3) |
| Секции (школьные) | `org_club_members` close | delta-schema §1.1 №7; DP-11 сц.8 |
| Уведомления | `ntf_preferences.category=enrollment` | канон §3.9 |
| Аудит | `audit_log` | канон §1 |
| Основание выбытия | enum `EnrollmentExitBasis` — as-is значения `parent_decision/family_education/unknown/other` достаточны для трёх из четырёх веток; `graduation` и `school_decision` — недостающие (Delta-candidate №3) | delta-schema §5; финализирует P6 |

Вердикт по провизорным enum'ам: эта FSM НЕ владелец финализации
`EnrollmentExitBasis`/`ClassEnrollmentLeftReason` (владелец — P6, delta-schema
§5 не называет FSM-04 владельцем — в отличие от `StudentTransferStatus` у
FSM-02); найденные дыры значений фиксируются Delta-candidates №2/№3, не
решаются самовольно здесь.

## 7. Delta-candidates (для P6)

| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | Координатор процесса выбытия (аналог `idt_student_transfers`, минимально: `student_id`, `school_id`, `enrollment_id → idt_school_enrollments`, `status`, `basis_hint`, `initiated_by`, `reason?`, `requested_at`, `resolved_at?`) | Состояния `requested`/`in_review`/`approved` (решение принято, членство ещё активно — как `approved` в FSM-01) не имеют носителя; без координатора многошаговый процесс (заявление→рассмотрение→решение→закрытие) неотличим от мгновенного `UPDATE status` | additive новая таблица |
| 2 | `idt_student_enrollments.left_reason` +значение `graduation` | выпуск — штатный терминальный выход (findings P1.1 №2), сейчас ближайшее значение `withdrawal` семантически смешивает добровольное/принудительное выбытие с выпуском; отчётности движения (`gov_school_contingent_snapshots.graduates_count`) нужен точный источник | additive enum-значение |
| 3 | `idt_school_enrollments.exit_basis` +значение `school_decision` | дисциплинарное/административное отчисление по решению школы (273-ФЗ ст. 61) семантически ≠ `other`; отчётности и юр-аудиту нужен явный код (прецедент E01/W30 IC/PowerSchool, findings P1.1 №2) | additive enum-значение |

## 8. AC (Given / When / Then)

- **AC-1 (happy-path, заявление родителя).** Given ученик активен в школе,
  родитель подтверждён `idt_parent_links`; When родитель исполняет
  `expulsion.request` (basis_hint=parent_decision), школа —
  `take_in_review → approve → finalize`; Then `idt_school_enrollments`
  закрыта (`status=left`, `exit_basis=parent_decision`), класс-строка
  закрыта (`left_reason=withdrawal`), родителю ушло `ntf_`
  `category=enrollment`.
- **AC-2 (happy-path, выпуск).** Given ученик в выпускном классе, активен;
  When школа исполняет `request(basis_hint=graduation) → take_in_review →
  approve → finalize`; Then `idt_school_enrollments(exit_basis=graduation
  [Delta-candidate №3 закрыт])`, класс-строка `left_reason=graduation`
  [Delta-candidate №2 закрыт], процесс `expelled`.
- **AC-3 (multi-school, отказ Guard не срабатывает).** Given ученик активен
  в школах A и B; When школа A исполняет полный цикл `expulsion.*` до
  `finalize`; Then членство школы B не изменилось ни одним полем (инв.
  74/75), ученик остаётся активен в B.
- **AC-4 (отказ Guard — комбинация с переводом).** Given для школьной
  строки уже открыта нетерминальная `idt_student_transfers`
  (`from_enrollment_id` = эта строка); When школа пытается исполнить
  `expulsion.finalize`; Then Guard отклоняет (edge-case 7), строка не
  закрыта, попытка — в audit_log.
- **AC-5 (отказ Policy).** Given кейс `school_decision` в `in_review`
  школы A; When `expulsion.approve` пытается исполнить админ школы B (не
  член `idt_school_staff` школы A); Then Policy отклоняет переход,
  состояние не меняется.

## 9. Открытые вопросы

— (нет. Юридическая полнота дисциплинарного отчисления по 273-ФЗ ст. 61
(возраст 15+, согласования) — `[UNVERIFIED]`, решением делегирована
юр-пакету волны (прецедент FSM-01/DP-12 §6.1); структуры и AC этой FSM не
блокирует — edge-case 4.)

## 10. Отметки чек-листа самопроверки (`00_FSM_PATTERN.md` §7)

| # | Проверка | Отметка |
|:-:|:--|:--|
| 1 | 10 канонических секций в порядке | ✅ |
| 2 | Уникальные имена рёбер `expulsion.<verb>` | ✅ (request/take_in_review/approve/finalize/cancel) |
| 3 | Guard без акторов/ролей | ✅ |
| 4 | Policy не дублирует топологию/Guard | ✅ |
| 5 | Каждое состояние — носитель или Delta-candidate | ✅ (сверка §3↔§6↔§7) |
| 6 | Каждое ребро с побочным эффектом — Action явно (вкл. `ntf_`) | ✅ |
| 7 | Mermaid синхронен таблицам | ✅ |
| 8 | Терминалы помечены; из каждого состояния достижим терминал | ✅ |
| 9 | Multi-school прогон в Edge-cases | ✅ (edge-case 1) |
| 10 | Комбинации — ссылки по именам, без вложенных FSM | ✅ (edge-case 6/7 — ссылки на FSM-01/FSM-02) |
| 11 | ≥3 AC, happy-path + отказ Guard + отказ Policy | ✅ (5 AC) |
| 12 | Несущие внешние факты — RAG:✅ либо [UNVERIFIED] | ✅ |
| 13 | Маркеров-заглушек 0 | ✅ |
| 14 | Судьбы данных сверены с матрицей DP-12 §2.3 (по аналогии — донорская сторона); канон схемы не правился | ✅ |
