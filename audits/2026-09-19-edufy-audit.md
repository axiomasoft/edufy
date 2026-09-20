# Edufy — аудит реализованного объёма, 19 сентября 2026

## Дополнение: второй проход и исполнение

После исходного аудита добавлены [F19 и S07–S10](2026-09-19-structure-second-pass.md). Для Grok 4.6 и Composer 2.5 подготовлен [пакет из 25 этапов](2026-09-19-execution/README.md), [единый журнал готовности и моделей](2026-09-19-execution/progress.md) и [финальная проверка](2026-09-19-execution/FINAL-VERIFICATION.md). [Целостность пакета проверена](2026-09-19-execution/PLAN-INTEGRITY.md), назначения каждой стадии записаны в карточках. Начинать исполнение с README → E00 на Composer 2.5. Ни один ремонт пока не выполнен. Исходный evidence ниже сохраняется историческим снимком; добавление этой ссылки не переписывает его hashes и результаты.

## Вывод

Модульный монолит и выбранные владельцы предметных областей подходят проекту. Переписывание архитектуры не требуется. Приоритет сейчас — восстановить целостность сквозных сценариев и работающие проверки границ. Косметическое переименование классов само по себе не устранит обнаруженные ошибки доступа, платежей, оценивания и обработки AI-результатов.

Ниже **18 предметных и функциональных находок** с конкретными сценариями. Дополнительно выявлены невоспроизводимый CI, рост нарушений архитектурных границ, противоречие генератора архитектурному ADR и повторяющиеся бизнес-правила. Предложения по структуре, именованиям, переменным и дедупликации вынесены в [отдельный документ](2026-09-19-structure-and-naming.md). Результаты команд и ограничения — в [evidence](2026-09-19-evidence.json); воспроизводимые пробы без БД — [PHP-скрипт](2026-09-19-probes.php).

Аудит не меняет продуктовый код и не закрывает/переоткрывает пункты плана. Все записи этой работы находятся в `audits/`.

## Периметр и достоверность

- Проверялось рабочее дерево с HEAD `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24`, включая незакоммиченные и untracked реализации. Начальный `git status --short`: 106 изменённых записей, 3 удаления, 407 untracked-записей; последнее число включает каталоги, это не количество файлов.
- Инвентаризация: **21 модуль, 1534 PHP-файла в Modules, 1214 PHP-файлов в src, 52 519 строк src**. Library, Marketplace и Tutoring пока представлены провайдерами. Их запланированная функциональность не объявлена дефектом.
- Общий проход: архитектура, контракты, структура, именование, дублирование, статические проверки и CI. Углублённые проходы: Journal/Clubs; Billing/AiCore/ContentStudio; Messenger/Showcase/Analytics. Identity, Contingent, SchoolOrg, Timetable, Moderation, Government, Files и Notifications проверены выборочно на стыках и по прежним находкам. Это не построчная сертификация всех 1214 классов/файлов.
- Основания: действующий код, ADR-004, карта модулей, предметные контракты, тесты, journal и execution evidence плана `2026.08.06-EDUFY-BUILD`. Методика `task:task-review` / `quality:code-review`: сценарий → последствие → доказательство → направление ремонта; предпочтение ревьюера не становится обязательным архитектурным правилом.
- Полный suite и DB/concurrency-тесты **не запускались**: план продолжает исполняться в общей среде. Ни одна гонка ниже не объявляется воспроизведённой в БД. Для них приведено статическое доказательство и необходимая проверка исправления. Пробы F06/F07/F09 исполнены на реальных методах без bootstrap и БД.
- Публичный HTTP exploit не заявляется. Замечания к PHP-фасадам означают дефект принятого серверного контракта; наличие внешнего маршрута и конкретной модели атак проверялось не для каждого сценария.
- Состояния плана расходятся: P12.3/P12.4 имеют `closed-green` в journal при `Not started` в state; P9.2 имеет реализацию и verification, но не terminal event; handoff/evidence утверждают P13.3, state и journal этого не подтверждают. Поэтому завершённость не определялась по одному сводному status. Активное дерево не является атомарным снимком; hashes рассмотренных ссылок сохранены в evidence.

