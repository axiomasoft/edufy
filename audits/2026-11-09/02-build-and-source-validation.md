# Итерация 2: Docker, Composer и идентичность сборки

Дата: 2026-11-09. База исходников: `e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974`.
Работа добавляется в PR #72; `main` не изменяется.

## Метод и ограничения

Повторно прочитаны реальные `tools/bin/image` и `docker/app.Dockerfile`, а не только их описания.
Все выводы о текущем поведении ниже имеют статус **STATIC**.
Docker build, PHP-тесты и измерения времени в этой итерации не выполнялись.
Ссылки на внешнюю документацию обосновывают семантику инструментов, но не заменяют проверку Edufy.

Код: [image](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image), [Dockerfile](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/docker/app.Dockerfile).

## Уже сделано правильно

- Контекст сборки формируется отдельно для сервиса, включая собственные модули и потребляемые owner-контракты.
- Пользовательский `--base` требует digest; штатный runtime-base строится отдельно.
- Runtime работает от `www-data`, а не root.
- Есть multi-stage build, `--no-dev`, authoritative classmap и зеркалирование path repositories.
- Перед сборкой есть guard свободного места и build-report.
- Package discovery по умолчанию strict; диагностический record назван отдельно.

Это существующие механизмы, не предлагаемые новые улучшения. Их наличие подтверждается [кодом сборки](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image) и [Dockerfile](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/docker/app.Dockerfile).

## Перепроверка первой итерации

| ID | Результат повторного чтения | Точный предел вывода |
|---|---|---|
| IMG-001 | Подтверждено: `package_discover` попадает в JSON, но не в `violations` | Inventory может считать diagnostic-failed образ структурно успешным; bypass всего release не доказан |
| IMG-002 | Подтверждено: проверяется установленное подмножество lock, но не обратная полнота | Это слабость самостоятельного барьера, а не доказательство некорректного Composer install |
| IMG-003 | Подтверждено: exit inspect и service label не участвуют в результате | Самоописание образа не сопоставляется с независимым ожидаемым release manifest |

При исправлении IMG-002 сравнивать имена и версии, не только count. Формат `installed.json` и допустимые metapackages сначала подтвердить на закреплённой версии Composer. Недопустимо придумать исключения, чтобы искусственно сделать проверку зелёной. Основание проверки: [inventory()](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image).

## IMG-004: content-hash не идентифицирует resolved lock

Приоритет P1 для достоверности release evidence; STATIC, не эксплуатационная уязвимость.

### Точное место

`build()` читает `$lock['content-hash']`, передаёт его в `LOCK_HASH` и пишет в `build.json` как `lock_hash`.
Dockerfile публикует его как `net.edufy.composer-lock-hash`.
Это название допускает прочтение как хеш содержимого lockfile, хотя фактически туда попадает другое значение. [Код](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image).

### Внешняя проверка

