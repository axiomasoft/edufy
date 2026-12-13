# Исходные возможности Edufy

[План](README.md) · [Проверки](SCENARIOS.md) · [Что проверено в KnowKit](KNOWKIT.md)

Срез Edufy `85d2a0a9611d`. Карты из `docs/ai/index.md` и `php tools/bin/ctx slice AiCore` использованы для поиска. Индекс AST помечен устаревшим, привязки сверены в исходниках. Пути ниже даны от корня Edufy. Префикс `AI/` обозначает `modules/ai/AiCore/`. Перед прототипом перепроверить сборку, выбранные настройки, доступность приложений, источник прав и фактические ответы у каждого владельца.

| Участок | Что видно в текущей версии | Что должно измениться или пройти проверку |
|---|---|---|
| Контракты сервиса | `apps/ai/service.json` и `AI/src/AiCoreServiceProvider.php`, операции `ai.runs.request`, `ai.runs.read`, `ai.runs.decide`, `ai.chat_transcript.authority`, `ai.artifacts.visibility` | Сверить объявленную операцию, маршрут, выданные права вызывающего, фактическое связывание и условия отказа. Предусмотреть проверку реального доступа к источнику |
| Учебная цель | `AI/src/Domain/Lessons/{LessonIntent,AssistanceMode}.php`. Цель содержит 1–4000 кодовых точек, режим выбирается из четырёх вариантов. Цель — данные пользователя | Режим не даёт прав, инструкция не должна меняться содержимым вложения. Прогнать четыре режима на одной теме |
| Чтение по ссылке | `AI/src/Application/Lessons/PrepareLesson.php`, `AI/src/Infrastructure/Clients/Content/HttpMaterialPassageReader.php`, `AI/src/Infrastructure/AgenTools/ContentPassageAccess.php`. У владельца — `modules/content/ContentStudio/src/Application/Knowledge/ReadKbPassage.php` | Воспроизвести разрешённое чтение с настроенным вызовом от AI и отказ при выключенной функции. Повторить сборку после отзыва. `KbPassageHostTest` проверяет границу чтения на тестовых данных. Урок целиком остаётся проверить |
| Поиск по корпусу | `AI/src/Application/Corpus/RetrieveAndInvalidateCorpus.php`, `modules/content/ContentStudio/src/Application/KnowKit/ExtractAndReviewBookFragments.php`, `modules/content/Library/src/Application/ResolveCorpusRelease.php` | Отдельный [опыт с KnowKit](KNOWKIT.md). До отбора кандидатов проверить аудиторию, затем подтвердить связь с разрешённым выпуском и версией. Учесть отказы при отсутствии портов корпуса и пакета занятия |
| Сеанс и исполнитель | `AI/src/Application/Journey/OrchestrateTextLearningJourney.php`, `AI/src/Application/Runtime/BindManagedRuntime.php` | Контракт принимает `selectionRevision`, `profileDigest`, `materialDigest`, `consentRef` и `deploymentId`. Для хода добавляются ссылки, операция и порядковый номер. Работа вне охватывающей транзакции. Проверить устаревшее поколение работника |
| Подмена в тестах | `AI/tests/Feature/Journey/FirstTextLearningJourneyTest.php` подставляет `SyntheticP09TextJourneyWitnesses` через контейнер приложения | Записанный в примере `captured` не является доказательством обращения к Commerce. На L2 заменить симуляцию целого пути реальными адаптерами и сверить независимые записи |
| Недоступные по умолчанию возможности | `AI/src/AiCoreServiceProvider.php`, метод `registerUnavailableAdapters`. В частности ManagedRuntime, TextLearningJourney, TextJourneyRecovery, TextPilotAdmission, AsyncSourceCustody, AssistantTranscriptBridge, ConfirmedActionEffect, педагогические публикации и приём передачи человеку | Для каждого шага показать конкретный адаптер. При отсутствии обязательной зависимости получить адресный отказ до вызова. Тестовые подмены разрешать явно только в стенде |
| Провайдеры | `AI/src/Infrastructure/Llm/LlmDriverManager.php` и `AI/src/Infrastructure/Voice/VoiceDriverManager.php`. Кроме fake есть выбор openai, gemini, anthropic, agenthub и голосового loqum | Доступность реального поставщика не проверена. Запрет fake в production сохранить. Для разрешённого эксперимента сделать видимыми версии и пределы вызова |
| Голос и маршрутизация | `AI/src/AiCoreServiceProvider.php` связывает `DatabaseLiveVoiceContinuity` и `ControLlmMultiDeploymentRouter`. Это уточняет более раннее описание в `docs/ai/application/integration-boundaries.md` | Проверить, какая из привязок реально выбрана через bindIf. Состояние в БД не гарантирует работающей комнаты. См. [разрывы Loqum](../EDUFY-LOQUM/CONTRACT.md) |
| Сообщение и выдача | `AI/src/Application/ChatTranscript/BridgeAssistantTranscript.php` принимает ревизию, ключ и хеш, готовит доставку вне транзакции, сверяет `deliveryFence`. `modules/community/Messenger/integrations/transcript/` подключается отдельно | Согласовать один вход Chatom, видимость при отправке и чтении, версию источника и подтверждение. [Исторический профиль](../EDUFY-AGENTOOLS/evidence/chatom-loqum.md) требует повторной квалификации |
| Резерв и расход | `AI/src/Application/Run/`, `AI/src/Infrastructure/ControLLM/`, `modules/commerce/Billing/src/Application/Reservations/` | Раздельно проверить v1 и v2, цену поставщика, доступ на раскрытие, квитанцию после потери ответа. См. [карту расчётов](../EDUFY-BILLIUM-RUST/PARITY.md) |
| Методика | `AI/src/Domain/Sessions/Guards/SocraticOutputGuard.php` распознаёт ряд признаков готовой задачи, кода или сочинения. `AI/resources/eval/tutor/` содержит три фиксированных случая | Нужны положительные и отрицательные примеры, измерение качества моделей и выдачи по частям. Успех на трёх ответах доказывает только работу этих примеров |
| Обращение за помощью | `AI/src/Application/Observations/LearningHumanHandoff.php` формирует цель, прогресс, проблему, материалы, следующий шаг. Текущий объект держит массив в памяти. `docs/ai/application/tutoring-and-safety.md` описывает отдельный процесс кризисного сигнала | Восстановление после перезапуска, подтверждение адресата и отдельная квитанция Notifications. Состояние очереди не является подтверждением доставки |
| Отзыв и очистка | `docs/ai/application/privacy-lifecycle.md`, `AI/src/Application/Run/RunDataAdmission.php` и `AI/src/Application/Compliance/CrossBorderInteractiveGate.php` | Проверить действующий допуск к обработке, отдельно голос, видео и получателя. Прекращение доступа, удаление при наличии оснований и обязательное сохранение учитываются раздельно |
| Пилот | `AI/src/Application/Journey/ManageTextPilotAdmission.php` задаёт область, группу и номер отката | Показать на вымышленных когортах запрет старого поколения и отсутствие влияния на другую школу |

