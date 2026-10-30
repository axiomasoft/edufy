# Быстрая и достоверная проверка Edufy

Дата: 2026-10-30. Результат — **проект организации проверок и задание на оптимизацию**,
не выполненное ускорение. Анализ исходников и исторических результатов проведён с четырьмя
субагентами; внешние предпосылки найдены через Perplexity и перепроверены по первичным источникам.
Runtime HEAD: `d430cf820c9c`. Tests, gates, Docker, Composer install и benchmarks не запускались.
Изменения Chatom/AgenTools и остальных пакетов выполняются отдельно и в эту работу не входят.

## Решение

Сначала сократить лишние **повторения и неверно выбранный объём**, затем оптимизировать
измеренный setup. Полный gate не является единицей проверки каждого пункта. Для обычной
правки достаточно доказать изменённое поведение и затронутые зависимости; интеграционные
и финальные обязательства выполняются на своих контрольных этапах. Это не отменяет текущие
required CI checks и не разрешает переносить проверки опасного поведения на конец проекта.

Уже оформлены:

- [Каноническая политика](../../docs/03_Dev/Test_Strategy.md): уровни проверки и правила расширения.
- [Карта 32 задач и C0–C3](../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md):
  owning modules, команды, обязательные сценарии и граница финальной квалификации.
- [Задание другой модели](IMPLEMENTATION-PROMPT.md): отдельная реализация только Edufy tooling.

Три подробных основания: [harness](harness-analysis.md), [выбор и зависимости](selection-analysis.md),
[12 исторических samples](timing-evidence.md). Они содержат проверенные пути/команды и ограничения.

## Что подтверждено и что пока неизвестно

| Наблюдение | Последствие | Решение |
|---|---|---|
| `impact.modules` вычисляется, но gate/CI используют service list | Один Journal test может выбрать 23 suite/container invocation school | Использовать адресный module runner сейчас; спроектировать безопасный module selector для контрольных этапов |
| Весь набор 13 apps даёт 112 selector invocations, не 112 tests | Малый diff способен получить большой постоянный объём | Развести iteration scope и accumulated branch scope; не оценивать нагрузку числом assertions |
| `architecture/**` и общие root files глобализуют impact | Generated ledger/graph может вернуть выбор всех сервисов | Semantic narrowing только после доказательства происхождения и корректности; unknown остаётся global |
| В impact нет обратного выбора по owner fixture dependencies при implementation-only producer change | Слишком узкий автоматический выбор способен пропустить consumer regression | До новой реализации добавлять затронутых consumers явно; затем union baseline/candidate dependency graph |
| Отдельные `suite` вызовы повторяют Compose lifecycle и подготовку | Серия маленьких запусков повторяет общий setup | Ограниченный batch в существующем runner, отдельные DB/storage и PHP process на tuple |
| Source/vendor hashing повторяется на нескольких слоях; fixture vendors готовятся по service union | Setup короткого filter может читать больше данных, чем нужно | Сначала spans, затем точная fixture preparation и доказанный run-local freshness reuse |
| Общие vendor и PostgreSQL roles имеют блокировки | Несколько агентов могут ждать или мешать друг другу | Один координатор тяжёлых запусков; parallel workers только после resource isolation evidence |
| Исторически были UID/vendor/autoload failures | Время тратится на неудачные старты | Дешёвый readiness check до дорогой подготовки, понятная причина отказа без автоматической серии retry |
| Runner trace заканчивается до всей trace/cleanup и начинается после внешнего startup | Его длительность нельзя назвать полной стоимостью команды | Измерять внешний wall и вложенные spans отдельно |

Полный gate **уже** использует один tools-container, одну PG инстанцию и проверенный install reuse
в пределах запуска. Composer download cache, tmpfs PG, source sync, filtered owner fixtures,
item-base и CI cancellation тоже существуют. «Включить кэш/Docker reuse» без уточнения не является
новой работой. Application и integration намеренно имеют разные composition guarantees даже
при одинаковых Feature cases: удалять один из них только по совпадению имён нельзя.

Длительность прерванного gate19 неизвестна, raw log отсутствует. Исторические paired copy/setup
измерения показывают пользу уже выполненной оптимизации октября, но не ожидаемый выигрыш новой.
Exit137 без `OOMKilled=true` не доказывает OOM. Главный текущий bottleneck и возможное ускорение
в минутах пока **не измерены**.

## Порядок отдельной реализации

