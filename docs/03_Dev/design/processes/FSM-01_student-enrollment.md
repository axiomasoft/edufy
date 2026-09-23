---
tags: [edufy, design, fsm, statecraft, enrollment, process-spec]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.1
process: enrollment
moved-from: plans/EDUFY-2/root/10_design/processes/FSM-01_student-enrollment.md
---

# FSM-01 — Зачисление ученика в школу (`enrollment`)

## 1. Контекст процесса

Первичное зачисление ученика в школу платформы: от заявки (с публичной витрины
`pub_` или заведённой школой) до активного школьного членства
`idt_school_enrollments` (§B т.6; P1.1 №1). Slug — `enrollment`.

**Форма процесса:** линейный онбординг — эталон этой формы для тиражирования
(P3.2: FSM-06 запись в секцию — та же форма с иными Guard/Policy).

**Границы с соседними FSM:**
- приход с оформленным ПЕРЕВОДОМ из другой школы (донор известен, нужна
  связь донор↔приёмник для отчётности движения) — `FSM-02` (`transfer.*`),
  не этот процесс; здесь `entry_basis ∈ {initial, re_enrollment}`;
- назначение/смена класса ПОСЛЕ зачисления — внутришкольный процесс
  (`FSM-05`, P3.2); здесь класс-строка создаётся только как Action ребра
  `enrollment.activate` (штатный случай «класс известен при приёме»);
- выбытие/отчисление — `FSM-04` (P3.2); академразрыв — `FSM-08` (P3.3).

**Носители состояния (одна машина):** процессные фазы — `pub_enrollment_requests.status`
(заявка; канон §3.7); результат — строка `idt_school_enrollments`
(delta-schema §1.1 №11). Машина одна: состояние процесса живёт на заявке,
членство — результат Action, не вторая машина (у членства свой статусный
жизненный цикл, им владеют FSM-04/08).

**Источники:** DP-12 (`domains/DP-12_transitions-data.md`) §2.1, §5 №2 —
структурная готовность подтверждена; `findings/P1-platform-process-inventory.md`
№1 (RAG:✅ там: PowerSchool/Infinite Campus — entry-коды на школьном enrollment;
СГО — «движение учащихся»; «формальный приказ о зачислении с кодом основания»
не был покрыт ТЗ v2 — закрыт delta-schema №11: `entry_basis`/`entry_order_ref`);
инварианты 74/75/91/92/96 (`root/delta-schema-v2.md` §2 — канон номеров, D13).

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1: роль ⇐ членство) | Участие |
|:--|:--|:--|
| Родитель / заявитель | аккаунт `users` не обязателен на фазе заявки (лид: `parent_name`/`phone`) | подаёт (`enrollment.request`) и отзывает (`enrollment.cancel`) заявку |
| Школьный админ / секретарь | `idt_school_staff` школы | ведёт заявку: `register`, `take_in_review`, `approve`, `reject`, `activate` |
| Директор | `idt_school_staff` школы (руководитель) | утверждает решение (приказ) — платформа фиксирует `entry_order_ref`, внутришкольная цепочка подписания вне FSM |
| Платформенный админ | платформенная роль | поддержка/разбор инцидентов; штатных рёбер не двигает |

## 3. Состояния

| State | Носитель | Семантика | Терминал |
|:--|:--|:--|:--|
| `requested` | `pub_enrollment_requests.status=new` | заявка существует, школой не тронута | нет |
| `in_review` | `pub_enrollment_requests.status=contacted` | школа обрабатывает: контакт, документы, комплектование | нет |
| `approved` | носителя нет → Delta-candidate №1 | решение о зачислении принято (приказ издан/готовится), членство ещё не активно — разрыв реален: приём в 1-й класс весной при зачислении к 1 сентября | нет |
| `enrolled` | `pub_enrollment_requests.status=enrolled` + созданная строка `idt_school_enrollments(status=active)` | членство активно, процесс завершён | **да** |
| `rejected` | `pub_enrollment_requests.status=rejected` | школа отказала (нет мест и т.п.) | **да** |
| `cancelled` | носителя нет → Delta-candidate №2 | заявитель отозвал заявку | **да** |

```mermaid
stateDiagram-v2
  [*] --> requested: enrollment.request /\nenrollment.register
  requested --> in_review: enrollment.take_in_review
  in_review --> approved: enrollment.approve
  approved --> enrolled: enrollment.activate
  requested --> rejected: enrollment.reject
  in_review --> rejected: enrollment.reject
  requested --> cancelled: enrollment.cancel
  in_review --> cancelled: enrollment.cancel
  approved --> cancelled: enrollment.cancel
  enrolled --> [*]
  rejected --> [*]
  cancelled --> [*]
```

