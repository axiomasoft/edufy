---
tags: [edufy, design, fsm, statecraft, education-form, attestation, family-education, process-spec]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.3
process: form
moved-from: plans/EDUFY-2/root/10_design/processes/FSM-10_education-form-change.md
---

# FSM-10 — Смена формы обучения + аттестационный цикл (`form`)

## 1. Контекст процесса

Смена формы обучения (очная/заочная/дистант — кандидат P1.6 №11) и переход на
семейное обучение/самообразование-экстернат с периодической аттестацией
(кандидаты P1.6 №8, №14) — оба research-предугаданных процесса, которых нет
явно в ТЗ (§B т.6, §E т.15), но структурно готовы фундаментом P2 (DP-12 §5
№8/№11/№14). Slug — `form`.

**Форма процесса:** композиция из двух машин (эталон формы — `FSM-03` §5
канона): машина A — сама форма обучения (единственное мутируемое поле, без
history-таблицы — DP-12 сц.11 явный вердикт «UPDATE + audit_log»); машина B —
аттестационные эпизоды (короткие класс-членства), нужны ТОЛЬКО когда форма ∈
`{family, self_education}` (DP-12 сц.5).

**Граница с `FSM-04` (выбытие, P3.2):** если семья уходит на семейное
обучение и ПОКИДАЕТ платформенную школу вовсе (`idt_school_enrollments.status=left`,
`exit_basis=family_education` — значение УЖЕ есть в `EnrollmentExitBasis`,
delta-schema §5) — это `FSM-04`, не этот процесс. Этот FSM владеет ТОЛЬКО
сценарием, где ученик ОСТАЁТСЯ формально зачислен в школе (для периодической
аттестации через НЕЁ), меняя `education_form` на школьной строке без её
закрытия. Разница ролей: `FSM-10` — «форма меняется, школа та же»; `FSM-04` —
«школа больше не ведёт ученика вовсе».

**Границы с прочими FSM:**
- переезд как ПРИЧИНА смены на дистант — `FSM-07` (`relocation.classify` →
  маршрут «дистант»), эта спека — сам механизм, не причина;
- зачисление СРАЗУ с формой `family`/`self_education` (без класс-строки) —
  `FSM-01` edge-case 5, уже покрыто, этот FSM не повторяет `entry`-ветку —
  только СМЕНУ формы у уже зачисленного ученика.

**Носители состояния (композиция):**
- Машина A: `idt_school_enrollments.education_form` (delta-schema §1.1 №11);
- Машина B: `idt_student_enrollments` (класс-зерно) — короткие аттестационные
  строки, `left_reason=attestation_end` при закрытии (delta-schema §1.2 №22).

**Источники:** DP-12 §0 сц.5, §2 №8/№11/№14, §5 №8/№11/№14, §6.1 (открытый
юр-вопрос форм обучения); `findings/P1-synthesis-inputs.md` «Входы для P3»
№8/№11/№14 (RAG:✅ P1.1 №7/№13/№6 — IC R20 семейное обучение, снято
2026-07-11; экстернат — `[UNVERIFIED]` у платформ, P1.1 №6); инвариант 91
(`root/delta-schema-v2.md` §2, D13).

## 2. Роли / акторы

| Актор | Откуда право | Участие |
|:--|:--|:--|
| Родитель | подтверждённый `idt_parent_links` | инициирует смену формы обращением к школе; заявляет период аттестации |
| Школьный админ/секретарь | `idt_school_staff` | `form.change`, `form.switch_to_alternative`, `form.return_to_regular`, `form.attestation_open`, `form.attestation_close` |

## 3. Состояния

### 3.1 Машина A — форма обучения (`idt_school_enrollments.education_form`)

| State | Носитель | Семантика | Терминал |
|:--|:--|:--|:--|
| `full_time` | `education_form=full_time` | очная (баланс по умолчанию, задаётся `FSM-01`) | нет |
| `part_time` | `education_form=part_time` | заочная | нет |
| `distance` | `education_form=distance` | дистанционная (в т.ч. по маршруту `FSM-07`) | нет |
| `family` | `education_form=family` | семейное обучение, числится для аттестации | нет |
| `self_education` | `education_form=self_education` | самообразование/экстернат, числится для аттестации | нет |

