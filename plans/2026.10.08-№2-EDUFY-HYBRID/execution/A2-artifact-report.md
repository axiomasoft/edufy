# A2.4 — закрытый source/package artifact builder

Дата: 2026-10-08. **Implementation checkpoint, не приёмка A2.** Работы только
в Edufy. Insiders и соседние package checkouts не читались; Swiss Knife Man
не использовался. Коммиты исполнитель не создавал.

Реализованы `scripts/hybrid/artifacts.py`, `composer-projection.php`,
`build-owner-artifact.py`, `architecture/manifests/artifacts.json`; изменены
root Composer discovery/autoload и Docker build contract. Все прочие owner,
bootstrap, kernel и общие manifests принадлежат другим исполнителям.

- Builder читает immutable Git objects и explicit in-project package input
  receipt. Symlink/traversal, неподходящий owner, неизвестный package root,
  незавершённый source/admission ledger, несовпадение lock/source/package bytes
  отвергаются. Foreign contract допускается только exact exported file/hash.
  `artifacts.json.package_inputs` закрепляет root lock и record/tree hashes
  всех 82 production package inputs в source revision. Предоставленный
  snapshot receipt сверяется с этими committed pins; новый receipt сам по
  себе не разрешает заменить публичный пакет изменённой установленной копией.
- Package projector использует Composer matching `require/provide/replace`
  и branch aliases; сохраняет package records исходного lock, создаёт derived
  root/lock, fresh installed.json/php и authoritative autoload. Plugins,
  scripts, network и внешние repository defaults исключены. Target finalize
  требует strict validate, zero-operation install dry-run и platform checks.
- Receipt содержит согласованные с bootstrap hashes composition/selected
  process/source/packages/autoload/config/contracts и exact files. Builder
  проверяет холодный immutable tree; появившиеся runtime storage/cache files
  не включаются в image неявно. Cache matrix имеет отдельный receipt protocol.
- Root `composer.lock` меняет только content-hash; версии и package records
  сохранены. Root classmap пофайлово отражает kernel/contracts moves и требует
  окончательной сверки после завершения этих параллельных edits.
- Docker final stage наследует source-free runtime и имеет единственный COPY
  из named context `owner_artifact`. Старый exporter `../packages`, `*_PATH`,
  full Modules/vendor layer и Composer hooks при image build удалены.

## Выполненные проверки

`bash docker/tests/application-image-contract.sh`: PASS — source-free Docker
contract; три отрицательных мутации FROM/COPY/base source; четыре path/symlink
negatives; три archive traversal/symlink negatives; отсутствие external
package defaults и глобальных Composer discovery hooks.

Host tooling: PHP 8.4.1, Composer 2.8.3. Actual target tooling:
PHP **8.5.8**, Composer **2.10.2**, image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
`docker/compose.hybrid-tooling.yaml`: network none, readonly root/project,
единственные writable bind mounts — выбранные in-project task outputs,
без БД, ports и persistent volumes. `compose up` и `down` прошли.

Реальная projection проба roots framework + AzGuard core/context:
75 пакетов, 4 242 classes, 28 ordered autoload.files, 126 package/virtual
InstalledVersions names. Laravel `replace illuminate/*` и AzGuard
dev-main→0.3.x-dev→`^0.3` разрешены штатным Composer matching. На target
прошли strict validate, zero-op install dry-run, check-platform-reqs.
Отрицательные мутации удаления branch alias AzGuard и `replace` Laravel
отвергнуты с конкретным unsatisfied locked dependency.
Повторный finalize дал одинаковые bytes всех **6 231** vendor файлов.
Composer исключает `ext-*` virtual entries из InstalledVersions; verifier
учитывает это через PlatformRepository, не объявляет их missing packages.

На изолированном **checker fixture**, содержащем настоящую projected vendor
копию, metadata/files verification PASS (6 237 files). Добавление чужих
Identity User, Files File и `storage/foreign.php` отвергалось до исполнения
sentinel. Это проверка материализатора/metadata, **не boot school runtime**.
Локальная evidence: `storage/hybrid/a2-tooling/checker-proof.json`, target
invocation output/cleanup logs в task-owned подпапках того же каталога.

Два последовательных snapshot-packages запуска на сохранённом HEAD дали
82 одинаковых content-addressed package archives и одинаковый receipt:
`storage/hybrid/package-inputs/inputs-ff68bfbd54e4c4890b0fc08488154fc86a40cf7a03a4cb3dbf0e1f5d1d134871.json`,
SHA-256 `27c0a3541c532ddd0bb549c97b8fa80b103cb029914b6ed745d38202e1092054`.
Три private trees сверены с A1 hashes. Это retained local build inputs;
их наличие не обещается для нового checkout и не означает публикацию blobs.
После принятия нового Composer root lock потребуется receipt для его hash;
те же unchanged blobs переиспользуются, внешний fallback отсутствует.

PHP lint, Python compile и `git diff --check`: PASS.
По поручению интегратора actual target `php /app/scripts/hybrid/test-kernel.php`
дал exit 0, stderr empty и
`{"status":"PASS","assertions":124,"resources":"in_memory_only","php":"8.5.8","runtime_matrix":"not_run"}`.
Script SHA-256 `0233e533e7fde80413614adbb0b8b4484e738eeed12e4dab795af2ca5158708a`;
receipt `storage/hybrid/a2-tooling/kernel-probe/receipt.json`. Это pure kernel
проверка на указанном image, без Laravel boot/DB; она не заменяет matrix.

