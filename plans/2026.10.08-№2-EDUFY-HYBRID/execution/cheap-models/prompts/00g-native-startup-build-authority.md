# LA-2 — закончить ограниченную native startup authority

Свежий gpt-6.1-sol high, только Edufy, fresh detail author и отдельный reviewer.
Проверить cwd/Gitroot. Никаких SKILL.md/Swiss/Insiders/других проектов/.env/DB/
global Docker. Read status/current checkpoint, accepted v3 detail и независимый
native implementation review. Контроллер и наблюдаемые candidate values уже
проверены в их ограниченном scope; не повторять диагностику без причины.

Конкретная оставшаяся premise: bind exact executable/module/startup bytes к
известному trusted runtime build и его pre-main startup behavior. Пустой
accepted allowlist нельзя заполнить только по удачной collector observation.
Задача не требует доказательства корректности произвольного C-кода.

Сначала адресно исследовать provenance существующего pinned image/модулей:
официальные source/build records, OCI provenance/SBOM если доступны, exact
versions/byte bindings. Perplexity использовать если доступен; выводы проверить
первичными источниками и реальными экспериментами. Не выдумывать отсутствующую
attestation. Если существующий image не даёт необходимой связи, предложить
минимальный известный runtime build из pinned официальных inputs, с явным
module/build closure и bounded startup assumptions. Учитывать реальные ext-*
requirements package closure; не удалить нужную extension ради зелёного теста.

Сохранить PHP target/version, actual image identity, INI/env/executable/module
selection, source-free base, readonly owner mount и реальный primary. Не делать
-n/-d/prepend/reset, чтобы скрыть исходный startup. CLI console контракт не
подменяет существующий HTTP/FPM deployment. Не расширять scope в A3/C или
переписывание всех контейнеров. Library/Tutoring и SocKit gaps не изменяются.

Own новые execution/A2-native-startup-authority-detail.md,
artifacts/A2/native-startup-authority-detail/**, ignored scratch. На detail этапе
product Docker/runtime/catalog/audit/toolchain исходники held. После concrete
detail independent review integrator выдаёт точный implementation lease.

Ready criteria: known immutable build/module inputs и проверяемая связь с
actual bytes; admitted bounded pre-main behavior и explicit unsupported paths;
реальные primary/negative probes на той же authority; exact accepted catalog
revision/audit pins только после независимой приёмки. Если внешняя premise
недоступна, сохранить точную missing dependency, не фальсифицировать LA2/source
acceptance. Далее contextual verifier отдельно по00e и v3 contract.
