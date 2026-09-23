---
id: D240
date: 2026-09-13
status: accepted
item: P3.1
items: [P3.1, P3.2, P3.3]
supersedes: []
superseded_by: null
---
## Решение

По прямому указанию владельца «выбери самый оптимальный вариант и продолжай» P3.1
следует P0.8: создаются `org_class_groups`, `org_class_group_members` и
`idt_class_subjects.group_id`, а не отсутствующие в каноне `org_study_groups` /
`study_group_id`. Группа хранит `academic_year_id` и nullable `class_id`, поэтому
может объединять учеников нескольких классов. B4 разделён на последовательные solo
запуски: P3.2 стартует только после terminal-результата P3.1.

Публичный резолвер состава остаётся в SchoolOrg Contracts. Фильтр активного
контингента реализует Contingent через этот порт, чтобы SchoolOrg не зависел от
Contingent и DAG модулей не менялся.

## Почему

P0.8, карта модулей и downstream P3 используют только `org_class_groups` и
`group_id`. Прежний текст P3.1 одновременно называл другую таблицу и оба значения
`group_id`/`study_group_id`, что делало D35 и F-39 неисполнимыми без выбора. Публичный
порт на стороне раннего модуля сохраняет направление SchoolOrg ← Contingent.
