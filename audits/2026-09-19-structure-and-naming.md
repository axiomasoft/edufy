# Edufy — структура, именования и повторное использование

Дополнение к основному аудиту (`2026-09-19-edufy-audit.md` [removed from tree 2026-10-10], восстановить: `git restore --source=85e63cec -- audits/2026-09-19-edufy-audit.md`). Дата: 2026-09-19. Это рекомендации и выявленные расхождения, не внесённые изменения в конвенции проекта. В отличие от функциональных F01–F18, большая часть замечаний ниже имеет приоритет Minor/Nit.

## Что сохранять

21 модуль с отдельным namespace и явной регистрацией provider — понятная основа. PSR-4-префиксы не конфликтуют с установленными пакетами. Все найденные интерфейсы `Modules/*/src` находятся в Contracts. `app/` содержит только bootstrap provider. Не нужны ещё один общий Service-слой, универсальный CRUD repository или разбиение на микросервисы ради количества файлов.

На снимке 1214 src-файлов / 52 519 строк: Domain 409 файлов, Application 289, Infrastructure 244, Contracts 216, Presentation 25; оставшиеся — провайдеры и отдельные корневые каталоги. Для крупного проекта основная проблема здесь — разные способы выражения одинаковых ролей и размытая публичная поверхность, а не слишком большие классы. Максимум наблюдённого размера — NotifyAction, 382 строки; размер сам по себе не находка.

## S01 · Minor · Генератор противоречит принятому правилу Actions

**Доказательство:** [ADR-004](../docs/03_Dev/ADR/ADR-004_mega_portal_architecture.md):129–138 требует операции без суффикса Action, DTO `*Data`, доменный сервис/адаптер final без readonly. [module-provider.stub](../Modules/Platform/stubs/module/module-provider.stub):8 рекомендует Action/Service suffixes; этот комментарий найден в **17 провайдерах**. **24 src-класса** заканчиваются на Action. Во множестве сервисов используется final readonly.

Причина дрейфа воспроизводится: новый модуль получает неверную подсказку из скаффолда. Сначала исправить источник генерации после согласования точного контракта. Затем обновить существующие проекции и классы отдельными небольшими группами, учитывая bindings, callbacks, string FQCN, tests и документацию.

Есть и внутренняя неоднозначность ADR: Contracts объявлен единственной публичной поверхностью, рядом Actions названы единственной публичной точкой входа снаружи. Рабочая трактовка для уточнения ADR: внешний модуль зависит от Contracts; реализация операции находится в Application и доступна через этот контракт. Прямой импорт Application соседнего модуля не должен становиться разрешённым из-за слова «Action».

Readonly сервиса само по себе не вызывает обнаруженного runtime-дефекта. Не следует массово удалять модификатор только ради старого текста: либо подтвердить старое ограничение, либо изменить его явно с обоснованием. Обязательное исходное расхождение и предпочтение ревьюера — разные вещи.

## S02 · Minor · Одни роли классов лежат в разных местах

| Роль | Фактические варианты | Направление выравнивания |
|---|---|---|
| Машины состояний | `Domain/Fsm` — 41 файл; `Domain/StateMachines` — 5 | Выбрать одно имя каталога, например существующий преобладающий `Fsm`; переносить со всеми FQCN-ссылками |
| Детекторы инвариантов | `Domain/Detectors` — 30; `Infrastructure/Detectors` — 42 | Разделять по ответственности: чистый предикат в Domain; SQL-обход/отчёт по нарушениям в Infrastructure. Не переносить только ради симметрии |
| Авторизационные policy | `Journal/Policies`, `AiCore/Policies`, `Analytics/Domain/Policies`, `Clubs/Application/Sessions` | Зафиксировать место именно actor/resource authorization. CalendarPolicy, RetentionPolicy и модель MessagePolicy — другие смыслы, им не нужна общая папка |
| HTTP-адаптеры | `Messenger/src/Http`, `Billing/src/Presentation/Http` | Принятый Presentation/Http для входного транспорта; адаптеры внешнего Chatom остаются Infrastructure/Chatom |
| Console-команды | Большинство `Presentation/Console`; [Analytics BackfillCommand](../Modules/Analytics/src/Application/Daily/BackfillCommand.php):12 в Application | Перенести CLI parsing/output в Presentation, расчёт оставить Application |