## 4. Рёбра

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `enrollment.request` | `[*]` → `requested` | обязательные поля заявки заполнены (`parent_name`, `phone`); сайт школы опубликован (`pub_sites.is_published`) | аноним/родитель с витрины | создать `pub_enrollment_requests`; `ntf_` `category=enrollment` админам школы (DP-08 D-1 — ровно этот кейс) |
| `enrollment.register` | `[*]` → `requested` | обязательные поля заявки заполнены | школьный админ/секретарь | создать `pub_enrollment_requests` (заявка от имени семьи при личной явке — единый носитель для обоих входов); `ntf_` не рассылается (школа сама источник) |
| `enrollment.take_in_review` | `requested` → `in_review` | — | школьный админ/секретарь | `processed_by` = взявший в работу |
| `enrollment.approve` | `in_review` → `approved` | данные ребёнка/параллели достаточны для решения (`child_grade` задан) | школьный админ/секретарь (внутришкольное утверждение директором — вне FSM) | зафиксировать реквизит приказа (`entry_order_ref` — передаётся в `activate` через заявку/payload); `ntf_` `category=enrollment` заявителю (если у него уже есть аккаунт) |
| `enrollment.activate` | `approved` → `enrolled` | (а) аккаунт ребёнка `users` существует и связан с заявкой; (б) НЕТ строки `idt_school_enrollments(student_id, school_id)` со `status ∈ {active, academic_leave}` — инв. 92; (в) для очной формы определён класс приёма | школьный админ/секретарь | создать `idt_school_enrollments(status=active, education_form, entry_basis=initial \| re_enrollment, entry_order_ref, enrolled_at)`; для очной формы — класс-строку `idt_student_enrollments` (инв. 91: класс ⊂ школа); заявка → `enrolled`; онбординг-механизмы школы (создание/линковка `idt_parent_links`, сбор консентов — DP-01, вне FSM, инициируются здесь); `ntf_` `category=enrollment` родителю |
| `enrollment.reject` | `requested \| in_review` → `rejected` | — | школьный админ/секретарь | причина отказа — в `comment`/audit_log; `ntf_` `category=enrollment` заявителю |
| `enrollment.cancel` | `requested \| in_review \| approved` → `cancelled` | — | заявитель/родитель; школьный админ по обращению семьи | `ntf_` `category=enrollment` админам школы |

Выбор `entry_basis` — Guard-независимая детерминация в Action `activate`:
`re_enrollment`, если существует закрытая строка `idt_school_enrollments`
той же пары (student, school); иначе `initial` (инв. 92: close+open, реанимация
закрытой строки запрещена). `transfer_in` этим процессом НЕ ставится никогда —
это `FSM-02` (`transfer.accept`).

## 5. Edge-cases

1. **Ребёнок ОДНОВРЕМЕННО в 2+ школах (§A т.3) — обязательный прогон против
   identity-модели P2.** Семья зачисляет ребёнка в школу B при активном
   членстве в школе A (очная + вечерняя/онлайн-школа). Guard `activate`
   скоуплен парой (student, **school**) — членства других школ не проверяются
   и не блокируют (инв. 74: multi-school — платформенно легальное состояние;
   инв. 75/92: единственность активного — per school). Никаких действий над
   школой A процесс не производит. **Вердикт: identity-модель P2 выдерживает,
   рёбер/guard'ов менять не требуется; D5 не затронут.**
2. **Зачисление посреди года** — `enrolled_at` любой датой; term/year-агрегации
   журнала считаются по всем активным зачислениям периода (канон инв. 23
   фундамента, зафиксировано матрицей DP-12 §2.3). Покрыт рёбрами as-is.
3. **Приезд из другого региона / из школы вне платформы** — если семья просто
   приходит «с улицы», это `initial` (донор платформе неизвестен). Оформленный
   перевод с известным донором вне платформы — `FSM-02` c `from_school_id=NULL`
   (`transfer.submit_external_donor`): разница — в отчётности движения
   (`entry_basis=transfer_in`) и связи донор↔приёмник. Выбор пути делает школа
   на фазе `in_review`; сам процесс дыры не имеет.
4. **Повторное зачисление после выбытия (re-enrollment)** — та же топология;
   Action `activate` создаёт НОВУЮ строку `entry_basis=re_enrollment`
   (инв. 92; continuous vs interrupted — вывод из смежности строк, инв. 96,
   поле не заводится). Аналог IC-кода R06 (RAG:✅ `P1-platform-process-inventory`
   №14).
5. **Семейное обучение / самообразование / экстернат** — `activate` с
   `education_form ∈ {family, self_education}` создаёт школьную строку БЕЗ
   класс-строки (Guard (в) применяется только к очной форме; DP-12 сц.5).
   Короткие аттестационные класс-членства — процесс `FSM-08`-семейства
   (P3.3, кандидат P1.6 №8), не зачисление.
6. **Дубль заявки** (две `new` на одного ребёнка — например, с витрины и по
   телефону) — структурной дедупликации нет (лид не несёт `user_id`);
   школа закрывает лишнюю `enrollment.cancel`. Инв. 92 страхует от двойной
   активации. Дыры нет — осознанное свойство лидгена.
