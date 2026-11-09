---
tags: [edufy, design, fsm, statecraft, transfer, multi-school, process-spec]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.1
process: transfer
moved-from: plans/EDUFY-2/root/10_design/processes/FSM-02_school-transfer.md
---

# FSM-02 — Перевод ученика между школами (`transfer`)

## 1. Контекст процесса

Кросс-школьный перевод ученика: школа-донор → школа-приёмник, включая стороны
вне платформы и переходный период двойного членства (§B т.6; эталон №1 из
`findings/P1-synthesis-inputs.md` «Входы для P3» — самый насыщенный процесс:
multi-school ядро §A, история, approval-workflow). Slug — `transfer`.

**Форма процесса:** кросс-контурный процесс с ДВУМЯ владельцами (донор и
приёмник подтверждают каждый своё) — эталон этой формы для тиражирования
(P3.3: FSM-07 смена города строится как частный случай/комбинация; P3.4:
FSM-20 «школа+платформа» — та же форма двух владельцев).

**Границы с соседними FSM:**
- первичное зачисление без донора — `FSM-01` (`enrollment.*`,
  `entry_basis=initial`);
- уход «в никуда» (направление неизвестно) — отчисление `FSM-04` (P3.2,
  `exit_basis` по ветке), НЕ перевод; перевод с `to_school_id=NULL` легален
  только когда семья заявляет конкретную внешнюю школу-приёмник
  (отчётности движения нужен `exit_basis=transfer`, а не `parent_decision`);
- смена класса у приёмника после завершения — `FSM-05` (P3.2);
- смена города — не отдельный процесс (вердикт DP-12 сц.9): материализуется
  рёбрами этого FSM либо сменой `education_form`; разбор — `FSM-07` (P3.3).

**Носитель состояния (одна машина):** `idt_student_transfers.status`
(delta-schema §1.1 №12 — координатор процесса; инв. 95: координатор ≠ членство,
факты членства несут только enrollment-строки). Этот FSM — **владелец
финализации** провизорного enum `StudentTransferStatus` (delta-schema §5) —
вердикт в §6.

**Источники:** DP-12 (`domains/DP-12_transitions-data.md`) §2.2–2.3, §5 №1;
`findings/P1-platform-process-inventory.md` №3 (RAG:✅ там: PowerSchool — пара
end/start enrollment с transfer-кодами, переходное двойное членство), №17
(RAG:✅: Infinite Campus CCSD Withdrawal — approval-цепочка
секретарь → директор → центральная обработка); инварианты 74/75/91–96
(`root/delta-schema-v2.md` §2, D13).

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1) | Участие |
|:--|:--|:--|
| Родитель | подтверждённый `idt_parent_links` к ученику | инициирует (`transfer.initiate`) и отзывает (`transfer.cancel`) |
| Админ/секретарь школы-донора | `idt_school_staff` донора | `initiate` (по обращению семьи), `donor_release`, `donor_release_outbound`, `cancel` |
| Директор школы-донора | `idt_school_staff` донора (руководитель) | внутришкольное утверждение выбытия — платформа фиксирует `exit_order_id` на акт `idt_enrollment_orders`; отдельного ребра нет (цепочка CCSD-класса живёт внутри школы) |
| Админ/секретарь школы-приёмника | `idt_school_staff` приёмника | `initiate`, `accept`, `reject`, `complete`, `cancel` |
| Платформенный админ | платформенная роль | fallback `donor_release` при простое донора (edge-case 6) |

## 3. Состояния

Носитель всех состояний — `idt_student_transfers.status`.

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `draft` | `status=draft` | заявка создана, стороны/даты уточняются, никому не отправлена | нет |
| `pending_donor` | `status=pending_donor` | ожидает административного подтверждения выбытия донором (документы, дата) | нет |
| `pending_recipient` | `status=pending_recipient` | ожидает решения приёмника (места, комплектование) | нет |
| `approved` | `status=approved` | обе стороны подтвердили; приёмная школьная строка открыта — переходный период двойного членства (инв. 75, DP-12 сц.10) | нет |
| `completed` | `status=completed` + `completed_at` | донорские членства закрыты, перевод состоялся | **да** |
| `cancelled` | `status=cancelled` | процесс прерван (отзыв, отказ приёмника) | **да** |