Счётчики показывают файлы, а не число самостоятельных runtime-проблем. Переносы не должны объединять разные предметные правила только из-за одинакового суффикса.

## S03 · Major, продолжение P16.12 · Публичные DTO не должны раскрывать mutable-модели владельца

Примеры: [CreditLedger](../Modules/Billing/src/Contracts/CreditLedger.php):7 возвращает CreditEntry; [KnowledgeProfile](../Modules/AiCore/src/Contracts/KnowledgeProfile.php):7 возвращает KnowledgeMapEntry; [ProviderDispatchOutcome](../Modules/ContentStudio/src/Contracts/ProviderDispatchOutcome.php):7 содержит VidGenerationJob; часть Files Contracts принимает и возвращает File.

Потребитель получает возможность знать внутренние Eloquent-поля, лениво грузить связи и сохранять модель мимо writer. Изменение внутренней модели становится изменением межмодульного API. Внешний API должен передавать идентичность/результат/факты через Contracts, а запись оставаться у владельца. Public enum, необходимый consumer, также должен быть частью согласованной публичной поверхности, а не случайной Domain-зависимостью.

Не нужно создавать DTO на каждый внутренний запрос. Приоритет — реально пересекающие модули контракты, уже отмеченные Deptrac. Для этих API изменение имён параметров тоже является изменением контракта: PHP named arguments связывают caller с именем. F06 показывает реальную цену несогласованного вызова.

## S04 · Minor · Копии предметных правил, которые уже имеет смысл объединить

Простой поиск совпадающих нормализованных блоков (12 значимых строк, без import/comment/namespace) дал следующие кандидаты; после него тела методов прочитаны вручную. Процент дублирования всего проекта не измерялся.

| Дублирование | Доказательство | Предлагаемый владелец и граница |
|---|---|---|
| Восстановление учебного периода сдачи | [ReviewAndReturnAction](../Modules/Journal/src/Application/Homework/ReviewAndReturnAction.php):55 и [ConfirmAiCheckAction](../Modules/Journal/src/Application/Homework/ConfirmAiCheckAction.php):88 — одинаковый `termId()` | Небольшой resolver в Journal, вызываемый обоими workflow внутри их транзакций. Проверяет согласованность Assignment/Submission и возвращает период |
| Проверка исторических концов перевода | [CoordinatorMembershipMismatchDetector](../Modules/Contingent/src/Domain/Detectors/CoordinatorMembershipMismatchDetector.php):14 и [IncompleteTransferDetector](../Modules/Contingent/src/Domain/Detectors/IncompleteTransferDetector.php):14 — одинаковый запрос | Один owner query/predicate; оставить две именованные инвариантные проверки, если они нужны отчётности. Не поддерживать копии SQL |
| Разбор crisis output | [CrisisAgent](../Modules/AiCore/src/Infrastructure/Agents/CrisisAgent.php):24 и [CrisisFork](../Modules/Moderation/src/Application/Crisis/CrisisFork.php):139 — одинаковый parser | Typed result/публичный parser у владельца AI-выхода; Moderation использует Contracts, а не импортирует внутренний агент |
| Две модели одной identity-таблицы | Identity/Contingent `Consent`, `ParentLink` | Уже P16.11: один владелец и reader-contract. Не заводить третий общий Model |

Особенно важен первый дубль: период влияет на действительность оценки. Исправление одной копии без второй разойдёт ручную и AI-проверку.

Не всякое сходство надо устранять. Factories с разными предметными defaults, небольшие enum и отдельные Policies похожей формы можно оставлять. [Pipeline/ArchiveModule](../Modules/ContentStudio/src/Application/Content/Pipeline/ArchiveModule.php):9 сейчас лишь пересылает вызов в Publication/ArchiveModule; это **Nit**: удалить обёртку при отсутствии отдельного контрактного/совместимого назначения, но не создавать универсальный dispatcher вместо неё.

