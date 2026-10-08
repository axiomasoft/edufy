# A2 foundation checkpoint и передача

2026-10-08. Это проверенная техническая основа для дальнейшей реализации,
**не завершение A2 или всего плана**. Исходное состояние сохранено/отправлено
`94bae3c`; detail `daf3a58`. Рабочая ветка `feat/edufy-hybrid-2026-10-08`.
Точный checkpoint commit устанавливается через `git log` по сообщению
`feat(hybrid): checkpoint isolated runtime foundation and cheap-model handoff`.

## Реализовано и проверено

- Exact kernel: 42 файла (33 физических перемещения с сохранением FQN,
  9 новых registrar/registry/provider), отдельные 2 Platform exports;
  сохранена семантика settings/lifecycle и order-dependent retention.
  [Независимое review K1–K3](A2-kernel-review.md), 134 target assertions.
- Runtime selector до Composer/cache PHP, owner/process provider admission,
  guarded compiler/cache seal, атомарная whole-bundle публикация и locks;
  штатные native cache handles не обходят seal. Auth/queue/view paths явно
  unavailable до соответствующих B/C contracts. [Review B1–B5](A2-bootstrap-review.md),
  root repeated target PHP 8.5.8: 149 preflight + 51 framework assertions, 5 cache files,
  4 concurrent writers / 200 iterations. Это fixtures, не реальные owners.
- Typed composition compiler и 15 начальных owner fragments, 56 process
  compositions; independent review R1–R3 закрыт после 33 regressions.
  241 records / 40 из 2086 A1 атрибутированы / 2046 pending.
  Schema settings/attachment provider required согласован root после review.
- Offline locked Composer projection, authoritative installed/autoload metadata,
  exact pinned package inputs, source-free Docker build contract.
  Target PHP 8.5.8 / Composer 2.10.2: 75-package fixture; validate,
  zero-op install, platform checks, детерминизм и foreign-file negatives.
  [Independent bounded review](A2-catalog-artifact-review.md).
- AST source inventory/verifier floor, 11 host и reported target PASS.
  [Root bounded review](A2-source-coverage-review.md); вся inert acceptance
  намеренно запрещена до реального harness. Не интегрирован в artifact verifier.
- [40 самостоятельных промптов](cheap-models/README.md) с path ownership,
  dependencies, acceptance и independent review для всей оставшейся программы.
  Более дешёвые модели уже выполнили compiler fixes, source floor, prompt pack
  и независимое compiler/artifact review.

## Доказательства и ограничения

[Checkpoint receipts](../artifacts/A2/checkpoint/evidence-index.md),
[root integration checks](../artifacts/A2/checkpoint/integration-checks.json).
Все проверки перечислены с настоящими commands/toolchains; no DB/app boot
в root integration pass. Strict compiler ожидаемо RED на неполной coverage.
Dev database не использовалась, целевые containers сняты после проверок.

Полная source classification, actual inert-entrypoint proof, 15 production
owner trees и 112 cold/cached boots **ещё не выполнены**. Existing accepted
status/hash не доказывает отсутствующих edges. Все owner source statuses
pending; не переворачивать их ради build. БД roles/full owner FK schemas,
JSON delivery, Identity/K1, Files/K2, product migration и release/recovery —
следующие A3–D4. SocKit production отсутствует, C5 blocker сохранён.
Library/Tutoring skeleton не получают behavior readiness.

82 package input snapshots (233 MB) локальны/ignored; новый checkout должен
получить собственный explicit receipt matching root lock. Новые owner edits
требуют обновления source hashes и manifests из immutable checkpoint, без
переписывания исторического A1 evidence. Проект ещё не готов к обычному запуску.

## Точный следующий шаг

Открыть [coordinator](cheap-models/prompts/coordinator-whole-program.md) и
[first batch](cheap-models/prompts/first-batch-queue.md). Первая dependency —
[complete source gate](cheap-models/prompts/00-source-coverage-gate.md): использовать
существующий scanner/floor, интегрировать semantic verifier и actual entrypoint
harness. Параллельно owner agents по непересекающимся Module paths; общий код
остаётся одному интегратору. Затем independent acceptance, 15 trees и 112 boots.
После этого A3 → A4 → A5 и дальнейшие зависимости B/C/D. Детализация,
review, implementation, independent review/fixes и acceptance обязательны
для каждой фазы. Не объявлять whole plan complete по этому checkpoint.