Composer `Locker::getContentHash()` вычисляет MD5 выбранных полей **composer.json**, включая requirements и repositories, а не всего resolved `composer.lock`.
Поэтому одинаковый content-hash не доказывает одинаковый набор resolved dependency versions.
Проблема здесь прежде всего семантическая, а не просто выбор MD5 вместо SHA-256. [Первичная реализация Composer](https://github.com/composer/composer/blob/main/src/Composer/Package/Locker.php).

### Сценарий

Два корректно разрешённых lockfile могут иметь одинаковые входные constraints composer.json и разные resolved версии.
Если release-policy использует только content-hash, она не различает эти dependency sets.
Использование такого policy в production пока не подтверждено.

### Изменение

1. Сохранить Composer content-hash как отдельное `composer_content_hash`, чтобы не потерять полезную проверку freshness.
2. Добавить `composer_lock_sha256`, вычисленный от точных байтов lockfile.
3. Добавить идентичность значимых path inputs: lockfile сам по себе не покрывает изменённые локальные исходники.
4. Сопоставлять ожидаемые значения с доверенным release manifest, а не с labels того же проверяемого образа.
5. Версионировать JSON-формат evidence; не менять молча смысл существующего поля для старых consumers.

### Приёмка и отрицательные случаи

- Изменение resolved version при сохранении content-hash изменяет lock SHA-256.
- Изменение собственного path-пакета изменяет build-input identity даже без смены lock.
- Повреждённый, пустой и отсутствующий lock не дают успешный release evidence.
- Старый consumer получает понятную версию схемы, а не поле с новым неявным смыслом.
- В отчёте различаются lock hash, source revision и image digest.

### Совместимость

Сначала добавить новое поле и обновить читателей, затем требовать его в strict release-policy.
Откат не затрагивает доменную БД; сохранять старые manifests для расследований.

## IMG-005: dirty marker покрывает не все build inputs

Приоритет P2; STATIC. Место: `build()`, аргументы `git status --porcelain -- ...`.

В список dirty-путей включены apps, собственные modules, packages, contracts, app.Dockerfile и image tooling.
При этом штатный base строится из `docker/php/Dockerfile`, а pinned private checkouts также копируются в staged context.
Видимый список dirty-путей не включает `docker/php/Dockerfile` и не доказывает чистоту и revision `.private`.
`build.json` записывает имена private-путей, не их фактические tree identities. [Код](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/tools/bin/image).

Это не означает, что fetch-private не проверяет pins: его полная реализация в этой итерации не исследована.
Установлен более узкий факт: evidence данного build() само по себе не описывает все значимые inputs.

### Изменение

- Сформировать explicit input manifest из фактически staged файлов, версии Dockerfile/frontend, base identity и private revisions.
- Для production либо запретить dirty inputs, либо сохранять их content identity; суффикс `-dirty` не идентифицирует содержимое.
- Проверять exit codes git/inspect/tag при построении manifest.
- Не включать секреты и runtime `.env` в input manifest.
- Хешировать канонический список `relative path + content digest`, исключив timestamps и абсолютные workspace-пути.

### Приёмка

- Изменение base Dockerfile при том же HEAD отражается в evidence.
- Изменение private checkout при том же root HEAD отражается или запрещается.
- Одинаковые input bytes в разных workdir дают одинаковую input identity.
- Ошибка `git rev-parse` не превращается в пустую, но успешную revision.
- Manifest позволяет отличить registry manifest digest от local image/config ID.

## IMG-006: безопасный кэш без устаревших path-пакетов

Приоритет P2; STATIC-наблюдение, эффект производительности **не измерен**.

Все исходники копируются до `composer install`. По правилам Docker изменение предшествующего COPY инвалидирует последующий слой.
В этой сборке нельзя просто перенести установку перед COPY всего кода: зеркалирование path repositories должно включить актуальные файлы пакетов. [Dockerfile](https://github.com/axiomasoft/edufy/blob/e15dd0b9bf2e1b6f362e99fddae8ca1bffa2a974/docker/app.Dockerfile), [Docker cache](https://docs.docker.com/build/cache/optimize/).

### Первая безопасная оптимизация

Испытать BuildKit cache mount только для **download cache Composer**.
Не кэшировать готовый `vendor` только по content-hash и не выносить path-пакеты из identity.
Внешний build cache рассматривать отдельно от package download cache; доступ записи в общий cache ограничить доверенными workflows.
Docker отдельно документирует layer ordering, cache mounts и external cache; это разные механизмы. [Официальные рекомендации](https://docs.docker.com/build/cache/optimize/).

### Обязательные измерения

| Эксперимент | Фиксировать | Условие корректности |
|---|---|---|
| Холодная сборка | Время, downloads, объём контекста, размер образа | Boot и inventory успешны |
| Без изменений | Cache hits и время | Identity не меняется без причины |
| Один PHP-файл своего модуля | Повторная установка/downloads | Новый код реально присутствует |
| Собственный path-пакет | Hash staged bytes и vendor bytes | Нет старой зеркальной копии |
| Смена lock | Установленные версии | Новый dependency set |
| Чужой непотребляемый модуль | Context identity | Не инвалидирует изолированный сервис |

Провести повторные прогоны на одном builder и хранить версии Docker/BuildKit/Composer, архитектуру CPU и режим cache.
Числа ускорения до этих запусков не приводятся.

## IMG-007: provenance не равняется доверию

Приоритет P2; предложение release-hardening, не доказанное отсутствие всех attestations в репозитории.

BuildKit поддерживает provenance с source revision и build inputs; `mode=max` раскрывает дополнительные сведения, включая build arguments.
Секреты нужно передавать secret mounts, не build args. [Docker provenance](https://docs.docker.com/build/metadata/attestations/slsa-provenance/).

### Применение к Edufy

- Добавить provenance/SBOM в **реальный** publish path после его трассировки; не включать флаг в неиспользуемую команду.
- Подписывать/проверять publisher identity и policy отдельно: наличие attestations само по себе не удостоверяет доверенного builder.
- Указывать образ через неизменяемый digest между проверкой и развёртыванием.
- Не утверждать, что OCI labels являются подписью или доказательством отсутствия вредоносного кода.
- Не публиковать внутренние private URL/build args без оценки раскрытия.

### Отрицательная приёмка

Образ другого сервиса, отсутствующая attestation, неподходящий builder и замена tag после проверки должны давать разные объяснимые отказы release-policy.
Диагностический образ можно исследовать, но нельзя выдавать за release-approved.

## Граница архитектурных изменений

Не менять production Compose только потому, что он выглядит устаревшим.
Ранее высказанная гипотеза о едином runtime образе не является подтверждённой production-находкой.
Сначала установить действующий deployment/release entrypoint, затем менять его отдельным совместимым патчем.

## Следующая проверка

Для IMG-001/002/003 сначала выделить чистый evaluator probe-data и fixtures, затем интегрировать с Docker orchestration.
В текущей итерации изменены только аудиторские документы; код сборки и runtime не изменён.
Ни одна будущая команда или отрицательный сценарий выше не объявляется выполненным.