```mermaid
stateDiagram-v2
  [*] --> draft: transfer.initiate
  draft --> pending_donor: transfer.submit
  draft --> pending_recipient: transfer.submit_external_donor
  pending_donor --> pending_recipient: transfer.donor_release
  pending_donor --> approved: transfer.donor_release_outbound
  pending_recipient --> approved: transfer.accept
  approved --> completed: transfer.complete
  pending_recipient --> cancelled: transfer.reject
  draft --> cancelled: transfer.cancel
  pending_donor --> cancelled: transfer.cancel
  pending_recipient --> cancelled: transfer.cancel
  approved --> cancelled: transfer.cancel
  completed --> [*]
  cancelled --> [*]
```

## 4. Рёбра

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `transfer.initiate` | `[*]` → `draft` | у ученика есть активный эпизод `idt_school_enrollments` в `from_school` (если донор на платформе); `from_school_id` и `to_school_id` не совпадают; нет другой нетерминальной transfer-строки того же ученика с той же парой школ | родитель; админ донора или приёмника (по обращению семьи) | создать `idt_student_transfers(status=draft, initiated_by, reason?, requested_at)`; `from_enrollment_id` = активный эпизод донора |
| `transfer.submit` | `draft` → `pending_donor` | `from_school_id` NOT NULL (донор на платформе) | инициатор заявки; админ вовлечённой школы | `ntf_` `category=enrollment` админам донора |
| `transfer.submit_external_donor` | `draft` → `pending_recipient` | `from_school_id` IS NULL И `to_school_id` NOT NULL (донор вне платформы — его подтверждение не собирается) | инициатор; админ приёмника | `ntf_` `category=enrollment` админам приёмника |
| `transfer.donor_release` | `pending_donor` → `pending_recipient` | `to_school_id` NOT NULL; `from_enrollment_id` указывает на строку `is_active=true` | админ/секретарь донора; fallback — платформенный админ (edge-case 6) | зафиксировать согласованную дату выбытия и `exit_order_id` (ссылка на `idt_enrollment_orders`, D-12); `ntf_` `category=enrollment` приёмнику и инициатору |
| `transfer.donor_release_outbound` | `pending_donor` → `approved` | `to_school_id` IS NULL (приёмник вне платформы — принимать некому) | админ/секретарь донора | как у `donor_release`, без уведомления приёмника |
| `transfer.accept` | `pending_recipient` → `approved` | у ученика НЕТ активного эпизода в `to_school` (инв. 92; параллельные школы не в счёт — скоуп пары) | админ/секретарь приёмника (решение о местах — его компетенция, не Guard) | открыть приёмную строку `idt_school_enrollments(status=active, entry_basis=transfer_in, enrolled_at=согласованная дата)`; записать `to_enrollment_id`; начинается легальное двойное членство донор+приёмник (инв. 75, TR-паттерн сц.10); `ntf_` `category=enrollment` сторонам |
| `transfer.reject` | `pending_recipient` → `cancelled` | — | админ/секретарь приёмника | причина — в audit_log/строке (носитель — §7 №2); `ntf_` `category=enrollment` инициатору; новая попытка = новая заявка (`transfer.initiate`) |
| `transfer.complete` | `approved` → `completed` | если донор на платформе: `from_enrollment_id` задан и строка ещё `is_active=true`; если приёмник на платформе: `to_enrollment_id` задан и строка активна (инв. 95: completed обязан ссылаться на закрытую донорскую и открытую приёмную — закрытие донора и есть Action этого ребра) | админ приёмника; для outbound-ветки — админ донора | close донорских членств: школьная строка (`status=left`, `exit_basis=transfer`, `exit_order_id`, `left_at`), класс-строки (`left_reason=school_transfer`, инв. 9 канона), открытый эпизод отпуска `idt_enrollment_leaves` донорской строки, если есть (`ended_at` — перевод из `academic_leave`, edge-case 8; требование `FSM-08` §7 №1), ШКОЛЬНЫЕ секции донора `org_club_members` — close шагом процесса, внешкольные не трогаются (DP-11 сц.8, инв. 85); пост-шаги матрицы судеб DP-12 §2.3 (digest-строка контекста B — сервисный триггер; soc-членства донора close); всё остальное матрицы — бездействие по правилу (инв. 94); `completed_at`; `ntf_` `category=enrollment` сторонам |
| `transfer.cancel` | `draft \| pending_donor \| pending_recipient \| approved` → `cancelled` | — | инициатор (родитель); админ вовлечённой школы | если приёмная строка уже открыта (отмена из `approved`) — close её шагом отмены (`exit_basis=other`, edge-case 7); `ntf_` `category=enrollment` сторонам |