| Пакет | Работа | Зависимости и выход |
|---|---|---|
| O0 | Полный wall, spans ожидания/setup/test/cleanup; ранняя диагностика UID/vendor/image | Первый; один bounded baseline, без full gate |
| O1 | Безопасный выбор module + reverse consumers и объяснение selection | После O0; shadow comparison и negative fixtures до сужения CI |
| O2 | Batch адресных tuples и точная подготовка fixture owners | После O0; можно независимо от O1 при одном интеграторе общих runner files |
| O3 | Устранение повторной vendor подготовки/hash в неизменном run snapshot | После O0/O2, только если эта фаза существенна; invalidation/poisoning negatives |
| O4 | Применение доказанного selection/setup к integration/CI | После O1/O2; existing required outcomes сохранены, names/status semantics проверены |
| O5 | DB templates или ограниченный parallel | Только по остаточному профилю и отдельному доказательству изоляции; допустимо обоснованно не внедрять |

O0/O1/O2 — первый приоритет для скорости всей программы. Не требуется ждать их завершения для
независимого Edufy design или адресных repairs. Изменение harness/CI — отдельный кандидат, не
скрытая часть продуктовой задачи или незавершённой TARGET-ARCH приёмки. Пересечение общих
файлов и тяжёлых прогонов координирует один интегратор; статическое исследование и ревью параллельны.

Соответствие подробному harness-разбору: O0=HP0; O1=selection fixes; O2=HP1+HP3;
O3=HP2; O4=CI adoption; O5=HP4/HP5. Это одна очередь, а не два независимых roadmap.

## Правила короткого рабочего цикла

1. До запуска записать affected behavior, owner/module, конкретный filter/contour, необходимые
   consumers и условие расширения. Один task-base фиксируется до работы и не сдвигается после RED.
2. Использовать существующий `tools/bin/suite <service> <Module> <suite> --filter='<selector>'`.
   Проверять действительно выполненные cases; нулевой selection не GREEN. DB/policy/effect
   assertions требуют соответствующего PostgreSQL contour, даже если он дороже unit.
3. При RED исправить причину и повторить затронутую проверку. Уже пригодный результат не повторять
   без изменения его inputs или нового риска; вердикт всегда имеет scope/revision/environment.
4. На интеграционном этапе покрыть пересечение изменений и обратных зависимостей. `--item-base`
   уже доступен для промежуточного gate; он не заменяет весь PR/release scope.
5. Full/image/release не выполнять «на всякий случай» после каждого пункта. Их назначение и
   outcomes определяет контрольный этап. Текущая остановка F1 сохраняется.

Рабочее дерево сейчас содержит постороннюю правку `.gitignore`, которая сама расширяет local
impact до всех services. Её нельзя откатывать или незаметно исключать. Использовать отдельный
checkout задачи либо честно учитывать общий scope; metadata не должна скрывать непротестированные
входы. Будущие batch/selector flags пока не существуют и не выдаются за доступные команды.

## Перепроверенные внешние основания

Perplexity использован для поиска и проверки альтернатив; его вывод не является evidence о
репозитории. Проверены официальные документы:

- Docker разделяет layer reuse и package cache mounts. Это основание сохранять downloads,
  но не считать любой cached vendor актуальным. [Docker cache](https://docs.docker.com/build/cache/optimize/).
- Composer path repositories допускают mirror/symlink; reference modes не гарантируют
  хэш каждого PHP-файла. Следовательно, одного lock для freshness недостаточно.
  [Composer path repositories](https://getcomposer.org/doc/05-repositories.md#path).
- Laravel parallel testing создаёт БД по process token и предоставляет hooks для других
  ресурсов. Это не готовое доказательство всей изоляции Edufy.
  [Laravel 13 testing](https://laravel.com/framework/docs/13.x/testing#parallel-testing-and-databases).
- Роли PostgreSQL общие для cluster, поэтому отдельные database names не изолируют смену
  паролей. [PostgreSQL 16 roles](https://www.postgresql.org/docs/16/database-roles.html).
- PHPUnit различает выбор test file и фильтр имени; узкий filter сам по себе не доказывает
  дешёвый discovery. Версия `13.4.1` установлена в `apps/ai/composer.lock`; соответствует
  [PHPUnit 13.4 CLI](https://docs.phpunit.de/en/13.4/textui.html#selecting-tests).

Ограничения и решения Edufy выше выведены из исходников; внешние документы подтверждают
семантику платформ, но не обещают измеренный speedup. Проверка итоговых документов и исправления
независимого ревью записываются в [review.md](review.md).
