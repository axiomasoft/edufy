# P5.4 — NO-GO: отсутствует утверждённый срок обычных файлов

Контекст пяти носителей захвачен и проверен; route frontier/high подтверждён provider-thread-state. Batch admission и task_contract.pre_mutation — ALLOW. mAInd connected. `make test-preflight` — GREEN: PostgreSQL 16 healthy, подключение к edufy_test успешно.

## Решение, необходимое для исполнения

Утвердить конечный дефолт `privacy.att_retention_days` с целью обработки обычных файлов. Минимальный срок/значение платформенного пола может остаться 0 до нового вердикта, как прямо разрешает D59. Пол 0 не означает бессрочное хранение: школьное/default значение должно оставаться положительным.

## Доказательство пробела

- `decisions/D59-legacy.md` требует конечный дефолт из P0.12/F-93 и запрещает назначать число самовольно.
- `findings/P0-p0.12-safety-isolation.md`, `docs/03_Dev/Database_Schema (Edufy).md`, `docs/03_Dev/Legal_Compliance.md` и `SetDefinitionsSeeder.php` не содержат определения `privacy.att_retention_days` (количество вхождений и SHA-256 — policy-evidence.json).
- Утверждённые P0.12 значения 1095 для msg/soc, 3 года для crisis и 365 для live-записей имеют другие цели обработки. Их перенос на обычные файлы был бы новым решением.
- `research/08-p5-files-notifications-erasure.md` §6.3 и P5.4 Implementation Rules/Code Guidance прямо предписывают эскалацию при отсутствии числа.
- plan_repair.evaluate: `design-required`, `NEW_MATERIAL_DECISION_SURFACE`; continuity: `waiting-owner`.

## Состояние

Реализация retention и destructive purge не запускались. Общий механизм настроек позднее реализован по прямому запросу владельца в этой же сессии; его миграции и проверки выполнялись только на edufy_test. Результат: [P5.4-settings-implementation.md](../P5.4-settings-implementation.md). Существующие чужие правки сохранены. Линтер плана также обнаружил исходный read-budget gap P5.4: 133035 > 100000 оценочных токенов; алфавитные селекторы разделов recon превращаются в whole_file (48007 > 25000). Это зафиксировано для механического исправления деклараций/носителей при возобновлении; лимиты не повышены. P5.4 не закрыт; P5.5 не готов без реестра P5.4. GREEN для acceptance retention не заявляется. В журнале сохранены durable start, route receipt и нетерминальное decision-pending; checkpoint.json содержит точную точку продолжения.

После решения: записать append-only решение владельца, включить его в Inputs/Required Reads P5.4, перегенерировать bundle и продолжить тот же run. Проверки включают физическое удаление байт с сохранением tombstone, hold/архив и гонки двумя соединениями PG16, DEFAULT/pending DETACH, соседнюю партицию, policy floor, негативную проверку покрытия реестра и carry-forward.

## Разрешение исходного NO-GO — D243, 2026-09-14

Владелец затем прямо делегировал выбор чисел; D243 назначает дефолт 730 дней
и обязательный продуктовый минимум 365 дней. Ключ добавлен в config catalog,
D243 включён в Inputs/Required Reads, bundle обновлён. Исходные доказательства
пробела и checkpoint сохраняются как история preflight. Числовой gate снят;
текущая точка продолжения — retention-decision-resolution.json и handoff.md.
При новой сессии нужен свежий snapshot/admission и механический ремонт исходного
read-budget gap; GREEN retention не заявляется. Дополнительный юридический
пол сохраняет 0 до отдельного вердикта D59.
