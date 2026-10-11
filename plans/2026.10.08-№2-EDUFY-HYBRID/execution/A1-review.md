# Независимое implementation review A1

Дата: 2026-10-08. Reviewer `/root/a1_review_catalog_data` не является автором
catalog/data/code-ledger/baseline или normative/budget реализаций.
Review read-only: воспроизведены pure checks, изучены реальные sources и
артефакты; Laravel/DDL/baseline заново не запускались.

## Принято в ограниченном scope

Catalog: 21/15/56, 168 exact source tables, unknown-table denial, package
metadata/provenance; 33 historical obligations без изменения истории.
Normative transitions и 121/150 connection budget приняты как статические
inputs; runtime/load readiness ими не подтверждается.

Baseline `a1_legacy_20261008g`: 123 discovery/JUnit/started IDs независимо
сверены оригинальным pure ModuleTestSelection parser; 121 PASS/2 historical
RED, 0 warnings/errors/skips/risky. Совпали archive/runtime snapshot,
supplement/tooling, composition input и 226 migration hashes. Trace71
providers/22paths/226files, actual DB-marker reject до test DDL и own-resource
cleanup подтверждены логами. Новых baseline blockers нет. BF-01 Contingent
принадлежит C1; BF-02 composition consistency — A2/A5.

## Findings и текущая обработка

| ID | Severity | Finding | Исполнитель/состояние |
|---|---|---|---|
| RV-A1-01 | P2 | Data discovery пропускает sequence/function references и dynamic raw SELECT; nextval(set_value_revisions), partition FROM. Up-reachable helper replaceStatusDomain после down также теряется | a1_data: исправление и parser regression, затем repeat review |
| RV-A1-02 | P3 | Scaffolder предлагает редактировать generated Markdown registry | root: инструкция и существующий assertion исправлены, PHP lint/pure guidance check PASS; повторная сверка pending |
| RV-A1-03 | P2 | Package references всегда local, в том числе Identity→community Chatom | a1_links: profile-aware classification исправлена, negative invariant добавлен; repeat review pending |
| RV-A1-04 | P2 | `new ($policy->model())` lifecycle sites отсутствуют в dynamic discovery/witnesses | a1_links: parser/site witness regression в работе |
| RV-A1-05 | P2 | Весь mixed CanonicalAccountResolver interface становится K1, включая historyIds/effectiveId | a1_links: method-aware API/K1 split в работе |
| RV-A1-06 | note | Catalog verification receipt содержит stale data-manifest hash после интеграции | root: обновить все receipts после final source freeze, не выдавать старую receipt за current proof |
| RV-A1-07 | note | Ссылки отчётов на gitignored logs потеряются после checkout | root: bounded artifacts/.gitignore [removed from tree 2026-10-10] исключение добавлено; проверить staging всех referenced logs |

Findings относятся к completeness/attribution A1. Исправления настоящего
bootstrap, role grants, protocols и business scenarios остаются A2–D и не
смешиваются с parser repair. Генератор/strict PASS не доказывает отсутствие
ещё не обнаруженных source paths; review уже выявил такие примеры.

Повторное независимое review: **RV01–RV05 закрыты**, новых blocking
findings нет. По исходникам и regenerated artifacts подтверждены все
контрпримеры и negative regressions; data/link receipts актуальны.
Catalog receipt обновлена интегратором после final data freeze. Evidence
logs сохраняются в Git. Combined gate и результаты —
[A1-completion](A1-completion.md). A1 допущен к закрытию; это не весь план.
