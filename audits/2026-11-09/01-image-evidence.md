# Итерация 1: проверяемость сервисного образа

Дата исследования: 2026-11-09. Исходный код: [e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974](https://github.com/axiomasoft/edufy/commit/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974).

## Статус доказательств

Эта итерация — чтение реальной реализации, а не отчёт об исполненных контейнерах. STATIC означает вывод из ветвлений кода. Описанные ниже тесты — критерии будущего исправления; ни один Docker-запуск этим документом не объявляется выполненным. Приоритет P1 относится к корректности проверочного барьера, не к доказанному production-инциденту.

Проверены [tools/bin/image](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image) и [docker/app.Dockerfile](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/docker/app.Dockerfile).

## Что уже реализовано

В build() уже есть отдельный staged context для сервиса, подмножество owner-контрактов, исключения для .env/tests/vendor/.git, проверка свободного диска, обязательный digest для пользовательского --base и фиксация git/lock/base метаданных. В Dockerfile уже применены multi-stage build, --no-dev, authoritative classmap, зеркалирование path-пакетов и USER www-data. Поэтому повторно предлагать «добавить multi-stage/non-root/изоляцию» как отсутствующие практики неверно. [Реализация](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image), [Dockerfile](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/docker/app.Dockerfile).

## IMG-001: failed boot probe не нарушает inventory

- Приоритет: P1.
- Доказательство: STATIC.
- Место: image::inventory(), поле package_discover и вычисление violations/ok; Dockerfile, BOOT_PROBE=record.
- Область вывода: именно результат inventory, а не весь release-процесс.

### Наблюдение

Dockerfile допускает BOOT_PROBE=record: ошибка artisan package:discover сохраняется как package-discover.status=failed, но сборка продолжает выполняться. inventory() читает этот статус и выводит его в JSON, однако не добавляет violation при failed, unknown или пустом значении. Итоговый ok зависит исключительно от массива violations. Значит, при остальных корректных полях inventory может вернуть ok=true и exit 0 с package_discover=failed. [Dockerfile](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/docker/app.Dockerfile), [inventory()](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image).

### Инвариант

Диагностический артефакт и пригодный к выпуску артефакт не должны иметь одинаковую успешную семантику проверки. Допущенный diagnostic build не является успешным boot.

### Сценарий отказа

1. Ошибка регистрации provider приводит к неуспешному package:discover.
2. Сборка в режиме record сохраняет failed и создаёт образ.
3. Packages/classmap/files проходят текущие inventory-проверки.
4. Потребитель, читающий только exit code или ok, считает образ прошедшим проверку.

Последний шаг — возможный потребительский сценарий, не подтверждённая конфигурация deployment.

### Изменение

Сохранить record для диагностики. Добавить явный invariant I5: package_discover должен быть строго ok для успешного inventory. Отсутствующий, повреждённый и неизвестный статус должны приводить к диагностике и exit 1. Если потребуется inventory-only режим без boot-gate, назвать его отдельно и не выдавать его результат за release-ready.

### Приёмка

- status=ok, остальные проверки корректны: exit 0.
- status=failed: exit 1, ok=false, понятный violation.
- Отсутствующий файл: exit 1, причина отличается от executed-and-failed.
- status с неожиданным значением: exit 1.
- Ошибка Docker/probe не превращается в JSON с ok=true.
- Старые диагностические образы остаются исследуемыми, но не проходят строгий барьер.

### Совместимость и откат

Изменяется семантика успешности диагностических образов, не доменные API и не схема БД. Проверить всех потребителей inventory JSON перед включением. Откат допустим как временное восстановление диагностического пути, но не должен маскировать failed probe.

## IMG-002: односторонняя проверка состава пакетов

- Приоритет: P1 для доверия к артефакту.
- Доказательство: STATIC.
- Место: inventory(), цикл foreach ($data['packages'] as $name => $version).

### Наблюдение

I1 проверяет, что каждый установленный пакет присутствует в non-dev composer.lock и имеет ту же версию. Обратная проверка отсутствует: обязательный пакет из lock может не присутствовать в installed.json без отдельного I1 violation. Количество пакетов только записывается в отчёт; dev-флаг probe читается, но также не проверяется. Это не означает, что штатный composer install создаёт неполный vendor; речь о неполноте независимого inventory-барьера. [inventory()](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image).

### Изменение

Проверять равенство ожидаемого и установленного набора non-dev пакетов после явно документированных исключений Composer metapackage/platform-представления. Не подменять сравнение наборов проверкой равных count: один пропущенный и один лишний пакет могут сохранять count. Проверять dev=false по определённой схеме installed.json и валидировать отсутствие/неверный тип required fields.

### Приёмка

- Удалить одну required package-запись из probe fixture: отрицательный результат.
- Добавить один dev-only пакет: отрицательный результат.
- Сохранить count заменой одного пакета другим: отрицательный результат.
- Изменить версию: отрицательный результат.
- Передать пустой или частичный installed.json: ошибка полноты, не успешный пустой набор.
- Проверить metapackage на фактической версии Composer, прежде чем вводить исключения.

### Риск и границы

Проверка metadata не доказывает наличие и целостность всех байтов vendor. Если нужен более сильный release-инвариант, отдельно проверять provenance/содержимое артефакта. Не объявлять это найденной компрометацией dependency chain.

## IMG-003: labels сохраняются, но не проверяются

- Приоритет: P2.
- Доказательство: STATIC.
- Место: inventory(), docker image inspect и поле labels результата.

### Наблюдение

Результат docker image inspect не проверяется на exit code, decoded labels не участвуют в violations. Даже label net.edufy.service не сравнивается с запрошенным service. GIT_SHA/LOCK_HASH/BASE_DIGEST в Dockerfile имеют defaults unknown. build() обычно заполняет эти значения, но inventory не доказывает их наличие и соответствие. [image](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image), [Dockerfile](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/docker/app.Dockerfile).

### Изменение

Разделить structural inventory и release identity policy. Structural inventory должен хотя бы отклонять ошибку inspect и несоответствие net.edufy.service. Строгая release-проверка должна проверять ожидаемый immutable image identity, revision, dependency inputs и base по переданному release manifest, а не по тому, что сам образ о себе сообщает.

### Приёмка

- Нет labels / inspect завершился ошибкой: не pass.
- Образ с service label другого сервиса: не pass, даже если у него пока нет чужих module classes.
- Метаданные unknown: допустимы только в явно диагностическом режиме.
- Заменён tag между проверкой и выпуском: выпуск не должен молча переключиться на другой digest.
- В отчёте различаются runtime config image ID и registry manifest digest; их нельзя считать взаимозаменяемыми идентификаторами.

### Последующее исследование

В build() lock_hash — composer content-hash, не SHA-256 всего lockfile. Нужно определить желаемую семантику поля и не использовать его как доказательство идентичности resolved dependency set без дополнительного хеша. Также проверить, входят ли .private checkout revisions и base Dockerfile в полный build-input identity.

## Поправка прежней гипотезы

На основании одного compose.prod.yaml нельзя заключать, что Edufy фактически разворачивает все сервисы одним образом. tools/bin/image уже строит изолированные образы и проверяет чужие module namespaces. Ранее заявленный «главный production-дефект» по одному Compose-файлу понижен до непроверенной гипотезы о deployment entrypoint. Реальная подтверждённая область этой итерации — пробелы в inventory, а не установленный production outage. [build/inventory](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image).

## Порядок работ

1. Выделить чистую проверку probe-data без Docker orchestration.
2. Добавить fixtures с положительным и отрицательными случаями IMG-001/002/003.
3. Подключить проверку к inventory без изменения доменного runtime.
4. Выполнить PHP syntax/стиль и негативные тесты на поддерживаемой версии PHP.
5. Выполнить штатную image-сборку одного владельца и одного BFF.
6. Прогнать существующий image/release контур и проверить потребителей JSON.

Не заявлять эти пункты исполненными до появления фактического журнала. Следующие итерации должны дополнить этот файл внешней верификацией Docker/Composer и конкретной стоимостью изменения, а не увеличивать количество абстрактных best practices.