## 5. Edge-cases

1. **Ребёнок одновременно в 2+ школах, переводится ОДНА из них (§A т.3) —
   обязательный прогон против identity-модели P2.** Ученик в школах A и B;
   семья переводит его из A в C. Заявка скоуплена парой (`from=A`, `to=C`):
   Guard'ы `accept`/`complete` читают эпизоды только этих школ; членство B
   не проверяется, не закрывается и не упоминается (инв. 74; матрица судеб
   DP-12 §2.3 оперирует донором и приёмником). После `completed` ученик — в B
   и C. **Вердикт: identity-модель P2 выдерживает; двухзерновая модель
   (инв. 91) даёт процессу точные границы; D5 не затронут.**
2. **Переходное двойное членство донор+приёмник** — между `transfer.accept` и
   `transfer.complete` активны обе школьные строки; это легальное состояние
   (инв. 75; RAG:✅ `P1-platform-process-inventory` №3 — PowerSchool пара
   end/start enrollment), а не гонка. Атомарного close/open не требуется.
3. **Донор вне платформы** (переезд в город платформенной школы) —
   `transfer.submit_external_donor`; `from_enrollment_id=NULL`; `complete`
   закрывать у донора нечего. Отличие от `FSM-01`: `entry_basis=transfer_in`
   и связь с донором в отчётности движения (`gov_school_contingent_snapshots`
   считает admissions по `entry_basis` — delta-schema §1.1 №4).
4. **Приёмник вне платформы** — `transfer.donor_release_outbound` → `approved` →
   `complete` (закрывается только донор, `exit_basis=transfer`). Если семья НЕ
   называет приёмника — это `FSM-04` (выбытие, `exit_basis` по ветке), заявку
   перевода не заводить.
5. **Смена города** — частный случай: рёбра этого процесса + (при
   дистанционном продолжении в той же школе) смена `education_form` вне этого
   FSM (DP-12 сц.9). Комбинация «город+школа+класс одновременно» распадается
   на `transfer.*` + назначение класса у приёмника (`FSM-05`) — новых состояний
   не порождает.
6. **Донор молчит** (не исполняет `donor_release`). Юридически донор не имеет
   права вето на перевод по заявлению родителя (юр-грань 273-ФЗ —
   `[UNVERIFIED]`, адресат: юр-пакет волны); ребро подтверждает
   административную готовность (документы, дата), не разрешение. Разбор до
   корня: это дыра не схемы и не топологии, а исполнения — решается Policy:
   платформенный админ вправе исполнить `donor_release` по документам семьи
   (fallback уже в таблице рёбер). Таймер/SLA структурно не заводится
   (носителя нет и не требуется — эскалация ручная через обращение).
7. **Отмена после `accept`** — приёмная строка уже открыта; Action `cancel`
   закрывает её (`exit_basis=other`) — ученик в приёмнике фактически не учился
   либо прекращает; журнал приёмника за прожитый период неприкосновенен
   (инв. 9/19 канона — история не стирается).
8. **Донорский эпизод в `academic_leave`** — перевод из отпуска легален:
   Guard'ы читают `is_active=true` (истинно для `active` и `academic_leave` —
   оба «активный эпизод», инв. 92); `complete` закрывает строку штатно,
   открытый эпизод отпуска `idt_enrollment_leaves` закрывается тем же шагом
   (`ended_at`).
9. **Класс приёмника не определён к `complete`** — школьная строка приёмника
   живёт без класс-строки (инв. 91 требует школу для класса, не класс для
   школы); назначение класса — `FSM-05` по готовности. Ученик числится,
   в ростерах не состоит.
