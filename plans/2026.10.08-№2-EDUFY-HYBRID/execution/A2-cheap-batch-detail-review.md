# A2 cheap batch — independent detail review

2026-10-08. Review детализации, **не acceptance реализации**. Scope: только
Edufy (`pwd` и Git root проверены), Freeze 1, §5/§7, bootstrap final source
criteria, source floor/report, текущий `A2-source-gate-detail.md`, source
Identity/Files, `A2-identity-detail.md` и `A2-files-detail.md`.
Реализация, тесты, commit/push не выполнялись. Чужие worktree edits сохранены.

## Findings и приоритет исправления

1. **Major — bootstrap cycle не разрешён.** Source detail:17–29 требует
   verified staged `artifact.json` для compiler acceptance; текущий
   `scripts/hybrid/artifacts.py:342` требует accepted source ещё до
   materialization, а `verify():455` также отвергает pending. Исполнение
   accepted → tree → verified artifact → accepted не имеет первого шага.
   Явно описать candidate materialization из pinned pending inputs,
   quarantined verification и последующее promotion. Candidate не является
   production artifact, не ослабляет production checks и не объявляется
   accepted до полного staged gate. Сохранить отдельные negative tests для
   попытки использовать candidate через обычный accepted путь.

2. **Major — требуется ациклическая identity при promotion.** Source
   detail:17–29 помещает bundle с SHA самого artifact обратно в compiler
   output (`composition.py:443`); существующий artifact receipt хеширует
   canonical composition/artifacts manifests (`artifacts.py:425`). Поэтому
   rebuilding того же accepted artifact после включения его SHA меняет input
   manifest hashes; без отдельной проекции возникает новая self-reference
   либо stale-canon acceptance. Описать точные build/subject/promotion inputs:
   acceptance bundle не входит обратно в hash subject/build canon, которым
   связан этот же artifact. Compiler сравнивает точные staged owner records,
   source/edges с текущим canon и отдельно проверяет acceptance provenance.
   Зафиксировать negative tests для stale canon и повторного promotion.

3. **Major — owner pending bindings несовместимы с compiler.** Identity
   detail §7 и Files detail «Named seams» требуют pending container admissions,
   но `composition.py:237` запрещает pending binding kind; `source_edges():164`
   тоже исключает binding из inert admission IDs, тогда как source floor
   `proof_schema()` его знает. Нужен минимальный explicit consistent contract
   для pending binding admission с reviewed executable semantics. Provider/config
   loading не становится pending и active record не маскирует pending operation.
   До этого owner fragments/coverage остаются pending.

4. **Major — прямое construction обходит предложенные container gates.**
   Identity detail §7/verification и Files detail «Named seams» перечисляют
   interface/concrete/alias container admissions, но не direct `new` и
   `app->build()`; beforeResolving callbacks принадлежат resolve(), а не
   универсальному constructor protocol. Concrete пример текущего source:
   `new Files\\Application\\ResolveDownload($registry)` → `resolve()` сначала
   выполняет `File::query()->find()`. Container hook не предотвращает этот DB
   эффект. Внести узкое constructor/method admission либо exact source-backed
   unreachable proof для каждого reachable пути; добавить actual negatives
   direct new/build/nested/alias. Не заменять admission direct requireCapability
   test или заранее бросающим fake handler.

## Подтверждённые стороны и owner условия

- Source detail сохраняет full staged PHP inventory, включая vendor,
  generated Composer и zero-reference files; authoritative target inspection
  вместо classmap из JSON; actual RuntimeRouter/RuntimeConsoleApplication
  entrypoints; fixed trusted runner, independently derived cases, named
  envelope, foreign absence/autoload/effect evidence и честные limits.
  Unsupported job/event/container/FSM/alternate scenarios остаются rejected.
  Literal/self/parent resolution не означает closure всех vendor/generated
  dynamic sites: неизвестные sites продолжают блокировать owner acceptance.
- Proof subject должен оставаться exact PHP/classmap/package/selected
  `{process,records}` до proof, без artifact receipt/proof self-hash. Candidate
  runtime identity следует описать отдельно от этого subject.
- Identity author detail сохраняет credentials/auth/session и локальные
  readers, removes Chatom, pins User auth model, replaces lifecycle registrar,
  leaves только Admin/API panels и переносит 13 school grant/panel files к
  SchoolOrg единственным владельцем. Root обязан закрепить nonoverlapping
  destination ownership до переносов. Membership unavailable возникает до
  User query, включая settings callback; merged-account denial сохраняется.
  Собственный Identity AccountRetentionClock interface устраняет foreign
  declaration edge; compatibility abstract остаётся string pending binding
  без foreign autoload. Container/callback probes — bounded evidence, не
  inert-edge acceptance до reviewed общего harness для этих механизмов.
- Files source имеет 12 bindings: исчезновение любого требует отдельной
  disposition. PendingByDefaultScanner никогда не становится clean.
  Preserve real lifecycle/erasure, retention reader, SQL exemption и
  ConnectionEstablished listener, включая specialized actual snapshots.
  `ResolveDownload::resolve` сначала делает DB query: до B3 pending admission
  должен быть на binding до original construction. Foreign attachableType
  admission нужен перед query во всех registry/method entrypoints, включая
  retention reader/hasAttachment; только visibility callback gate недостаточен.
  Настоящие owner-local пути сохраняются active.
- Files exact dependency proposal допустим как bounded design: физически
  move ровно BelongsToSchool, BelongsToSchoolScope, SchoolQueryBuilder в kernel,
  сохранив FQNs и единственный набор generic tenant guards; три AuditLog-specific
  update/delete/find clauses остаются Platform-local AuditQueryBuilder, выбранным
  через AuditLog::newEloquentBuilder override. Original exceptions остаются до
  SQL, kernel не имеет AuditLog refs. Exact common path ownership назначает root;
  required in-memory builder/model-selection checks не означают DB validation.
- Files detail opening «Accepted A2 detail implementation» следует заменить на
  собственный честный detail-pending status; source closure и owner verification
  ещё не приняты. Это замечание о формулировке, не acceptance реализации.

## Решение

Source gate и owner details требуют четырёх Major поправок выше. Owner implementation
acceptance и A2 completion не рассматриваются. После поправок нужен bounded
recheck изменённых секций, затем независимое review
реализации/семантики; 15 artifacts/112 boots остаются отдельным gate.
