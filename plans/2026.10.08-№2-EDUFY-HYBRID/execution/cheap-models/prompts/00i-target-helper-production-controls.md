# BS-R1 — перенести проверку контейнера в production helper

Свежий gpt-6.1-sol high, только Edufy. Проверить cwd/Gitroot; без SKILL.md/
Swiss/Insiders/других проектов/.env/DB/global Docker/source writes/commit/push.
Read current status/checkpoint и execution/A2-build-subject-provenance-recheck.md.
v2 уже исправляет PL-H1 roles/Composer provenance, но его не применять: safety
checks находятся в test wrappers, production target_php их не содержит.

Own новые execution/A2-target-helper-controls-correction.md,
artifacts/A2/target-helper-controls-correction/** и ignored scratch. Common
artifacts.py остаётся HOLD; подготовить exact unapplied v3 patch к нему.
Сохранить уже проверенную factory/provenance/verify часть v2 без переписывания.

Изменить только target_php/control helpers внутри patch:

- Проверить complete expected rendered contract: exact pinned image/PHP
  entrypoint/argv/environment, networknone/rootfsreadonly/noports, healthcheck
  NONE, exact mount source/target/type/read_only пары. Writable только own
  bounded output/control; readonly overlays внутри own scratch, без symlink/
  duplicate/overlap/перекрытия projection script. Не читать .env.
- Аутентифицировать immutable fixed Compose recipe либо сравнивать полный
  ожидаемый rendered contract, а не отдельные безопасные поля/source membership.
- Создать ровно own project/container, до start проверить actual ID/image/
  config/security/mounts/state. Потом start/attach и сохранить реальный exit.
  Использовать exact compose ps/inspect, не глобальное Docker discovery.
- На success/failure убрать только own container/project/replay resources;
  доказать отсутствие того же ID, сохранить cleanup. Сохранить normal defaults.

Пять исходных no-execution мутаций BS-R1 должны отвергаться до выполнения:
wrong image, shell entrypoint, DB/credential env, redirected RO overlay over
composer-projection.php, executable healthcheck. Добавить реальный безопасный
positive prestart/cleanup и необходимые failure paths. После этого только
affected original role/classmap/current replay и control-flow regression.
Не повторять34 author calls или unchanged native/owner suites.

Никакого unsafe Docker запуска ради negative: subprocess stubs до execution.
Все реальные target tests readonly/networknone/noports/noDB и owned cleanup.
Сохранить original RED и exact argv/exits/hashes. Свежий independent recheck
проверяет v3; затем integrator выдаёт exact artifacts.py source lease и делает
postapply ordinary candidate/verify closure/promotion failure checks.
LA1/catalog/LA2/current-tree/source closure/112boots не закрываются этим patch.