Все пять — не терминалы этого FSM (форма меняется туда-обратно сколько угодно
раз; терминальность школьного контекста задают `FSM-02`/`FSM-04`, не эта форма).

### 3.2 Машина B — аттестационный эпизод (`idt_student_enrollments`, только
при форме ∈ `{family, self_education}`)

| State | Носитель | Семантика | Терминал |
|:--|:--|:--|:--|
| `attestation_active` | класс-строка `is_active=true` | ученик числится для прохождения промежуточной аттестации; отметки — `jrn_marks` штатно (класс-зерно как носитель class_subject_id, DP-12 §0) | нет |
| `attestation_closed` | класс-строка закрыта, `left_reason=attestation_end` | период аттестации завершён | **да** (для эпизода; следующий период — новая строка) |

```mermaid
stateDiagram-v2
  full_time --> part_time: form.change
  full_time --> distance: form.change
  part_time --> full_time: form.change
  part_time --> distance: form.change
  distance --> full_time: form.change
  distance --> part_time: form.change
  full_time --> family: form.switch_to_alternative
  full_time --> self_education: form.switch_to_alternative
  part_time --> family: form.switch_to_alternative
  distance --> family: form.switch_to_alternative
  family --> full_time: form.return_to_regular
  self_education --> full_time: form.return_to_regular
  family --> self_education: form.switch_to_alternative
  self_education --> family: form.switch_to_alternative
  [*] --> attestation_active: form.attestation_open
  attestation_active --> attestation_closed: form.attestation_close
  attestation_closed --> [*]
```

