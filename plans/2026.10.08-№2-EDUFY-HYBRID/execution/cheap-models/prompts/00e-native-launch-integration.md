# Native launch — независимая приёмка и узкая интеграция

Свежий gpt-6.1-sol high. Работать только в Edufy, проверить cwd/Git root.
Никаких SKILL.md/Swiss/Insiders/других проектов/.env/DB/global Docker.
Источник — status, текущий checkpoint и accepted source v3 detail/review.
Старый prompt 00d уже исполнен; не повторять его детализацию без нового finding.

Автор завершил новые primary-launch.py, launches.schema.json,
source-load-state.php, test-source-load-order.py, launches.json и startup audit.
Read execution/A2-primary-launch-implementation-report.md, terminal и точный
независимый implementation review. Сначала дождаться результата текущего
reviewer; не запускать дубликат на тех же путях.

Проверки автора: native10/callback13/symbol12/coverage13/staged-framework9.
Реальный learning/console/cold artisan дошёл до preflight и отклонён только
из-за schema0; runtime/process совпадают. Native bytes/config/env/source hashes
получены фактически; accepted launch values/allowlist пока пустые. Это не boot
PASS и не source classification. Исходники fixed runner/collectors неизменны.

После независимого PASS исправить ровно установленные findings. Предлагаемый
artifacts.py.proposed.patch не применять автоматически: integrator проверяет
noncyclic build integrity, committed revision/source/package/classmap provenance,
immutable private subjects и повторную проверку актуальных bytes. Только после
review и точного path lease изменить общий helper; отдельный итоговый reviewer
проверяет реальный diff. Нельзя принимать mutable artifact, caller flags,
serialized proof или unrelated tooling snapshot за invocation authority.

После принятого LA-1/LA-2 отдельно детализировать contextual source availability:
каждый direct/staged/reused verifier должен требовать тот же действительный
primary/process/SAPI/variant. CLI console не разрешает HTTP/worker/scheduler.
Общий источник для всех ролей требует universal coverage или отдельно принятого
per-context контракта. Первый bounded positive — реальный artisan начальный
require runtime.php; фактический отказ schema0 не разрешает последующий code.
Существующие callback/native/UTF-8 и zero-reference gates сохранить.

Own paths выдаёт integrator адресно. Reviewer пишет только собственный report,
artifacts и ignored scratch. Target probes readonly/networknone/noports/noDB,
exact owned cleanup; не обходить guard prefix существующего runner. Сохранить
actual argv/exits/hashes, ограничения, unresolved dependency и точный next task.
Завершённый controller не закрывает полную source closure/15 trees/112 boots/A2.
