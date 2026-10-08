# A2 — проверенный checkpoint первой дешёвой группы

2026-10-08. Продолжение `55c650f`, отдельная ветка
`feat/edufy-hybrid-2026-10-08`. Это bounded checkpoint; весь A2/план не завершён.
Все реализации этой группы выполнили `gpt-6.1-sol` high; root интегрировал
зависимости, canonical manifests и проверенные evidence. A1 остаётся done.

## Проверенный результат

- Identity: local credentials/auth/session, User без Chatom, собственный
  account clock, локальные registrations; 13 school grants/roles реально
  перенесены в SchoolOrg. Consent reads локальны, audit-dependent writes и
  foreign operations unavailable до разрешения зависимостей/SQL.
  Реальный `Container::build()` обход исправлен lazy union ports и method guards.
  Свежий [project-only reviewer](A2-cheap-first-batch-final-review.md):
  http/worker/scheduler по285 checks, console346, 16 supplementary,4 negative
  mutations,86 lint; источники/evidence сверены. Это fixtures, не owner matrix.
- Files: реальные12bindings и local lifecycle/retention/SQL registrations;
  scanner Pending/явно Skipped, никогда fakeClean; owner callbacks/admission
  проверяются до foreign lookup/effects. [Independent review](A2-files-implementation-review.md):
  четыре роли по98, tenancy23, container/factory19 supplementary assertions.
- Единственная technicaltenant implementation:3exactfiles moved Platform→kernel,
  kernel45; AuditLog-specific update/delete/find остаются Platform-local.
  Исходные42 kernel records сохранены. Composer изменён только classmap3paths;
  lock hash прежний, packagepins не требуют изменения.
- Shared source mechanisms: schema0 quarantine candidate, acyclic build/subject/
  promotion projection, schema1 publish только после full staged gate, trusted
  actual route/console runner, повторный ASTscan всехPHP/vendor/generatedbytes.
  Typed binding/ability/handler callable и symbolic literal witness проверяются.
  [Independent source review](A2-source-gate-implementation-review.md):
  framework8, source13host+13target, typed36; actual typed artifact pipeline
  host/target и negative mutations. Legacy class-only/vendor-source bug исправлен.
- Common composition regenerated:333records,81 из2086 A1attributed,2005pending;
  canonical21modules/15profiles/56processpairs. Allsource statuses pending.
  [Root integrated checks](../artifacts/A2/first-batch/root-integration-checks.json):
  catalog,36typed,13source,4staged unit/pipeline,134kernel проходят;
  structural compiler проходит, strict ожидаемо RED на incompletecoverage.

Реальные tests — pinned PHP8.5.8/Laravel13.31 offline read-only tooling; все
DB-free. Root standalonechecks PHP8.4.1 явно отделены. Авторские и независимые
probe receipts не равны production bootstrap/cache/source proof.

Raw reviewer move diffs содержали пробелы в unified-diff syntax; cached diff
check корректно остановил commit. Root сохранил3original byte-identical diffs
в deterministic gzip, original evidence index и compression ledger. Исходники
и проверки не менялись; новый index указывает на archives, decoded SHA совпадает
с оригиналом. Originaldiffs также сохранены в ignoredtaskoutput.

## Открытые зависимости

Full staged projection:5408PHP (5380vendor+10generated),140646sites,
28400unresolved,0parseerrors. Каждый файл/сайт присутствует; semanticclosure
**RED**. Первые19724unknown — functioncalls: следующая cheap задача должна
учесть source declarations, imports и PHP namespace/global fallback, без
вымышленной доступности conditional declarations. Затем391dynamicclass,
1197dynamicfunction и1649resolverarguments требуют exact audited mechanisms.
Source gate не принимает unknown или произвольный proofJSON. Container/job/
callback semantics и специализированные registry traces ещё требуют fullgate;
RetentionReader factoryprovenance/specialized SQLtrace остаются отдельной
интеграционной задачей. Не выдавать partialguard/probe за closure.

Historical HEAD candidate отвергал stale CacheIdentity artifact sourcehash.
Root обновил positive manifest из immutable source checkpoint `51a4b2def5853774bb248e66023be611435874c9`;
1954 unique source hashes проверены непосредственно из Git blobs.
[Pin refresh receipt](../artifacts/A2/first-batch/source-pin-refresh.json).
Даже обновлённый pending candidate не productionartifact/не ownerGREEN.
15finaltrees,112actualcold/cachedboots, A3–D4 и SocKit blocker остаются открыты.
Source function research выполнен Perplexity и сверяется с PHP/PHP-Parser
первичными источниками; [research](../research/a2-source-resolution.md).

## Процедурная коррекция

Первичный Identity reviewer лишне прочитал SwissKnifeMan skill вопреки заданию;
это раскрыто в его отчёте. Его review не использован как единственное итоговое
основание: свежий reviewer без Swiss/Insiders независимо повторил source,
фактические target probes, mutants и hashes. Новые исполнители получают запрет
читать/применять Swiss skills. Insiders не читался/не менялся.

## Точный следующий шаг

После immutable source commit — refresh artifact source pins, новый doc/manifest
commit и push/hash verification. Затем [source functions/constants batch](cheap-models/prompts/00a-source-functions-constants.md),
independent detail/implementation review, реальные pending candidates и
remainingownerprompts. Allphaseacceptance остаётся по plan A→B→C→D,
не по этому checkpoint. Ни approvedflag, ни placeholder, ни fake green не
заменяют отсутствующий результат.