## 4. Рёбра

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `form.change` | (машина A) `full_time \| part_time \| distance` → любая из этих трёх (не текущая) | — | школьный админ/секретарь (по обращению родителя) | `UPDATE education_form` + `audit_log` (без history-таблицы — DP-12 сц.11); класс-строка НЕ закрывается (ученик остаётся в ростере класса при любой из этих трёх форм); `ntf_` `category=enrollment` родителю |
| `form.switch_to_alternative` | (машина A) `full_time \| part_time \| distance \| family \| self_education` → `family \| self_education` (не текущая) | если ИЗ `full_time/part_time/distance` — активная класс-строка существует (закрывается Action'ом) | школьный админ/секретарь (по заявлению родителя) | `UPDATE education_form`; если источник — очная/заочная/дистант: close текущую класс-строку (носитель причины закрытия — Delta-candidate №1, см. §7); файр машины B `form.attestation_open` этой же транзакцией (композиция §5 канона `00_FSM_PATTERN.md`); `ntf_` `category=enrollment` родителю |
| `form.return_to_regular` | (машина A) `family \| self_education` → `full_time` (заочная/дистант при возврате — тем же ребром, целевая форма определяется решением школы, не отдельными рёбрами) | назначен класс приёма (аналог Guard (в) `enrollment.activate`) | школьный админ/секретарь | `UPDATE education_form=full_time`; open НОВУЮ класс-строку (инв. 9); файр машины B `form.attestation_close` (если есть открытый аттестационный эпизод) этой же транзакцией; `ntf_` `category=enrollment` родителю |
| `form.attestation_open` | (машина B) `[*]` → `attestation_active` | форма школьной строки ∈ `{family, self_education}` (Guard читает связанную школьную строку — легально: атрибут subject, не актора) | школьный админ/секретарь | создать `idt_student_enrollments(is_active=true)` на период аттестации |
| `form.attestation_close` | (машина B) `attestation_active` → `attestation_closed` | — | школьный админ/секретарь | close строку (`left_reason=attestation_end`); исход (сдана/не сдана) — читается из `jrn_marks` периода, отдельного поля FSM не заводит (аналог derivation-паттерна retention, DP-12 сц.6) |

## 5. Edge-cases

1. **Ребёнок одновременно в 2+ школах, форма меняется в ОДНОЙ (§A т.3) —
   обязательный прогон против identity-модели P2.** Ученик активен в школах A
   и B; `form.change`/`form.switch_to_alternative` исполняется школой A.
   Guard/Action скоуплены школьной строкой A: форма школы B, её класс-строки
   и аттестационные эпизоды не читаются и не меняются. **Вердикт:
   identity-модель P2 выдерживает; D5 не затронут.**
2. **Экстернат (кандидат №14) — та же механика, что семейное обучение.**
   Единственное отличие — значение `education_form=self_education` вместо
   `family`; топология, Guard, Action и машина B идентичны (`form.switch_to_alternative`/
   `form.attestation_*`); юр-грань точных обязанностей школы по 273-ФЗ — `[UNVERIFIED]`
   (DP-12 §6.1), топологию не блокирует.
3. **Простая смена формы БЕЗ выхода на аттестацию** (очная↔заочная↔дистант) —
   `form.change`, класс-строка не закрывается ни разу (ученик остаётся в
   ростере при всех трёх формах); машина B не участвует.
4. **Переключение между `family` и `self_education` напрямую** (без
   промежуточного возврата в очную) — легально одним `form.switch_to_alternative`;
   открытый аттестационный эпизод НЕ закрывается автоматически (продолжается
   при новой форме) — обе целевые формы используют одну и ту же машину B.
5. **Возврат к учёбе посреди аттестационного периода** (семья передумала до
   завершения текущей аттестации) — `form.return_to_regular` файрит
   `form.attestation_close` НЕЗАВИСИМО от того, сдана аттестация или нет; исход
   («не завершена») читается из `jrn_marks` (частичные/отсутствующие отметки
   периода), отдельного guard-условия «аттестация обязана быть завершена
   перед возвратом» НЕ вводится — семья вправе вернуться к очной форме в
   любой момент (юр-грань — вне схемы).
6. **Комбинация с переездом** (`FSM-07`) — переезд классифицирован маршрутом
   «дистант»: далее исполняется РОВНО `form.change` (`→ distance`) этого FSM,
   новых состояний комбинация не порождает (ссылка по имени, канон
   `00_FSM_PATTERN.md` §5/§10).
7. **Полный уход с платформы на семейное обучение** — НЕ этот FSM: закрытие
   школьной строки (`exit_basis=family_education`) — `FSM-04` (P3.2); граница
   зафиксирована в §1 явно, чтобы P3.2 не дублировал эту топологию.

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Форма обучения | `idt_school_enrollments.education_form` | delta-schema §1.1 №11 (DP-12 D-1) |
| Аттестационный эпизод | `idt_student_enrollments` (класс-зерно, короткая строка) | delta-schema §1.2 №22 (DP-12 D-4) |
| Отметки аттестации | `jrn_marks` (штатный носитель, `class_subject_id` — DP-12 §0) | канон §1 (as-is) |
| Уведомления | `ntf_preferences.category=enrollment` | канон §3.9 |
| Аудит | `audit_log` (в т.ч. `form.change` без history-таблицы) | канон §1 |

**Финализация `EducationForm` (владелец — этот FSM для процессной части;
юр-детализация терминов — вне волны, DP-12 §6.1):** провизорный набор
`full_time, part_time, distance, family, self_education` — **процессно
достаточен, 5 значений, без изменений**; топология не требует шестого
значения (различие «семейное обучение» vs «экстернат» полностью покрыто
двумя существующими значениями, не отдельным статусом процесса).

## 7. Delta-candidates (для P6)

| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `ClassEnrollmentLeftReason` +значение `form_change` | `form.switch_to_alternative` закрывает АКТИВНУЮ класс-строку при переходе на `family`/`self_education` (ученик перестаёт быть в ростере класса, но школьная строка НЕ закрывается — отличие от всех существующих значений: `year_end`/`class_transfer`/`school_transfer` предполагают продолжение в другом классе/школе, `academic_leave` — временную паузу с известным возвратом в ТОТ ЖЕ класс-контекст, `withdrawal`/`attestation_end` — выход из школы либо конец аттестационного периода, не начало) | additive enum-значение |

## 8. AC (Given / When / Then)

- **AC-1 (happy-path, простая смена формы).** Given ученик `education_form=full_time`
  в школе A; When школа исполняет `form.change` (`→ distance`); Then
  `education_form=distance`, класс-строка не закрыта, аттестационная машина
  не участвует, родителю ушло `ntf_`.
- **AC-2 (happy-path, переход на семейное обучение + аттестация).** Given
  ученик `education_form=full_time` с активной класс-строкой; When школа
  исполняет `form.switch_to_alternative` (`→ family`); Then
  `education_form=family`, текущая класс-строка закрыта (Delta-candidate
  №1 `left_reason=form_change`), открыт аттестационный эпизод
  (`attestation_active`), родителю ушло `ntf_`.
- **AC-3 (закрытие аттестации и возврат).** Given ученик `education_form=family`
  с открытым аттестационным эпизодом; When школа исполняет `form.return_to_regular`;
  Then `education_form=full_time`, аттестационный эпизод закрыт
  (`left_reason=attestation_end`), открыта НОВАЯ регулярная класс-строка
  (инв. 9).
- **AC-4 (multi-school).** Given ученик активен в школах A и B; When школа A
  исполняет `form.switch_to_alternative`; Then форма и класс-строки школы B
  не изменены ни одним полем (инв. 74/75).
- **AC-5 (отказ Policy).** Given ученик в школе A на форме `family`; When
  `form.return_to_regular` пытается исполнить сотрудник школы B; Then Policy
  отклоняет, `education_form` не меняется, попытка — в audit_log.
- **AC-6 (экстернат — та же механика).** Given ученик `education_form=full_time`;
  When школа исполняет `form.switch_to_alternative` (`→ self_education`);
  Then топология идентична AC-2 (класс-строка закрыта, аттестационный эпизод
  открыт), различие — только значение `education_form`.
- **AC-7 (отказ Guard — класс приёма не назначен).** Given ученик
  `education_form=family` с открытым аттестационным эпизодом, класс приёма
  при возврате НЕ назначен; When школа исполняет `form.return_to_regular`;
  Then Guard отклоняет («назначен класс приёма», §4), `education_form`
  остаётся `family`, аттестационный эпизод остаётся открытым, новая
  класс-строка не создаётся.

## 9. Открытые вопросы

— (нет. Юр-детализация форм обучения и обязанностей школы по 273-ФЗ —
`[UNVERIFIED]`, решением DP-12 §6.1 делегирована юр-пакету волны, топологии
FSM не блокирует; исход аттестации читается из `jrn_marks`, отдельного поля
не заводит — решение §6, не открытый вопрос.)

## 10. Отметки чек-листа самопроверки (`00_FSM_PATTERN.md` §7)

| # | Проверка | Отметка |
|:-:|:--|:--|
| 1 | 10 канонических секций в порядке | ✅ |
| 2 | Уникальные имена рёбер `<process>.<verb>`, единый slug `form` | ✅ — обе машины в неймспейсе `form.*` (машина B — `form.attestation_open`/`form.attestation_close`, единый неймспейс композиции по §5 паттерна; исходный второй slug `attestation.*` устранён фиксом аудита P3) |
| 3 | Guard не упоминает акторов | ✅ |
| 4 | Policy не дублирует топологию/Guard | ✅ |
| 5 | Носитель каждого состояния — таблица.поле либо Delta-candidate | ✅ — Delta-candidate №1 закрывает единственный найденный пробел |
| 6 | Action перечисляет side-effects явно | ✅ |
| 7 | Mermaid синхронен таблицам (обе машины) | ✅ |
| 8 | Терминалы помечены; достижим терминал | ✅ (машина A — все состояния возвратны по конструкции процесса; машина B: `attestation_closed` терминал эпизода) |
| 9 | Multi-school прогон в Edge-cases | ✅ — edge-case 1 |
| 10 | Комбинации — ссылками на рёбра других FSM, без вложенных машин | ✅ — edge-cases 6–7 ссылаются на `FSM-07`/`FSM-04` по именам |
| 11 | ≥3 AC, happy-path + отказ Guard + отказ Policy | ✅ — AC-1/AC-2 happy-path, AC-5 отказ Policy, AC-7 отказ Guard (`form.return_to_regular`, «назначен класс приёма» — достижимый subject-Guard); покрытие усилено AC-4/AC-6 сверх минимума. (Исходная отметка ссылалась только на Guard `form.attestation_open` как «недостижимый в отрыве», игнорируя достижимые Guard'ы `form.return_to_regular`/`form.switch_to_alternative` — исправлено фиксом аудита P3) |
| 12 | Несущие внешние факты RAG:✅ либо [UNVERIFIED] | ✅ — P1.1 №6/№7/№13 (§1); юр-грань `[UNVERIFIED]` явно |
| 13 | 0 маркеров-заглушек | ✅ |
| 14 | Судьбы данных сверены с DP-12 §0 сц.5/§5, канон схемы не правился (кроме Delta-candidate, не DDL) | ✅ |