Severity: **Major** — существенный дефект, требующий ремонта либо явного принятия остаточного риска; **Minor** — ограниченное расхождение; **Nit** — необязательное предпочтение. Уверенность в F01–F18 высокая относительно описанного кода; ограничения downstream-эффектов указаны отдельно.

## Подтверждённые находки

### F01 · Major · Messenger разрешает связь взрослого с посторонним ребёнком по переданному classId

**Место:** [MessengerGate.php](../Modules/Messenger/src/Application/Gate/MessengerGate.php):234,270,274. **Владелец:** P10.2/P10.9. **Измерение:** security, предметная связь взрослый–ребёнок.

`OwnClassOnly` проверяет наличие `classId`; ветка teacher/homeroom считает любое ненулевое значение достаточной легитимной связью. Принадлежность ребёнка классу и преподавание актора не проверяются. Для club leader проверяется только право руководить секцией, но не членство целевого ребёнка.

**Сценарий:** учитель, посторонний ученик 13–17 лет, произвольный непустой classId и остальные разрешающие настройки → `authorizeConnection()` возвращает allow → `direct()` создаёт контакт. Аналогично руководитель секции может указать ребёнка вне неё. Это нарушает заявленный запрет adult→stranger child в обязательном шлюзе.

**Исправление и проверка:** получать фактическую пару actor↔class/club↔student через reader владельца, с tenant-контекстом; неизвестная связь означает отказ. Проверить чужой класс, класс другой школы, постороннего участника секции и легитимные связи. Проверка непустого UUID не заменяет проверку отношения.

### F02 · Major · Итоговую оценку можно записать ученику вне преподавания

**Место:** [FinalizeTermAction.php](../Modules/Journal/src/Application/Finalization/FinalizeTermAction.php):114,141; [JournalPolicy.php](../Modules/Journal/src/Policies/JournalPolicy.php):30. **Владелец:** уже закрытый P16.1. **Измерение:** authorization/data integrity.

`finalizeFinal()` проверяет учителя и учебный год, но не участие `studentId` в преподавании. `kind=exam`, ручное значение и UUID существующего пользователя из другой школы достаточны для создания `jrn_marks` школы преподавателя. FK на users подтверждает существование пользователя, а не учебное отношение. В term-пути аналогичная предметная проверка уже есть.

**Исправление и проверка:** owner-проверка исторического участия в преподавании за нужный год. Отрицательные случаи: другая школа, другой класс, взрослый пользователь; положительный — ученик, уже вышедший из класса после оцениваемого периода. Не заменять историческую проверку текущим active-членством.

### F03 · Major · Успешный платёж и начисление кредитов расходятся после сбоя

**Место:** [ProcessWebhookEvent.php](../Modules/Billing/src/Application/Webhooks/ProcessWebhookEvent.php):28,41,86,90; [ProcessWebhooksCommand.php](../Modules/Billing/src/Presentation/Console/ProcessWebhooksCommand.php):25; [ReceiveProviderWebhook.php](../Modules/Billing/src/Application/Webhooks/ReceiveProviderWebhook.php):43. **Владелец:** P9.5, Done. **Измерение:** atomicity/retry.

ConfirmPayment и MarkInvoicePaid исполняют разные FSM-транзакции. `runPlatform()` переключает контекст, но не открывает общую транзакцию. Сбой при invoice.pay/ledger после коммита payment.succeed оставляет платёж succeeded, счёт issued, начисления нет. Повторная обработка возвращается на проверке `payment != pending`, не восстанавливая invoice. Inbox после исключения получает failed; штатная команда выбирает только received, повторная доставка делает insertOrIgnore и failed не перезапускает. `lockForUpdate()` inbox вне общей транзакции не удерживает замок до конца обработки.

**Исправление и проверка:** единица атомарности payment + invoice + ledger + processed, идемпотентное восстановление частично завершённого события, политика retry временных ошибок. Fault injection между переходами; ранний webhook до локального payment; повторная доставка; два обработчика одного события.

### F04 · Major · Автоматические AI-прогоны завершаются без сохранения результата

**Место:** [StartAgentRun.php](../Modules/AiCore/src/Application/Run/StartAgentRun.php):163–190; [AgentTaskReaderImpl.php](../Modules/AiCore/src/Infrastructure/Persistence/AgentTaskReaderImpl.php):25. **Владелец:** P8.3, Done. **Измерение:** correctness.