## S05 · Minor · Повторное использование не должно обходить границы модулей

[KbPretrainingCompletionRetentionPolicy](../Modules/ContentStudio/src/Infrastructure/Lifecycle/KbPretrainingCompletionRetentionPolicy.php):7 и RejectedVidAssetsRetentionPolicy берут `AiCore/Infrastructure/Lifecycle/Concerns/PurgesRowsByRetentionDays`. Так экономится копия SQL, но ContentStudio зависит от внутренней реализации AI.

Вынести лишь действительно общую механическую часть к согласованному lifecycle-владельцу Platform и открыть узкий контракт, а выбор носителя/срока/исключений оставить модулю. Учесть уже существующий TombstoneRetentionRunner; delete-retention и tombstone имеют разные семантики, их нельзя механически слить. Shared helper не должен давать произвольному consumer неограниченный raw-доступ к чужим таблицам.

## S06 · Minor · Известные расходы растут с историей данных

| Путь | Что видно в коде | Что улучшать и измерять |
|---|---|---|
| Ledger checkpoints | [LedgerQueryRepository](../Modules/Billing/src/Infrastructure/Ledger/LedgerQueryRepository.php):38,58 использует OFFSET last_seq и COUNT истории | Совместно с F05 — seek по устойчивой позиции цепочки; EXPLAIN на репрезентативной истории. Checkpoint должен ограничивать читаемую работу, а не только число возвращённых строк |
| Родительский digest на каждое событие | [ParentDigestProjector](../Modules/Analytics/src/Application/Digest/ParentDigestProjector.php):169 перебирает все mark IDs и вызывает visibility/timestamp по одному | Использовать существующий batch-интерфейс ParentVisibility, получать timestamps пачкой или через owner aggregate. Стоимость O(истории оценок) на событие установлена по коду, фактическая latency не измерялась |
| Каждый школьный SQL | [TenantSqlGuard](../Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php):81 запрашивает schema hasColumn, многократно разбирает backtrace | Уже P16.14: ограниченный metadata cache/owner registration. Не снимать tenant enforcement ради ускорения; проверить длинноживущий worker, смену контекста, invalidation после DDL |

Это конкретные точки роста стоимости, а не утверждение о проваленном production SLO. Для принятия оптимизации нужны query-count/EXPLAIN/нагрузочные данные на этих путях.

## Карта единого языка: что считать чем

| Различие | Рекомендуемое правило | Пример/применение |
|---|---|---|
| Аккаунт, ученик, инициатор | Не смешивать `userId`, `studentId`, `actorId`/`initiatedBy` | F02: существующий user ещё не означает ученика преподавания |
| Предмет и преподавание | `disciplineId` — учебный предмет; `classSubjectId` — преподавание в классе/группе | Сокращённый `subjectId` допустим в явно типизированном внутреннем контракте, но опасен на межмодульном стыке |
| Школа как объект и как идентификатор | `$school` для объекта, `$schoolId` для UUID | [BelongsToSchoolScope](../Modules/Platform/src/Infrastructure/Tenancy/BelongsToSchoolScope.php):20 использует `$school` для ID; небольшой локальный rename повышает ясность |
| Общая school-or-null область и Club | Имя отражает фактическую область | [TenantSqlGuard](../Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php):286–295 переменная `$nullableClubScope` обслуживает также AI, Moderation, ParentDigest; точнее `$hasAllowedNullableSchoolScope` |
| Школьное и классное членство | В cross-module параметрах уточнять `schoolEnrollmentId` / `classEnrollmentId` | Не унифицировать SchoolEnrollment и StudentEnrollment в одну сущность: у них разное зерно |
| Попытка и исправление | `attempt` — новая сдача; `correction` — версия той же логической оценки | Следовать [Journal CONTEXT](../Modules/Journal/CONTEXT.md), сохранять root/effective leaf; F15 |
| Заявка и зачисление | EnrollmentRequest — лид; Enrollment — учебный факт | F10: переходы заявки должны обеспечивать данные для следующего шага |
| Календарная дата и момент | `*On`/явный date — дата; `*At` — timestamp | На границе сравнения обязательно выбрать часовой пояс/интервал; F12 |
| Результат AI и состояние задачи | `output`, `status`, `confirmation` — разные факты | `completed` не заменяет сохранённый output или проверенный asset; F04/F16 |
| Деньги и кредиты | Чётко называть amount/delta/balance и единицу в DTO | Не смешивать цену в деньгах и кредитный delta; сохранять принятые decimal-строки |

