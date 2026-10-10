# A1 — атрибуция и новый канон

Статус: **выполнен после независимого review и исправлений**. Это результат
среза A1; bootstrap/roles/runner/contracts каркас A2–A5 и вся программа
остаются незавершёнными. Structure/behavior/release profiles не объявлены GREEN.

Канон: `architecture/manifests/` содержит modules/profiles/packages,
поимённые data objects, registrations и закрытые kernel source candidates.
Runtime ModuleRegistryReader и test selector читают JSON. Exact table map
не авторизует неизвестную таблицу по историческому префиксу; Markdown —
generated view/fixture compatibility. Scaffolder направляет к manifests.

Discovery: 21 modules, 15 profiles, 56 valid process pairs; 207 module,
2 root, 19 installed package migrations; 566 source objects, 3 805 data
links, 482 SQL calls, 44 source-backed dynamic candidates без неизвестной
атрибуции. Code discovery: 2 320 PHP files, 5 697 lexical/call/event links,
2 086 registrations, 181 exact dynamic sites и 388 outside-DAG occurrences.
Каждая найденная связь имеет source/hash/owner/target/owning slice/check
state; импорты не объявлены выполненными вызовами. 10 kernel source
candidates не дают wildcard access остальному Platform.

Независимый reviewer выявил и повторно проверил исправления RV01–05:
raw SQL/sequence/function/dynamic partition discovery; helper после down
через вызов up; parenthesized new; package/profile consistency; method-aware
K1 и scaffold registry guidance. [Review](A1-review.md).

Перенесены 33 FOUNDATION obligations с immutable source hashes: historical
25 done / 1 blocked / 7 todo сохранены; hybrid states отдельные. ADR-005 и
нормативные old/new/test transitions записаны для INV-83, retry, auth,
Files, module tests, artifact isolation и maintenance. Dataset/connection
budget 121/150 — стартовая непроверенная гипотеза для D, не capacity claim.
Package provenance/gaps зафиксированы; SocKit/C5 production proof blocked.

Адресный baseline на сохранённом snapshot `94bae3c`: 123/123 IDs,
121 PASS/2 historical RED, 0 warnings/errors/skips/risky; actual resource
identity/negative marker/cleanup PASS. BF-01 transfer audit → C1,
BF-02 architecture registration consistency → A2/A5. Baseline — старая
all-provider composition, не proof новых boundaries.

Final integration gate: catalog check/33 negatives/52 standalone PHP
assertions; data check/14 regressions; code strict check/26 parser assertions/
7 783 record-integrity checks; program input check; git diff check — PASS.
Точные команды/выходы (`../artifacts/A1/program/integration-checks.json`, removed from tree 2026-10-10).
Catalog receipt обновлена после data freeze с сохранением прежних hashes.
Baseline logs включаются в репозиторий через bounded ignore exception.

## Оценка и порядок следующих batches

Counts являются объёмом discovery, не оценкой числа реальных бизнес-вызовов.
Сроки без выполнения batches не назначаются. Порядок определяется зависимостями:

| Batch | Объём/риск по A1 | Зависимость и проверка |
|---|---|---|
| A2 selector/cache/artifact identity | 56 pairs; cached PHP/package hooks, V1/V2 | канон A1; pre-provider/pre-require negatives |
| A2 kernel и owner registrations | 21 providers, 2 086 registration candidates, eager foreign callbacks | selector/schema freeze; actual trace против manifest |
| A2 package/config/closed final source | 137 locked packages, 7 отсутствующих ecosystem labels; Identity→Chatom debt | kernel/registration closure; physical foreign-code denial |
| A3 owner migration/install graph | 228 migration inputs, 425 source FK declarations, partitions/functions/triggers | accepted composition manifest; actual PostgreSQL catalog/grants |
| A4 runner/fixtures | 21 module commands, V3 local FK closure, concurrency | A2/A3; actual resource/provider/migration traces |
| A5 contract/impact/CI | каждый concrete seam и explicit pending B/C handler | A4; real adapter serialization/unavailable/schema-break gates |

Дальнейшие owner branches по code references: C4 1 800; C1 1 567;
C5 731; C2 375; C3 326; B5 250; B2 171; C6 119; B4 103; B3 70;
composition A2 185. Это ориентир decomposition/review усилий; counts
включают повторные type/import наблюдения. Деньги/файлы/Identity/prescreen/
transport выделяются по инвариантам, не по частоте references.

Точный следующий шаг: A2 — обязательный selector, проверка cache identity
до cached PHP, закрытый kernel/owner registration и конечный source состав;
компактные задачи по непересекающимся путям, независимое review и cold/cached
matrix. A3 начинается только по принятому A2 manifest, без broad grants.

Пределы: bounded static extraction + ручные witnesses не являются полным
динамическим call graph. Actual application composition A2, schema catalog
A3, real owner protocols B/C и fault/load/release/recovery D остаются
обязательными доказательствами; найденный новый seam требует attribution.