LLM output сохраняется для Prescreen и передаётся в await_confirmation, но в ветке `confirmRequired=false` вне Prescreen переменная `$output` теряется: вызывается complete без writeOutput. Payload изначально содержит null. Сценарий доступен в реестре для автоматических агентов, включая lesson_summary/content agents. Metering выполнен, при положительной цене списываются кредиты, а публичный reader результата возвращает null.

**Исправление и проверка:** сохранять валидированный output перед успешным завершением; проверить чтение результата через AgentTaskReader для automatic, prescreen и confirmation веток, а не только конечный status.

### F05 · Major · Позиция в ledger определяется неуникальным created_at

**Место:** [AppendEntry.php](../Modules/Billing/src/Application/Ledger/AppendEntry.php):48,83; [LedgerQueryRepository.php](../Modules/Billing/src/Infrastructure/Ledger/LedgerQueryRepository.php):38,58; [CreditEntry.php](../Modules/Billing/src/Domain/Models/CreditEntry.php):25. **Владелец:** реализация P9.2; formal terminal отсутствует. **Измерение:** ordering/retry.

Хвост выбирается только `created_at DESC`. Модель не переопределяет формат даты; установленная PostgreSQL grammar выдаёт `Y-m-d H:i:s`. Несколько проводок за секунду имеют одинаковый ключ сортировки. Row lock на счёте не определяет порядок таких строк: при следующей вставке можно выбрать не хвост и получить конфликт уникального prev_entry_id. Встроенный retry повторяет запрос внутри той же транзакции; после SQL-ошибки PostgreSQL требуется откат соответствующей транзакции/savepoint.