В выборочном поиске `$uid/$sid/$cid/$scid/$ctx/$res/$tmp` в src совпадений не найдено; обвинять проект в массовых односимвольных переменных оснований нет. `$row` в коротком SQL mapping допустим. В длинном workflow с несколькими carrier лучше `$enrollment`, `$submission`, `$payment`, чтобы связь с предметной сущностью читалась без поиска присваивания. Массовую замену `$data/$row` не рекомендую.

## Имена классов и методов: конкретное предложение

1. Сохранить `Contracts` как единственную внешнюю поверхность. Операции Application называть глагол+объект; согласно текущему ADR — без Action: `IssueAssignment`, `ConfirmAiCheck`, `FinalizeTerm`. До переносов согласовать, как это соотносится с уже принятой группировкой `Application/<UseCase>` и текстом про `Actions/`.
2. `Reader` — запрос фактов, `Writer` — владелец мутаций, `Policy` — решение о доступе/правиле, `Guard` — предусловие перехода. `Service` оставлять только там, где класс действительно объединяет связанный набор операций; не переименовывать каждый Writer в Service.
3. Для DTO канон сейчас требует `*Data`, но Contracts уже содержит 77 `readonly class`: 14 `*Data`, 11 `*Result`, 7 `*Input`, 45 с другими окончаниями. Это **лексическая статистика**, не доказательство, что все 77 — DTO. Либо придерживаться `*Data` для переноса данных и документировать отдельные Request/Result/VO, либо явно пересмотреть ADR. Не переименовывать смысловой `CreditGateResult` в бессодержательный `Data` только ради одинакового суффикса.
4. `Job` должен ясно означать отложенную работу, если так принято проектом. [MaterializeClubSessionsJob](../Modules/Clubs/src/Application/Materialization/MaterializeClubSessionsJob.php) и [SchoolAnalyticsJob](../Modules/Analytics/src/Application/Daily/SchoolAnalyticsJob.php) вызываются как обычные объекты. **Nit:** документировать это исключение или назвать операции MaterializeClubSessions/RebuildSchoolAnalytics; наличие слова Job не доказывает queue/schedule wiring.
5. Физические `Cnt*`, `Vid*`, `Kb*` — сложившийся словарь ContentStudio. **Nit:** перед внешним API проверить понятность `ContentModule`/`KnowledgeEntry`; не проводить тотальный rename таблиц/моделей без реального конфликта терминов. Публичные названия важнее локальных сокращений.
6. Public method/constructor parameter names считать частью API из-за named arguments. Rename класса проверять по imports, bindings, policies, morph map, event registry, PHP callbacks и строковым class-name. Статический поиск и собственные проверки границ должны сопровождать rename.

## Минимальный набор проверок единообразия после ремонта

- Scaffolder генерирует пример модуля, соответствующий зафиксированным class conventions; проверяется именно generator output.
- PSR-4 path↔namespace, регистрация модуля, Contracts-only и публичные return/parameter types проверяются автоматически.
- Pint запускается по рабочим PHP-каталогам с исключением vendor, generated cache, plans/artifacts/preimages. Pint не заменяет проверку предметного языка.
- PHPStan отделяет реальные unknown parameters/missing methods от повторяющегося долга типов Eloquent; ownership-rule сначала чинится в P16.10.
- Feature/contract tests проверяют межмодульный сценарий, denied/failed/retry и историю, а не только enum/status после прямого вызова внутреннего метода.

Эти проверки привязаны к наблюдённым расхождениям. Общий процент покрытия, предельный размер класса или обязательный Repository для каждой модели не предлагаются.
