# Build subject — исправить две доказанные подмены provenance

Свежий gpt-6.1-sol high, только Edufy. Проверить cwd/Git root. Не использовать
SKILL.md/Swiss/Insiders/другие проекты/.env/DB/global Docker. Read current
status/checkpoint, source v3 detail, native implementation и независимый review.
Финальные пути и evidence counterexamples берутся из отчёта reviewer.

Shared artifacts.py пока не менялся. Старый unapplied proposed patch имеет
две воспроизведённые проблемы: subject принимает добавленный unreviewed process
и forged classmap entry при пересчитанных самим caller receipt hashes.
Committed sources/manifests/package bytes при этом не меняются. Эти RED
сохранить; self-consistent receipt не становится доверенной authority.

Исправить конкретный контракт и предложить узкий patch:

1. Allowed processes derive из committed profiles и selected composition.
   Require exact equality с artifact/subject/catalog; любой лишний, missing,
   duplicate или неверный process отвергается до native launch.
2. Autoload/classmap provenance derive из настоящей свежей Composer generation
   для immutable committed source и locked package closure. Scripts/plugins
   disabled; exact target toolchain, readonly source, owned writable output,
   no DB/network. Сверять реальные generated semantic maps/metadata с subject,
   не receipt's recomputed digests. Никаких manual maps или root stale vendor.
   До исполнения candidate-generated PHP сравнить raw generated loader/maps/
   InstalledVersions bytes с trusted replay; семантическая инспекция — после.
3. Build integrity/authority replay не вызывает source closure; source verifier
   может использовать private current-epoch immutable subject, не создавая цикл.
   При повторном использовании проверить актуальные bytes и maps. Serialized
   objects/foreign epochs/caller flags не принимаются.
4. Сохранить прежнее verify/closure/promotion поведение и не дать schema0
   candidate статус accepted. Native launch authority/LA2 остаются отдельными.

Автор owns новые execution/A2-build-subject-provenance-correction.md,
artifacts/A2/build-subject-provenance-correction/**, ignored scratch там же.
Первоначально только detail/proposed patch + реальные probes; production
artifacts.py не менять без separate correction recheck и exact integratorlease.
Exact proposed patch можно проверять in-memory в own harness. Не менять fixed
runner/collectors или Modules. Reviewer отдельно проверяет исправление.

Required cases: оба исходных counterexample RED→reject, valid authentic build,
added/removed/duplicate roles, forged class/PSR/files/InstalledVersions maps,
same-file self-rehashing receipt, stale package/source/toolchain/cached maps,
reused subject drift and no recursion into coverage. Сохранять конкретные
argv/exits/hashes/reasons/zero unadmitted effects и cleanup. Не повторять весь
native/owner набор без нового изменения; минимум необходимой регрессии.
