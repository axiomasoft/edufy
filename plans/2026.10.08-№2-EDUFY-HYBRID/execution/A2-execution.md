# A2 — выполнение принятой детализации

2026-10-08. A1 принят (`8aed37a`, `7643a0a`); A2 detail Freeze 1 принят
(`daf3a58`). [Batches](A2-batches-draft.md), [artifact design](A2-artifact-draft.md),
[detail review](A2-detail-review.md) остаются нормативными. Весь A2 не принят.

По уточнению владельца дорогой основной контекст завершает сложную основу;
дальнейшая реализация — более дешёвые модели с узким владением и независимым
review. [40 отдельных заданий](cheap-models/README.md),
[очередь](cheap-models/prompts/first-batch-queue.md),
[координатор](cheap-models/prompts/coordinator-whole-program.md).

| Batch | Исполнитель / владение | Фактическое состояние / следующий gate |
|---|---|---|
| A2.0 | a2_design; compiler/fragments; compiler_repair `gpt-6.1-sol`; независимый foundation_review `gpt-6.1-sol` | typed compiler принят bounded; 33 PASS; 241 records, 40 A1 mapped, 2046 pending; source gate ещё не интегрирован |
| A2.1 | a2_design; app/Runtime, bootstrap, entrypoints/config/cache | independent B1–B5 исправлены; target fixtures 149 preflight + 51 framework checks; это не owner matrix |
| A2.2 | root; exact kernel / Platform split; независимый a2_kernel_review | 33 moves + 9 новых файлов, 2 exact Platform exports; 134 target assertions; бизнес-контракты B/C pending |
| A2.3 | дешёвые owner agents по 15 prompts; только собственные Modules и один fragment | registrations/foreign seams ещё не выполнены; общий API готов для старта |
| A2.4 | a2_artifact_design; Composer/artifacts/Docker; independent foundation_review | закрытый builder/projection contract проверен fixtures; 15 настоящих trees pending |
| Source floor | source_coverage `gpt-6.1-sol`; root independent bounded review | AST file/site inventory + conservative verifier, 11 host/target PASS; actual harness и semantic integration pending |
| A2.5 | отдельный cheap matrix author + независимый reviewer | runner/112 owner boots ещё не выполнены; prerequisite source closure и 15 trees |

Общие shapes заморожены Freeze 1. Fingerprint: SHA-256 canonical JSON
`{process: selected role object, records: referenced records map}`; map keys
сортируются рекурсивно, list order сохраняется, Unicode/slash не экранируются,
нет floats/selfdigest. Artifact `files` и `process_composition_sha256`;
runtime читает owner projection `runtime/composition.json`.

Declaration/boot/active-resolution closure обязательна. Inert body требует
named seam/admission и actual framework entrypoint invocation до чужого
autoload/effect. Arbitrary proof JSON/hash и accepted flag недостаточны.
Все source statuses pending, admission harness fail-closed.

Host PHP 8.4.1 / Composer 2.8.3; target fixtures PHP 8.5.8 / Composer 2.10.2,
image pinned. Task tooling project-read-only/network-none, без DB; не выдавать
host проверки за target boot. Actual SQL/resources grants — A3;
image layers/mixed releases — D3. Local package input blobs ignored и не
гарантированы новым checkout.

[Checkpoint и доказательства](A2-foundation-checkpoint.md). Следующий шаг —
source-gate integration и owner lanes; затем independent review, 15 trees,
112 cold/cached process receipts. A3 следует accepted A2. Вся программа активна.
