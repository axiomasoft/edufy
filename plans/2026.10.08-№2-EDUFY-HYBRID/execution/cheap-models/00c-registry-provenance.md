# 00c — Registry provenance continuation

Работай только `/home/vostrikov/projects/edufy`, проверь cwd/Git/status/diff.
Не читать SKILL.md/Swiss Knife Man/Insiders/другие проекты; не менять чужие paths.
Прочитай status/checkpoint, `A2-registry-provenance-implementation-report.md`
и независимый `A2-registry-provenance-implementation-review.md`, когда он готов.
Последний review определяет принятую область, не старый detail prompt.

Четыре существующих production paths уже реализованы:
`packages/kernel/src/Lifecycle/LocalRetentionReaderRegistry.php`,
`packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php`,
`packages/kernel/src/KernelServiceProvider.php` (retention/SQL-only wiring),
`app/Runtime/CompositionTrace.php` (committed specialized SQL provenance).
Нельзя повторять эту задачу или расширять scope по прежнему предложению.

Сохрани retention admission ДО executable lookup/autoload/factory, exact source/
provider/reader/capture witness и classmap hashes, scope-null resolve revalidation,
exclusive loader restoration на всех exits, exact application identity,
SQL duplicate/reentry→existing guard→trusted admission→store→publish/rollback
и WeakMap trace. SQL admission не отменяет caller-side construction.
Class-only snapshot не доказывает наблюдавшегося provider. Unresolved/null и
resolved-empty различаются. Exemption methods/SQL не выполняются при discovery.
Токеновая грамматика failclosed, alternative syntax terminators запрещены;
original RED counterexamples должны оставаться в evidence.

Если независимый review находит дефект, root выдаёт точный source lease и
возвращает автору repair, затем reviewer повторяет meaningful challenge.
Если review PASS, текущая bounded реализация завершена: дальнейшие вопросы
unsupported captures/whole source/real SQL — отдельные detail/review задачи.
Не расширять lifecycle schema новыми class/reader и не менять shared allowsClass.

Автор evidence: Files112checks×4roles и School8checks×4roles через actual fresh
Composer; Kernel148, production parser77+independent42source+2reflection,
tenancy23 host/target. Это не wholeSource/SQL/112boot acceptance. Старая Files
registration-only PSR4 fixture имела RED FileData после exact contract moves;
compatibility wrapper не подменяет actual Composer proof. Смотри review receipts.

Root refreshes canonical source hashes/derivatives, commits accepted source,
then pins every positive source against immutable committed Git blobs and pushes.
All15 source states pending. Не изменять status/Composer/compiler/manifests из
этой lane; не commit. Возврат: paths, actualcommands/exits, evidence hashes,
materialfindings, точный next dependency. No new broad batch from this prompt.