**Исправление и проверка:** закрепить однозначную позицию цепочки/указатель хвоста под account lock и единый порядок reader/checkpoint/reconciliation. Сам по себе добавленный UUID tie-breaker ещё должен соответствовать принятому порядку цепочки. Проверить минимум три записи с одинаковым created_at и конфликт на реальных двух соединениях. Не объявлять ошибку каждого такого запуска гарантированной: доказана неоднозначность сортировки и небезопасная retry-граница. [PostgreSQL: ORDER BY](https://www.postgresql.org/docs/16/queries-order.html).

### F06 · Major · AI-событие обрывает обновление родительского дайджеста

**Место:** [ParentDigestProjector.php](../Modules/Analytics/src/Application/Digest/ParentDigestProjector.php):76,86. **Владелец:** P10.7, Done. **Измерение:** correctness.

`projectAiTask()` передаёт `markId: null`, отсутствующий в сигнатуре upsertRow. Для lesson_summary/recommendations при найденном артефакте и связанном родителе возникает `Error: Unknown named parameter $markId`. Подписчик включён через AiCore events registry. Ошибка воспроизведена reflection-пробой на реальном методе; БД не требуется.

**Исправление и проверка:** согласовать вызов с сигнатурой; сквозной тест aicore.task.completed→artifact→parent digest. Тесты исключительно событий оценок этот путь не проверяют.

### F07 · Major · Канал класса получает права обычной группы

**Место:** [ChatomMessengerDriver.php](../Modules/Messenger/src/Infrastructure/Chatom/ChatomMessengerDriver.php):200; [config/chatom.php](../config/chatom.php):83,98; [контракт Chatom](../docs/03_Dev/design/17_CHATOM_MESSENGER.md):124. **Владелец:** P10.9, Done. **Измерение:** authorization/contract.

ClassChannel попадает в default `edufy_group`, хотя принят маппинг class/announcement→edufy_announcement. У member группы есть send_message, у announcement — нет. Ученики получают возможность писать в канал объявлений класса. Реальный mapper в probe возвращает edufy_group.

**Исправление и проверка:** явное отображение всех ChannelKind; проверить эффективные права канала, созданного из host enum, а не только заранее выбранного package type.

### F08 · Major · Prescreen получает фиктивную возрастную группу для любого отправителя

**Место:** [PrescreenGatePipe.php](../Modules/Messenger/src/Infrastructure/Chatom/Pipes/PrescreenGatePipe.php):32; [PrescreenAdapter.php](../Modules/Moderation/src/Application/Prescreen/PrescreenAdapter.php):31; [канон модерации](../docs/03_Dev/design/18_UGC_MODERATION.md):99. **Владелец:** P10.4/P10.9. **Измерение:** safety-input contract.

Всем отправителям передаётся `age_band=13_plus`. Канон задаёт child/teen/adult/unknown из Identity с minor-политикой для unknown. Adapter проверяет лишь непустую строку. Вход safety-контура неверен независимо от конкретного внешнего вердикта; изменение поведения внешнего провайдера здесь не воспроизведено и не утверждается.

**Исправление и проверка:** единый Identity resolver возрастной группы, закрытый набор значений, unknown с установленным floor; четыре контрактных сценария и тест sender с неизвестным возрастом.

### F09 · Major · Реальный Chatom-драйвер молча удаляет вложения

**Место:** [ChatomMessengerDriver.php](../Modules/Messenger/src/Infrastructure/Chatom/ChatomMessengerDriver.php):120,213. **Владелец:** P10.9, Done. **Измерение:** data loss/adapter contract.

mapAttachments выполняет `unset($attachments)` и всегда возвращает `[]`. Штатная отправка текста с файлом сохраняет сообщение без вложений; тот же путь используется при повторной отправке удержанного сообщения. Это подтверждено без БД на реальном mapper с непустым входом.

**Исправление и проверка:** host attachment→AttachmentData, явная ошибка неподдерживаемого формата. Проверить send→persist→history и release held с вложением через реальный драйвер.

### F10 · Major · Публичная заявка на зачисление не доходит до approve через свой фасад

**Место:** [ShowcaseWriter.php](../Modules/Showcase/src/Application/ShowcaseWriter.php):79; [ShowcaseWriter contract](../Modules/Showcase/src/Contracts/ShowcaseWriter.php):15; [EnrollmentRequestGuard.php](../Modules/Showcase/src/Domain/Fsm/Guards/EnrollmentRequestGuard.php):25. **Владелец:** P10.6, Done. **Измерение:** workflow completeness.

submitRequest не принимает childGrade, creationPayload оставляет его null. Approve требует child_grade. Ни takeInReview, ни иной метод публичного writer не позволяют дополнить заявку. Поэтому submitRequest→takeInReview→approve заканчивается отказом. Успешный тест использует другой вход registerRequest(childGrade: 5), не продолжая исходную публичную заявку.

**Исправление и проверка:** операция уполномоченного дополнения заявки при рассмотрении либо предусмотренный ввод при подаче. Проверить полный путь исходной заявки без прямого обновления модели в тесте. Сохранять различие «заявка» и «зачисление».

### F11 · Major · Две активации могут занять одно оставшееся место в секции

**Место:** [ClubMembershipGuard.php](../Modules/Clubs/src/Domain/Fsm/Guards/ClubMembershipGuard.php):45,50; [NamedStateMachine.php](../Modules/Platform/src/Infrastructure/StateMachine/NamedStateMachine.php):72. **Владелец:** P7.3, Done. **Измерение:** concurrency.

FSM блокирует отдельную ClubMember. Два разных ученика получают разные замки, оба COUNT(active) видят свободное место и проходят capacity guard. Club читается без общей блокировки. Уникальность club_id+student_id не ограничивает число разных участников.

**Исправление и проверка:** общая сериализация по Club с согласованным порядком замков; двухсоединительный тест на последнее место. Последовательный тест уже заполненной секции не доказывает защиту от этой гонки.

### F12 · Major · Историческая посещаемость секции использует неверную временную границу

**Место:** [ClubAttendancePolicy.php](../Modules/Clubs/src/Application/Sessions/ClubAttendancePolicy.php):40; [ClubSession.php](../Modules/Clubs/src/Domain/Models/ClubSession.php):41. **Владелец:** P7.4, Done. **Измерение:** temporal domain correctness.

joined_at сравнивается с session.date, то есть полуночью. Ребёнок принят сегодня в 10:00, занятие сегодня в 17:00 — проверка 10:00≤00:00 отказывает. Дополнительно требование текущего status=active запрещает внести историческую посещаемость ученику, который вышел из секции уже после занятия.

**Исправление и проверка:** предикат участия на момент/интервал занятия в часовом поясе школы, включая завершённые эпизоды. Приём в день занятия, уход после занятия, попытка отметить до вступления. Положительные фикстуры с joined_at неделю назад недостаточны.

### F13 · Major · Перематериализация не снимает занятия исчезнувшей сетки

**Место:** [CloseScheduleRow.php](../Modules/Clubs/src/Application/Schedule/CloseScheduleRow.php):24; [MaterializeClubSessionsJob.php](../Modules/Clubs/src/Application/Materialization/MaterializeClubSessionsJob.php):54,77. **Владелец:** P7.4, Done. **Измерение:** reconciliation.

Закрытие сетки меняет valid_to, материализатор только upsert'ит применимые строки. После close/open с переносом с 15:00 на 17:00 прежние будущие planned-занятия остаются. Добавленный праздник также вызывает continue, не снимая ранее созданную сессию.

**Исправление и проверка:** сверять материализованное окно с новым набором generated sessions; отменять исчезнувшие planned по принятой политике, сохраняя held/cancelled и ad-hoc. Проверить изменение источника, а не только повтор идентичного прогона.

### F14 · Major · Отклонение AI-проверки и состояние сдачи неатомарны

**Место:** [RejectAiCheckAction.php](../Modules/Journal/src/Application/Homework/RejectAiCheckAction.php):35,49. **Владелец:** P8.4, Done. **Измерение:** atomicity/retry.

Нет внешней транзакции и блокировки Submission. Сначала коммитится task.reject, затем меняется submission и очищается ai_task_id. Сбой между шагами оставляет task=rejected и submission=ai_checked. Повторный reject/confirm отклоняется проверкой isAwaitingConfirmation.

**Исправление и проверка:** общая транзакция текущего монолита, блокировка submission и согласованный с Confirm порядок замков, идемпотентное восстановление. Fault injection между шагами и конкурирующие confirm/reject.

### F15 · Major · Годовой расчёт может учитывать уже исправленную экзаменационную оценку

**Место:** [FinalizeTermAction.php](../Modules/Journal/src/Application/Finalization/FinalizeTermAction.php):262. **Владелец:** P16.1, Done. **Измерение:** effective-version correctness.

Term-оценки разрешаются через EffectiveMarkQuery, examMarkId читается непосредственно по PK. Экзамен 2→коррекция 5; годовая exam_weighted с исходным examMarkId включает старую 2. Это противоречит требованию калькулятора принимать действующие версии.

**Исправление и проверка:** разрешать root→effective leaf либо явно отвергать superseded ID. Проверить именно коррекцию экзамена до годового расчёта, а не только коррекцию уже рассчитанной годовой оценки.

### F16 · Major · Общий content pipeline создаёт фиктивные подтверждения и результаты

**Место:** [GenerateScript.php](../Modules/ContentStudio/src/Application/Content/Pipeline/GenerateScript.php):24,36; [GenerateStoryboard.php](../Modules/ContentStudio/src/Application/Content/Pipeline/GenerateStoryboard.php):24; [RunConsistencyCheck.php](../Modules/ContentStudio/src/Application/Content/Pipeline/RunConsistencyCheck.php):32; [AssembleModule.php](../Modules/ContentStudio/src/Application/Content/Pipeline/AssembleModule.php):37. **Владелец:** P12.4, journal closed-green; P12.6 использует этот контур. **Измерение:** provenance/correctness.

При отсутствии actor создаётся `User::factory()` в Application. Script получает literal visual/audio и approved; storyboard — approved и одну фиксированную 30-секундную сцену. ConsistencyCheck превращает факт dispatch в succeeded/consistency_pass без чтения verdict. Assembly создаёт storage_ref assembled/<id> без создания/проверки файла. Это поведение находится в общих операциях, а не в тестовых fake adapters.

**Исправление и проверка:** synthetic-результаты изолировать в явно внедряемых fake/seed-fixtures. Production-операции должны потреблять реальные outputs, соблюдать предусмотренное подтверждение, проверять verdict и наличие артефакта. Actor должен быть явным или разрешённым системным субъектом. Проверить отсутствие Faker/autoload-dev в production, отрицательный consistency verdict и отсутствующий assembled file. Зелёный обход FSM не доказывает наличие предметного результата.

### F17 · Major · Платная генерация стартует до проверки production provider, отказ игнорируется

**Место:** [AgentRunnerGateway.php](../Modules/ContentStudio/src/Infrastructure/Pipeline/AgentRunnerGateway.php):74; [DispatchVidGenerationJob.php](../Modules/ContentStudio/src/Application/Content/Providers/DispatchVidGenerationJob.php):47; [DispatchGenerationJobs.php](../Modules/ContentStudio/src/Application/Content/Pipeline/DispatchGenerationJobs.php):51,71. **Владелец:** P12.3/P12.4, journal closed-green. **Измерение:** paid-work lifecycle.

Сначала синхронно завершается AgentRunner, затем проверяются provider и cross-border gate. При отказе возвращается denied; вызывающий pipeline игнорирует outcome и переводит module.generate. При положительной цене content_video_gen/content_tts_gen это также означает списание без video job. При ценах seeder=0 финансового эффекта нет, ошибка перехода остаётся.

**Исправление и проверка:** preflight доступности до платного запуска, обработка denied, согласованный момент завершения оплачиваемой операции. Полный pipeline-тест с положительной ценой, доступным LLM и запрещённым/неподключённым video provider.

### F18 · Major · Для принятой ежедневной аналитики не подключён штатный запуск

**Место:** [AnalyticsServiceProvider.php](../Modules/Analytics/src/AnalyticsServiceProvider.php):30; [BackfillCommand.php](../Modules/Analytics/src/Application/Daily/BackfillCommand.php):17; [routes/console.php](../routes/console.php). **Владелец:** P10.7, Done. **Измерение:** operational wiring.

SchoolAnalyticsJob зарегистрирован в DI. Единственный найденный production caller — ручной backfill с from/to/confirm. В репозиторных schedules/dispatch нет автоматического D−1 запуска, хотя P10.7 его обещает. Расчёт при прямом вызове может проходить тесты, но витрина сама не обновляется. Внешний cron вне репозитория не проверен; его наличие не подтверждено.

**Исправление и проверка:** подключить штатный инкрементальный запуск с tenant-перебором, защитой пересечений и наблюдаемым последним успешным расчётом. Проверить регистрацию расписания и повтор D−1; backfill оставить отдельной явной операцией.

## Архитектура и проверки

### Q01 · Major · Текущий CI не воспроизводит установленный стек

**Место:** [.github/workflows/tests.yml](../.github/workflows/tests.yml):24,58,79; [composer.json](../composer.json):27; [composer.lock](../composer.lock).

Matrix содержит PHP 8.3, тогда как lock содержит Pest 5.0.4 с PHP ^8.4 и PHPUnit 13.2.6 с PHP >=8.4.1. Такой dev-install на 8.3 невозможен. Workflow подготавливает /opt/azguard, но не /opt/chatom/packages/core; Chatom зафиксирован как dist.type=path. Чистому runner нужен локальный каталог пакета, lock сам его не скачает. [Composer: path repositories](https://getcomposer.org/doc/05-repositories.md#path).

В workflow отсутствуют вызовы Deptrac/PHPStan/Pint. Поэтому наличие отдельных локальных архитектурных команд не означает, что они охраняют каждое изменение. Реального запуска GitHub CI в этом аудите не было; вывод получен из workflow и lock. Исправлять подготовку всех path-пакетов, совместимую матрицу и затем подключать диагностические проверки с честным учётом существующего долга.

### Q02 · Major, существующий долг · Contracts-only пока не обеспечен

Строгий Deptrac: **422 violations, 194 uncovered**, exit 1. PHPStan max: **3377 file errors**, exit 1. Это не 3377 отдельных багов. Нужны разбор причин и исправление владельцев, а не массовое подавление.

Пример реального расширения зависимости: [KbPretrainingCompletionRetentionPolicy.php](../Modules/ContentStudio/src/Infrastructure/Lifecycle/KbPretrainingCompletionRetentionPolicy.php):7 импортирует внутренний AiCore trait. Публичные [CreditLedger.php](../Modules/Billing/src/Contracts/CreditLedger.php):7 и [KnowledgeProfile.php](../Modules/AiCore/src/Contracts/KnowledgeProfile.php):7 возвращают Eloquent-модели владельца. В Contracts найдены также Domain enum dependencies. Это подтверждает продолжение A01 предыдущего аудита, ремонт P16.12. Uncovered Carbon/Chatom и служебные типы нужно классифицировать отдельно от запрещённых продуктовых связей.

Прежний ownership-analyzer [TableOwnershipRule.php](../tests/Arch/Rules/TableOwnershipRule.php):96 всё ещё строит карту лишь по owns_tables, без owns_prefixes/not_owned. Поэтому часть ownership-диагностик ложная; восстановление анализатора уже предусмотрено P16.10. Не менять архитектуру только ради ошибочной диагностики.

### Q03 · Minor · Представления плана расходятся с журналом и evidence

P12.3/P12.4 имеют terminal записи в journal при Not started в state; P9.2 и P13.3 имеют execution evidence без соответствующего terminal event. В handoff уже указан следующий P13.4, в status P13 значится не начатым. Причину возникновения расхождений аудит не устанавливает и историю не исправляет.

**Направление:** штатным инструментом сверить journal-backed результаты и перегенерировать views; отдельно согласовать пункты без terminal evidence. Не дописывать GREEN по факту существования классов или по этому аудиту. Во время активного исполнения такие расхождения нужно учитывать как ограничение достоверности сводки.

## Что уже известно и не следует заводить второй раз

| Предыдущая находка / владелец | Текущее наблюдение |
|---|---|
| A01 → P16.12 | Contracts-only нарушения сохраняются и охватывают новые модули; Q02 — актуализация, не новый независимый долг |
| A02 → P16.10 | Ownership rule по-прежнему не учитывает префиксы/исключения |
| A03 → P16.11 | Identity и Contingent имеют разные модели тех же idt_parent_links / idt_consents |
| A04 → P16.14 | TenantSqlGuard вызывает schema hasColumn для каждого встреченного носителя, содержит продуктовые allowlists |
| A05/A07 → P16.15 | Modules/Identity/tests отсутствуют в phpunit.xml; guideline про PHP8.4/no Pest/no PHPStan устарел |
| P16.13 | Общий долг типов и форматирования; текущие числа не означают завершение ремонта |

См. [аудит 15 сентября](../plans/2026.08.06-EDUFY-BUILD/findings/implemented-scope-audit-2026-09-15.md). Новые F02/F15 касаются уже реализованного ремонта P16.1; их нельзя считать закрытыми только потому, что старые B-находки были исправлены.

## Рекомендуемая последовательность

1. До допуска соответствующих сценариев: F01/F02/F08 — отношения и safety; F03/F05/F17 — целостность денег; F16 — достоверность результата и авторства.
2. Восстановить сквозные сценарии: F04/F06, F07/F09/F10, F11–F15 и F18. Исправление принимать по указанному отказному сценарию и соседнему успешному пути.
3. Продолжить существующие P16.10–P16.15 с учётом нового объёма, восстановить CI Q01. Не складывать новые нарушения в безусловный baseline.
4. Выравнивать структуру по [карте рекомендаций](2026-09-19-structure-and-naming.md): сначала источник правил/генератор и границы, затем перемещения и локальные переименования. Не смешивать механический rename и исправление финансовой/учебной логики в одном нечитаемом изменении.

Это порядок приоритетов аудита, а не новый executable plan и не разрешение начать исправления.

## Отвергнутые гипотезы и внешние источники

- Гонка пересечения строк клубной сетки не включена: миграция с EXCLUDE gist защищает её. Это не снимает F11 про вместимость.
- Не объявлены дефектами отложенные Marketplace/Tutoring/Library и отсутствие реального SocKit за явным gate.
- Размер самого крупного класса (382 строки) не использован как доказательство плохого дизайна; важнее число обязанностей и сценарии изменения.
- Perplexity использован для поиска первоисточников; его синтез не принимался за доказательство. Прочитаны документация Composer path repositories, [PHP named arguments](https://www.php.net/manual/en/functions.arguments.php#functions.named-arguments) и PostgreSQL ORDER BY. Фактические версии PHP/package проверены локально. Новые архитектурные решения на основании внешних источников не принимались.