После K1–K3 интеграции повторный target probe обнаружил PHP 8.5 deprecation:
`RegistrationScope::current()` обращался к пустому массиву с ключом `null`.
Bootstrap owner добавил явную проверку пустого scope. Финальная проверка
текущего worktree на фактически inspected pinned image прошла:
`{"status":"PASS","assertions":134,"resources":"in_memory_only","php":"8.5.8","runtime_matrix":"not_run"}`,
exit 0, stderr empty; Compose cleanup прошёл. Отдельный receipt:
`storage/hybrid/a2-tooling/kernel-probe-final/receipt.json`;
test script SHA-256 `d9401eea216e7015358e89d7f4c4d8c7301e3cf9b576f4a79b1495093f4242d7`,
исправленный RegistrationScope SHA-256
`8e54a3a307a591fcd7fe921aec81ad4a1536ff266130f040694c278edcbe3e8e`.
Предыдущий receipt на 124 assertions и лог первоначального failed target
probe сохранены. Это проверка current worktree, не нового commit/artifact.

`artifacts.py::target_php(command, writable_root, extra_env)` возвращает
CompletedProcess с чистыми child stdout/stderr/exit code; этот проверенный
Compose lifecycle переиспользуется cache lane. Artifact CLI по умолчанию
выбирает target toolchain; совместимый локальный PHP задаётся явно.

Автоматический hook отклонил первоначальный `docker run --rm`; удаление через
него не повторялось. Изолированный Compose lifecycle завершился штатным down,
поэтому этот отказ не оставил blocker или отдельный retained container.

## Осталось до приёмки

1. Интегратор завершает owner fragments, kernel/contracts и compiled
   composition/source edges/admission proofs. Первый `refresh-manifest` уже
   выполнился на initial compiled composition: 15 profiles, 3 107 exact file
   entries, включая explicit `routes/health.php` у всех HTTP artifacts.
   После owner edits inventory обновляется повторно. Сейчас
   `source_edges_status=pending`; эта запись намеренно блокирует prepare.
2. Source graph: `declaration/boot/active_resolution` требуют classmap closure;
   каждый `inert_body` — точного immutable invocation proof и admission IDs.
   Пустой lexical ledger не является этим proof. Final declaration probes и
   deliberate unavailable invocation выполняет независимая matrix.
   **Открытый implementation gate:** текущий `verify()` проверяет только
   перечисленные edges и hash bytes proof; completeness ledger и semantic
   invocation receipt ещё не реализованы. `accepted` с пустым/неполным ledger
   сам по себе может пройти этот verifier. Compiler сейчас безопасно оставляет
   `pending`. До снятия этого состояния нужны committed coverage каждого
   shipped PHP/class/reference, его сверка с фактическими sources/classmap,
   negative удаления одного edge и proof именованного unavailable invocation
   до foreign resolution/effects. Произвольный hashed JSON этого не доказывает.
3. Согласовать обновлённый root lock hash в package canon, создать immutable
   source revision/build snapshot интегратором, затем настоящие 15 trees:

```sh
python3 scripts/hybrid/artifacts.py refresh-manifest
python3 scripts/hybrid/artifacts.py check --revision <accepted-commit>
python3 scripts/hybrid/artifacts.py snapshot-packages --revision <accepted-commit> --output storage/hybrid/package-inputs
python3 scripts/hybrid/artifacts.py matrix --revision <accepted-commit> --package-inputs <explicit-receipt-json> --output storage/hybrid/A2/artifacts --php target
```

4. Независимые ≥112 cold/cached boots исполняются из этих trees, с actual
   registration/deferred/package/foreign/cache negatives. Ни один настоящий
   profile здесь ещё не объявлен composition_ready/behavior_ready/release_ready.
5. Actual final OCI layers, SBOM, image rollout и mixed releases — D3.
   A2 проверяет source trees и final-stage/COPY contract; images не собирались.

## Узкий handoff следующему исполнителю

Artifact implementation находится в трёх `scripts/hybrid` файлах, перечисленных
выше; builder schema — `architecture/manifests/artifacts.json`, основная
проверка — `verify()` в `artifacts.py`. Нельзя повышать `source_edges_status`
без описанного coverage/proof gate. После owner integration обновить exact
root Composer classmap и artifact manifest, затем создать immutable revision
и package receipt для нового lock hash: retained receipt выше относится к
прежнему committed lock, а не к текущему изменённому `composer.lock`.

Общий API target tooling: `target_php(command: list[str], writable_root: Path,
extra_env: dict[str, str] | None)`; command передаётся **без** PHP executable,
project paths переводятся в `/app`, literal `$` сохраняется. Writable root
должен находиться внутри Edufy и быть ограничен task outputs. Возвращается
`subprocess.CompletedProcess`; каждый вызов имеет отдельные output/cleanup
logs в `storage/hybrid/a2-tooling/invocation-*`. Cache lane уже использует
этот API. Identity/community implementation в данной lane не начиналась.
