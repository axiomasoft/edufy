# A2 — первая исполняемая дешёвая группа

Checkpoint `55c650f9110cbc75d474bbb4c342647145142b10` отправлен, remote hash
проверен, перед группой дерево было чистым. Предыдущий goal turn: progress —
реализованные foundation changes, target/host evidence, independent reviews,
commit/push. Whole goal не завершён.

| Исполнитель | Задание и владение | Следующая проверка |
|---|---|---|
| cheap_identity_owner, gpt-6.1-sol high | Identity + fragment; 13 exact SchoolOrg authorization destinations из A2-identity-detail.md; detail/report/evidence | independent owner review; actual local provider/pending direct-new/container/callback checks; no full-source acceptance |
| cheap_files_owner, gpt-6.1-sol high | Files + fragment; exact3tenant files Platform→kernel, audit-specific Platform subclass/model override; kernel manifest3entries, Composerclassmap3entries и отдельный tenancyprobe | independent review owner + tenant/audit preservation; pending scanner remains pending |
| cheap_batch_detail_review, gpt-6.1-sol high | сначала independent detail review, теперь source-gate implementer common scripts/coverage/harness/schema/integration | final source implementation reviewer будет другим; существенное изменение acyclicdetail требует independent recheck |
| root | orchestration, shared manifest/lock/pins integration и status/evidence | сверка actual source/commands, независимые acceptance gates, commits/push |

Новые agent threads/followup старого sourceauthor отклонены threadlimit;
существующий контекст source-reviewer переназначен только на связанную
source-gate implementation. Он не будет её итоговым reviewer. Полная A2
детализация ранее прошла независимый review. Новая [detail review](A2-cheap-batch-detail-review.md)
нашла 4 Major gaps: candidate bootstrap cycle, acceptance/canon selfhash cycle,
pendingbinding shape и directnew/build bypass. Все остаются в fix/recheck;
status flags не заменяют доказательства.

Files exact extension: `BelongsToSchool`, `SchoolQueryBuilder`,
`Infrastructure/Tenancy/BelongsToSchoolScope` — единственная technicaltenant
реализация. Kernel builder не содержит AuditLog бизнес-ветви; update/delete/find
append-only правила сохраняются Platform-local AuditQueryBuilder и AuditLog
builder override. Это additionalexactreview, не wildcard export Platform.
Root обновит lock contenthash и package pins после Composerclassmapchanges;
автор не меняет lock/packages manifest и sourcegateне меняетComposer/kernel.

Identity school move принадлежит одному исполнителю; school-agent ещё не
назначен. Удалять school grants из Identity после реального переноса;
Identity Admin/account rule сохраняется у владельца, Government grants не копируются.
Все foreign account/membership operations unavailable до resolution/DB;
местные credentials/consentreads сохраняются, B2/K1 pending.

ENOSPC: disk оказался заполнен. Files author восстановил partiallywritten
provider из HEAD; Identity удалил свои два zero-byte новых файла. Root удалил
только3exact ignoredgeneratedvendor copies завершённых A2fixtures; сохранены
исходники, receipts, packageinputs. [Cleanup ledger](../artifacts/A2/checkpoint/generated-fixture-cleanup.json).
После cleanup df показал1.4GiBavailable; новая запись продолжена. Это не
расширение разрешения на чужие проекты/данные. Тесты без DB; output только
unique task-owned paths в Edufy, pinned network-none/read-only target tooling.

Следующий шаг: sourceacyclic detailrecheck, закончить эту группу и independent
implementationreview, обновить sharedcanon. Затем remainingownerprompts с тем
же pathownership, sourceclosure,15trees,56cold+56cached actualprocessreceipts.
Не объявлять готовность A2/всей программы по этой группе.