7. **Будущая дата зачисления** (приём в 1-й класс: решение весной, членство
   с 1 сентября) — заявка живёт в `approved`; `enrollment.activate` исполняется
   по наступлении даты (кем — админ вручную или школьный batch-job — детально
   решают планы-потомки; Policy ребра это уже допускает). Именно этот разрыв
   делает состояние `approved` обязательным: активная школьная строка с будущим
   `enrolled_at` подделывала бы текущий контингент (счётчики
   `gov_ministry_school_stats_daily` / `gov_school_contingent_snapshots`
   считают по активным строкам — DP-10 D-3/D-4).
8. **Одномоментное оформление при личной явке** — последовательный fire
   `register → take_in_review → approve → activate` одной сессией UI
   (мастер-экран). Shortcut-ребро `[*] → enrolled` НЕ вводится (канон
   `00_FSM_PATTERN.md` §6) — иначе теряется аудит фаз и точка Guard'ов.
9. **Отзыв после `approved`** (семья передумала до старта членства) —
   `enrollment.cancel` из `approved`; членство не создавалось, откатывать
   нечего. Если передумали ПОСЛЕ `activate` — это уже выбытие (`FSM-04`,
   `exit_basis=parent_decision`), не отмена зачисления.

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Фазы заявки | `pub_enrollment_requests.status` (`new/contacted/enrolled/rejected` + кандидаты `approved`/`cancelled`) | `02_DATA_MODEL.md` §3.7 |
| Членство (результат) | `idt_school_enrollments`: `status=active`, `education_form`, `entry_basis`, `entry_order_ref`, `enrolled_at` | delta-schema §1.1 №11 (DP-12 D-1) |
| Класс-строка (очная форма) | `idt_student_enrollments` (+`school_id` DP-01 D-B) | канон §1 + delta №22 |
| Уведомления | `ntf_preferences.category=enrollment` | §3.9 (DP-08 D-1) |
| Аудит рёбер | `audit_log` | канон §1 (as-is) |
| Основание приёма | enum `EnrollmentEntryBasis` (`initial/transfer_in/re_enrollment`) — провизорный | delta-schema §5; финализирует P6 |

Вердикт по провизорным enum'ам: `EnrollmentEntryBasis` этому процессу
достаточен как есть (владелец финализации — P6); значений сверх трёх не
требуется.

## 7. Delta-candidates (для P6)

| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `pub_enrollment_requests.status` +значение `approved` | состояние `approved` (решение принято, членство не активно — edge-case 7) не имеет носителя; активная строка членства с будущей датой ломает счётчики контингента | additive enum-значение |
| 2 | `pub_enrollment_requests.status` +значение `cancelled` | отзыв заявителем семантически ≠ `rejected` (отказ школы); различие нужно воронке витрины и отчётности | additive enum-значение |
| 3 | `pub_enrollment_requests.enrollment_id? → idt_school_enrollments` | аудит-связь «лид → членство» (какая заявка каким зачислением закрыта); сейчас связь только косвенная через audit_log | additive nullable FK |
| 4 | `pub_enrollment_requests.student_user_id? → users` | линковка заявки на созданный аккаунт ребёнка до активации (Guard (а) ребра `activate` сейчас опирается на связь, живущую вне схемы) | additive nullable FK |

## 8. AC (Given / When / Then)

- **AC-1 (happy-path).** Given заявка с витрины в `in_review` с заполненным
  `child_grade`; When школа исполняет `enrollment.approve`, затем
  `enrollment.activate` с определённым классом; Then существует
  `idt_school_enrollments(status=active, entry_basis=initial)` + класс-строка
  той же школы (инв. 91), заявка в `enrolled`, родителю ушло `ntf_`
  `category=enrollment`.
- **AC-2 (multi-school, отказ Guard не срабатывает).** Given у ребёнка активное
  членство в школе A; When школа B исполняет `enrollment.activate` по своей
  approved-заявке; Then создаётся ВТОРАЯ активная школьная строка (школа B),
  членство A не затронуто (инв. 74/75), процесс завершается `enrolled`.
- **AC-3 (отказ Guard).** Given у ребёнка УЖЕ есть строка
  `idt_school_enrollments(school=B, status=academic_leave)`; When школа B
  исполняет `enrollment.activate` по дублирующей заявке; Then Guard (б)
  отклоняет ребро с машинной причиной (инв. 92), состояние остаётся
  `approved`, членство не создаётся.
- **AC-4 (отказ Policy).** Given заявка школы B в `in_review`; When
  `enrollment.approve` пытается исполнить админ школы A (не член staff школы B);
  Then Policy отклоняет переход, состояние не меняется, попытка — в audit_log.
- **AC-5 (re-enrollment).** Given у ребёнка закрытая строка
  (school=B, `status=left`); When новая заявка школы B проходит `activate`;
  Then создаётся НОВАЯ строка `entry_basis=re_enrollment`, закрытая строка не
  реанимирована (инв. 92), непрерывность отчётности выводится из смежности
  строк (инв. 96).

## 9. Открытые вопросы

— (нет. Юр-детализация форм обучения по 273-ФЗ — `[UNVERIFIED]`, решением
DP-12 §6.1 делегирована юр-пакету волны и значений FSM не блокирует;
исполнитель ребра `activate` при будущей дате — решение планов-потомков,
edge-case 7.)
