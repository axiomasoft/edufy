# C4.2 — current profile facts до локального SQL-lock, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

PersonalArtifactWriter читает текущие consent/erasure facts до локального lock, затем выполняет одну atomic AI write operation. Вложенные model/repository writes используют только exact student/school текущего callback; authorization удаляется в finally и не сохраняется между операциями. PreparedKnowledgeRun содержит context correlation, не grant; content preparation вне SQL и scope закреплён. Public profile write отказывает при чужой внешней транзакции до owner IO. Убрано silent missing-scope -> platform fallback. Четыре затронутые fixture files переведены на CommittedDatabase; их исходные business assertions сохранены. Предыдущая run operation единица1556aed2 запушена, remote SHA проверен.

Gate g1227503816411 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 380 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 380 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Durable local session initiator/closure request; worker admission/finalize-once with known settlement/current consent. Repair remaining task settlement owner reads separately; continue remaining21pending to C6.2 review package.
Предел: Current consent/erasure facts являются explicit component doubles. Это не Platform global lifecycle acceptance, не cross-service atomic revocation и не actor authentication. Task payload settlement consent path пока отдельно содержит remote reads под локальной транзакцией; этот unit закрывает profile/model writes и не утверждает глобальный no-IO-under-lock PASS. Async session closure ещё не готово; pending21, owner-deferred principal и отсутствующие providers не изменены. Closing full не запускался.
Results: grok/results/C4.2-profile-authorization-before-lock.json.


Failures and resolutions:

- New regression reproduced existing remote erasure read under local SQL lock:0passed/1failed, transactionLevel1.
- An initial targeted filter using underscored invariant filenames omitted normalized Pest class names; corrected to Inv45|Inv77 and verified actual nonzero per-file JUnit.
- Deptrac preflight refused3 stale transitive Domain->ConsentRevocationHandler skip entries after removing direct model dependencies. Shrunk those plus the removed Application helper dependency; no baseline expansion. A first range-edit assertion stopped before mutation, then exact source sections were used. Gate had not started and green scoped suites were not repeated for baseline formatting.