10. **Встречные заявки / дубль** — Guard `initiate` блокирует вторую
    нетерминальную заявку той же пары школ; заявки РАЗНЫХ пар (A→C и B→C у
    ребёнка из двух школ) легальны и независимы.

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Состояние процесса | `idt_student_transfers.status` + `initiated_by`, `reason`, `requested_at`, `completed_at`, `from/to_school_id`, `from/to_enrollment_id` | delta-schema §1.1 №12 (DP-12 D-2) |
| Донорское членство | `idt_school_enrollments`: close (`status=left`, `exit_basis=transfer`, `exit_order_id`, `left_at`) | DP-12 D-12 (замена прежнего `exit_order_ref`) |
| Приёмное членство | `idt_school_enrollments`: open (`entry_basis=transfer_in`, `enrolled_at`) | delta-schema §1.1 №11 |
| Класс-строки донора | `idt_student_enrollments.left_reason=school_transfer` | delta-schema §1.2 №22 (DP-12 D-4) |
| Секции донора | `org_club_members` close (школьные), внешкольные не трогаются | delta-schema §1.1 №7; DP-11 сц.8 |
| Судьбы остальных данных | матрица DP-12 §2.3 — исчерпывающий канон (инв. 94) | `domains/DP-12_transitions-data.md` |
| Уведомления | `ntf_preferences.category=enrollment` | канон §3.9 |
| Аудит | `audit_log` | канон §1 |

**Финализация `StudentTransferStatus` (владелец — этот FSM, delta-schema §5 /
D13):** провизорный набор `draft, pending_donor, pending_recipient, approved,
completed, cancelled` **подтверждён без изменений — 6 значений, финал**.
Решения, закреплённые топологией: (а) подтверждения СТРОГО последовательны —
донор, затем приёмник (зеркалит CCSD-цепочку и пару end/start, RAG:✅
`P1-platform-process-inventory` №3/№17; параллельный сбор дал бы приёмную
строку до фиксации даты выбытия); (б) отдельного статуса «отказано» нет —
отказ приёмника терминален в `cancelled`, различение «кто прервал» — по
имени ребра в audit_log (`transfer.reject` vs `transfer.cancel`), не по
значению enum (анти-дубль семантики).

## 7. Delta-candidates (для P6)

| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `idt_student_transfers.+agreed_exit_date date?` и `+exit_order_id → idt_enrollment_orders` (D-12 заменила прежний `exit_order_ref`) | `donor_release` фиксирует согласованную дату выбытия и ссылку на акт ДО того, как донорская строка закрыта (`complete`); носитель согласуется с DP-12 D-12 | additive date + FK по действующей D-12 |
| 2 | `idt_student_transfers.+resolution_note str(200)?` | причина отказа приёмника / отмены — родителю в уведомление и в разбор; `reason` занят обоснованием самой заявки | additive nullable колонка |

## 8. AC (Given / When / Then)

- **AC-1 (happy-path, обе школы на платформе).** Given заявка A→C прошла
  `submit → donor_release → accept` (открыта приёмная строка C,
  двойное членство A+C активно); When админ C исполняет `transfer.complete`;
  Then строка A закрыта (`exit_basis=transfer`), класс-строки A закрыты
  (`left_reason=school_transfer`), школьные секции A закрыты, строка C
  активна, `status=completed`, сторонам ушли `ntf_` `category=enrollment`.
- **AC-2 (отказ Policy).** Given заявка в `pending_recipient`; When
  `transfer.accept` пытается исполнить админ школы-донора; Then Policy
  отклоняет (право приёмника), состояние не меняется, попытка в audit_log.
- **AC-3 (отказ Guard).** Given заявка в `approved`, но `to_enrollment_id`
  пуст (приёмная строка не открылась из-за сбоя); When исполняется
  `transfer.complete`; Then Guard отклоняет с причиной (инв. 95 — completed
  без открытой приёмной строки невозможен), донорские членства НЕ закрыты.
- **AC-4 (multi-school: перевод одной из параллельных школ).** Given ученик
  активен в школах A и B; заявка A→C дошла до `complete`; When ребро
  исполнено; Then членство B не изменилось ни одним полем, ученик активен
  в B и C (инв. 74/75).
- **AC-5 (отказ приёмника).** Given заявка в `pending_recipient`; When админ
  приёмника исполняет `transfer.reject`; Then `status=cancelled`, донорские
  членства не тронуты, инициатору ушло `ntf_`, повторная попытка возможна
  только новой заявкой.

## 9. Открытые вопросы

— (нет. Видимость данных ученика приёмнику на стадии заявки — политика
межшкольной приватности, решением DP-12 §6.2 делегирована P4 (политики
контуров) и guard'ов этого FSM не меняет: Guard'ы читают только
enrollment-строки, не журнал; юр-грань «донор не имеет права вето» —
`[UNVERIFIED]`, адресат юр-пакет, топологию не меняет — edge-case 6.)
