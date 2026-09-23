# Open Questions — 2026.07.12-EDUFY-SCHOOL

Протокол: `plan-protocol` §3. Статусы: `Exploration` / `Decision pending (owner needed)` / `Resolved → D#`. Источник перекладки — реестр волны `~/Vaults/Brain/plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md` §5.

## OQ-2 — COI-guard «учитель = родитель своего ученика»

**Status:** Decision pending (owner needed)
**Суть:** нужен ли guard на пересечение `idt_class_subjects.teacher_id` × `idt_parent_links` × roster (учитель ведёт предмет у собственного ребёнка).
**Тип:** owner decision (дублируется `03_FOUNDER_DECISIONS.md` §3 п.4).
**Вход куда:** реализационный toggle в Journal/Contingent; **схему НЕ меняет**. По умолчанию — без guard (Could-фича карты), включается по решению основателя.
**Не блокирует:** P1–P6 (toggle-точка, не структурная зависимость).

## OQ-3 — приоритет согласия между несколькими законными представителями

**Status:** Decision pending (owner needed) — юр-пакет J5
**Суть:** при спорной опеке (152-ФЗ) — «последний пишущий перекрывает» другого законного представителя (last-writer-wins); `is_primary` не влияет.
**Тип:** юр-пакет (J5, `03_FOUNDER_DECISIONS.md` §2).
**Вход куда:** механика разрешения конфликта в Identity/consents (W1, P1.3). Реализация — last-writer-wins КАК ЕСТЬ; append-only-модель готова на оба юр-исхода (при вердикте «primary имеет приоритет» — доработка чтения «текущего», без миграции).
**Не блокирует:** P1.3 (реализуется базовый last-writer-wins; юр-вердикт меняет только правило чтения, не схему).

## OQ-4 — возрастной порог самостоятельного управления consents + age-gate DM

**Status:** Decision pending (owner needed) — юр-пакет J6
**Суть:** возрастной порог, с которого несовершеннолетний сам управляет `idt_consents` (Remind-паттерн) + age-gate 13+ на DM ученик↔учитель.
**Тип:** юр-пакет (J6, `03_FOUNDER_DECISIONS.md` §2). **Адресат-потомок реестром — EDUFY-COMMS** (DM age-gate). Порог самосогласия enforcement-ится в Identity (ЭТОТ план).
**Вход куда:** порог самосогласия — точка расширения авторизации записи консента в Identity (P1.3), число НЕ хардкодить до юр-вердикта; DM age-gate — политики Messenger (`set_`-ключи) в EDUFY-COMMS.
**Кросс-потомковая заметка (обязательна, D11):** enforcement распределён — Identity (порог самосогласия, здесь) + Messenger (DM age-gate, EDUFY-COMMS). Оба plan-design несут эту заметку.
**Не блокирует:** P1.3 (точка расширения оставлена; число за юр-пакетом).