## С чего начать L0

При сверке 13 декабря контрольная сумма `apps/<service>/composer.lock` отличалась от `vendor/.edufy-lock.sha256` у `ai`, `community`, `content`, `identity`, `school`, `platform` и `commerce`. Критерий сравнения задан в `tools/bin/lib/suite-preflight.php`. В локальном `vendor/composer/installed.json` у AI присутствуют оба пакета AgenTools, у Community отличается [состав Chatom](../EDUFY-AGENTOOLS/evidence/chatom-loqum.md), у Commerce отсутствуют [пакеты Billium](../EDUFY-BILLIUM-RUST/PARITY.md). Это наблюдение о локальной сборке.

Перед прогоном зафиксировать фактически загруженные версии. `AI/tests/Feature/Boundary/KbPassageHostTest.php` вызывает из AI сервис Content по HTTP. Тот обращается к Identity, School и Platform. Права и данные создаются для теста, базовая политика хоста, выбор развёртывания и подсчёт токенов подменены. Тест явно передаёт `CallContext` и подключает проверку доступа. Для L2 проверить эти привязки в самом приложении и добавить Community для переписки. Для платного L3 нужен также Commerce. Пока зависимости не подтверждены, соответствующий путь остаётся непроверенным.

## Проверки для будущей работы

Из корня Edufy, в подготовленном окружении. Эти команды подобраны по существующим именам тестов, на этапе планирования они не выполнялись. Порядок и требования к результатам описаны в `docs/development/testing/suites.md`. Живые журналы хранить под `storage/hybrid/`.

```bash
tools/bin/suite ai AiCore unit --filter='AgenToolsContextTest|SchoolOverlayConflictTest|LessonIntentTest'
tools/bin/suite content ContentStudio integration --filter='KbPassageWireTest|KbRevisionWithdrawalTest'
tools/bin/suite ai AiCore integration --filter='KbPassageHostTest'
tools/bin/suite ai AiCore integration --filter='FirstTextLearningJourneyTest|TextJourneyRecoveryTest|ManagedRuntimeBindingTest|AssistantTranscriptBridgeTest|TextPilotAdmissionTest'
tools/bin/suite community Messenger integration --filter='ChatomDriverTest|TranscriptAuthorityHostTest|ChatomPrivacyConformanceTest|AssistantTranscriptBridgeTest'
tools/bin/suite ai AiCore integration --filter='SocraticGateTest|Inv60Test|CrisisContourTest|NativePersonalDataReviewTest|BiometricConsentEventTest'
tools/bin/suite ai AiCore integration --filter='RunLeaseRuntimeTest|ControLlmPaidExecutionAndClampingTest|LiveVoiceContinuityTest|VoicePlayoutRevokeTest'
tools/bin/suite commerce Billing integration --filter='WireDurabilityTest|PackageUsageUnknownTest|ReservationWireV1CompatAndDispatchFenceTest'
```

При сравнении с поиском по корпусу добавить проверки трёх модулей. Для профиля с пакетом занятия отдельно проверить `LessonPackContextTest`.

```bash
tools/bin/suite content ContentStudio integration --filter='BookExtractionReviewJourneyTest|CorpusReleaseInvalidationJourneyTest'
tools/bin/suite content Library integration --filter='BookExtractionReviewJourneyTest|CorpusReleaseInvalidationJourneyTest'
tools/bin/suite ai AiCore integration --filter='BookExtractionReviewJourneyTest|CorpusReleaseInvalidationJourneyTest'
tools/bin/suite ai AiCore integration --filter='LessonPackContextTest'
```

Сохранить список действительно выполненных случаев, подмены, пропуски и причину любого отсутствия тестов. Затем добавить отдельный прогон через границы приложений. Два независимо прошедших теста с тестовыми двойниками не доказывают совместимость их протоколов.
