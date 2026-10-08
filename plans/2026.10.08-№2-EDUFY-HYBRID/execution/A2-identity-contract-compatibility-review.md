# A2 school exports — independent Identity compatibility verification

2026-10-08. **PASS для ограниченной совместимости Identity после exact7 moves.**
Не final review всего batch, не source closure и не приёмка финального artifact.
Прочитаны ACTIVE/status, school contracts detail и принятый detail review.
Сначала проверены pwd/Git root/status; автор подтвердил стабильность источников
до сборки/запусков. Только Edufy; навыки/протоколы Swiss Knife Man не читались
и не применялись. Исходники, авторские receipts, manifests, status, Git не менялись.
Новые review receipts находятся в `artifacts/A2/identity-contract-compatibility/`;
сгенерированный stage — только ignored `storage/hybrid/identity-contract-compatibility/`.

## Реальные проверки

Независимо подготовлен stage с Identity, kernel48 и точными exports для consumer
identity. Existing project `composer-projection.php` plan/finalize/inspect построил
**75 locked packages**, свежий authoritative classmap, installed metadata и
autoload files; Composer validate/install dry-run/check-platform-reqs — exit0.
Это точная Composer dependency projection, а не прежний fixture из80 admitted
packages с вручную собранным loader из ignored root vendor metadata.

Сохранён реальный existing Identity probe body: actual RuntimeApplication,
Kernel/Identity/AzGuard register/boot, реальные container/callback/command paths.
Изменены только fixture path/loader и добавлены export assertions. Четыре новые
Identity declarations **initially unloaded** во всех отдельных cold processes;
до разрешения проверен лишь findFile без autoload. Reflection выполняется после
реальных probes и подтверждает exact package paths для SchoolMembershipReader,
SchoolMembershipData, SchoolPermissionReader и CrisisStakeholderReader.

| Process | Exit | Assertions | Exact unavailable cases |
|---|---:|---:|---:|
| http | 0 | 285 | 93 |
| worker | 0 | 285 | 93 |
| scheduler | 0 | 285 | 93 |
| console | 0 | 346 | 113 |

Сохранены default unavailable membership/permission adapters и точные named
envelopes, guards перед User query/constructor/callback, make/interface/concrete/
alias/nested/build/new/Container::call paths. Локальные credentials, hidden/casts,
Admin/API панели и account permission catalog проходят; Chatom declaration и
school/gov grant business source отсутствуют. Console выполняет20 pending
Command::run без original class construction и active local guard:catalog.

В каждом процессе14 build/new constructor cases без remote port resolution;
шесть consent read paths достигают отдельно посчитанной локальной DB boundary,
не разрешая bound throwing AuditPort. SQL/connection не исполняются, fake data
не возвращаются. Основные наблюдаемые effects/foreign-autoload counters — ноль.
Stage имеет только Modules/Identity; Composer classmap не содержит foreign
SchoolOrg/Contingent/Government/Platform/AiCore providers или Chatom contract.

Семь новых declarations имеют exact original hashes, wire_ready=false и удалённые
original paths. Для Identity diff содержит только четыре declaration deletions;
его executable/config/provider source не изменён. Existing2 Platform exports,
Kernel48 manifest и composer.lock byte-identical Git HEAD. Lock SHA256:
`8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4`.
`git diff --check` — exit0.

## Команды и provenance

Фактически запущены из repository root:

```sh
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/identity-contract-compatibility/run-compatibility.py
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/identity-contract-compatibility/rerun-probes.py
git diff --check
```

Полные literal PHP argv и exits: `target-checks.json` и
`verified-projection-plan.json`. Target helper использует pinned image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`,
actual PHP8.5.8/Laravel13.31.0/Composer2.10.2; network none, readonly project,
только bounded task output writable. Composer executable SHA256:
`5ee7125f8a30a34d246cefdc0bc85b8a783b28f2aec968994118512350d28027`.
DB/dev services/global Docker objects не запускались; broad composer test не выполнялся.

Первый prepare+run дошёл до exit255 в дополнительном loader assertion:
Composer возвращает path с `/../`, сравнение сырых строк было некорректным.
Исправлено только review assertion на realpath; failed log/checks сохранены
`initial-probe-http.log` / `initial-target-checks.json`. Это ошибка harness,
не defect export. Последние четыре положительных role runs сохраняют cold
unloaded checks и не используют ранний Reflection preload.

Первый helper plan использовал одинаковые input/output Composer имена: поле
root_lock_sha256 наблюдало derived lock. Повтор plan с изолированными original
input filenames — exit0, правильный original lock hash выше; оба derived
Composer subjects byte-identical уже исполнявшемуся stage. Проверка записана
`verified-projection-plan.json`; root получил это ограничение helper provenance.

Evidence index SHA256:
`d546c8e8eb162f9750d4cb3734d0422884aef1be5126035f6626f0a8c8b3cef0`.
Final adapted probe SHA256:
`fae532bc918a8fb4a0d89cf5b897a477900e0c48cea30164ad05818440b233ed`.
Summary SHA256:
`ab87b10e4297032fb46d10e6919793c92c82822a4a8de5be78baafcf47ee2b80`.
`preservation.json`, `baseline.json`, per-role JSON/logs и Composer inspection
связывают источники/paths с этими receipts; авторские/root файлы не переписывались.

## Границы результата

Fixture сохраняет manually selected framework provider set и RuntimeSelection
без production preflight/artifact receipt. Даже refreshed authoritative Composer
metadata не делает его final closed artifact. Generic effect counters не являются
полной инструментализацией framework; конкретные DB/constructor/callback traps
доказывают перечисленные пути. Только cold processes; cached matrix не запускалась.
Все source owners остаются pending. School execution review выполняет отдельный
reviewer, exact export/common audit — root; здесь новых owner findings не найдено.
