# AgenTools — требования ai/AiCore

## Статус

Актуализировано 2026-10-30: репозиторий AgenTools существует, пакет PHP — `agentools/sdk`.
Единая платформа объединяет Assistant и Actions; отдельный Botkit в целевой схеме не нужен.
Найденные SDK/Action primitives пока не доказывают готовность Assistant Runtime для Edufy.
Состав production source, совместимость и пробелы — в
[ecosystem-package-readiness.md](ecosystem-package-readiness.md); интеграция спроектирована в
[ADR-008](../ADR/ADR-008_unified_ai_platform_integration.md) и
[state/contract mapping](../design/21_AI_ECOSYSTEM_STATE_CONTRACTS.md).
Host pin отсутствует; runtime не переключён. R1–R11 ниже сохраняются как conformance-обязательства.

Исторический срез 2026-10-19: отдельного подходящего пакета Agent Tools тогда не было установлено.
Прочитан ориентир `/home/vostrikov/projects/packages/corex/packages/tools`:
команда `git -C /home/vostrikov/projects/packages/corex/packages/tools rev-parse --short=12 HEAD`
завершилась с exit 0, revision `fad315ac4b3c` — HEAD всего репозитория CoreX.
Pin Agent Tools/corex-tools в
[манифесте Edufy](../../../architecture/manifests/private-packages.json) отсутствует.

README и `composer.json` `axiomasoft/corex-tools` описывают guarded tool runtime,
schemas и contract hash; пакет требует `axiomasoft/corex-operations`, а handlers
и request context используют `CoreX\Invocation`. Эту зависимость в Edufy не
переносим; ориентир не является готовым совместимым адаптером и не подключается.

## Предмет

Нужна единая embedded Assistant/Actions платформа внутри границы AiCore. Edufy сохраняет решение
о допустимости вызова, подтверждение человеком, доменные полномочия, биллинг и
владение доменным результатом задачи. Механизм нового confirmation journal принадлежит Actions;
host получает решение человека, owner повторно проверяет доступ. Старые решения задач сохраняются
по карте миграции, без второго запроса confirmation для одного Action. Описание инструмента и вывод модели не создают
полномочий. Инструмент вызывает владельца домена, а не пишет его таблицы.

## Порт в Edufy

| Роль | FQCN или операция | Состояние |
| --- | --- | --- |
| Внутренний runtime | `AiCore\Application\Ports\AgentToolRuntime` | Планируемый порт; код не создаётся |
| Адаптер | `AiCore\Infrastructure\AgentTools\PackageAgentToolRuntime` | Будущий адаптер |
| Публичный runner | `AiCore\Contracts\AgentRunner` | Сохраняется |
| Подтверждение | `ai.runs.decide` | Сохраняется |

## Что сохраняется в Edufy до переключения

Текущий исполнитель — AiCore: consent/purpose, entitlement/reservation,
состояние задачи, proposals, подтверждение человеком, повторная авторизация
владельцем и metering. Crisis fallback работает без генеративного AI.
При unknown провайдера резерв кредита не освобождается до выяснения исхода.
В рамках требований этот код и API подтверждения не меняются.

## Требования к пакету

- **R1.** Схемы инструментов версионированы и имеют hash; runtime отклоняет
  вызов с несовместимой версией/hash до выполнения эффекта.
- **R2.** Для каждого агента применяется allowlist: неизвестный или
  неразрешённый инструмент не запускается даже при валидной схеме.
- **R3.** Лимиты времени, объёма вывода и сети заданы до запуска и соблюдаются;
  превышение останавливает исполнение с явным статусом, без обхода ограничений.
- **R4.** Полномочия повторно проверяются владельцем на момент вызова;
  устаревшее разрешение или отозванный grant блокируют эффект.
- **R5.** Вызов имеет durable `operation_id` с привязкой входа, cancel/status;
  рестарт не теряет состояние и не исполняет подтверждённый эффект повторно.
- **R6.** Unknown outcome отличим от отказа и доступен для reconcile по
  `operation_id`; unknown провайдера не отпускает резерв кредита и не вызывает
  автоматический повтор эффекта. Внешний вызов выполняется вне SQL-lock и
  DB-транзакции.
- **R7.** Подтверждение связано с точным входом инструмента; изменение входа
  после `ai.runs.decide` требует нового подтверждения до эффекта.
- **R8.** Персональные данные редактируются в логах и трассах, включая ошибки
  и повторы; тестовые секреты/ПД отсутствуют в перехваченном выводе.
- **R9.** Prompt injection в запросе или выводе инструмента не расширяет
  allowlist, scope, consent, лимиты или полномочия.
- **R10.** Инструмент не пишет таблицы владельцев: доменный факт записывает
  соответствующий владелец через свой контракт с проверкой текущих полномочий.
- **R11.** Лимит стоимости и residency передаются извне и проверяются до
  отправки провайдеру; превышение бюджета или несовместимый регион блокируют
  вызов, инструмент не может повысить лимит самостоятельно.

## Conformance

Трассировка R1–R11 к новой архитектуре:

| Исходные требования | Ответственный шов новой программы |
|---|---|
| R1/R2: schemas/allowlist | AgenTools tool catalog + host-approved capabilities, AG-1/AG-3 |
| R3/R11: limits/cost/residency | Runtime limits + host admission/context policy и Commerce; N1.3/N1.5 |
| R4/R7: reauth/exact input | Actions approval и domain owner write; отдельное host принятие proposal не зеркалируется, N3 |
| R5/R6: durable operation/unknown | Actions IDs/recovery + AiCore RuntimeBinding/lease/settlement dispatch, N1.3/N1.5 |
| R8/R9: ПД/injection | Host + package logging/context boundaries, N2.3 negative scenarios |
| R10: owner-only effects | Owner API и его current authorization/idempotency; N3.2 |

Будущий одинаковый набор запускается против текущего исполнения AiCore и
адаптера пакета; сравниваются решения допуска, подтверждения, durable state,
число доменных эффектов, metering и сохранность резервов. Переключение — после
совпадения свойств. Здесь набор описан, а не реализован или выполнен.

| Требования | Сценарий и ожидаемый результат |
| --- | --- |
| R1, R2 | Неверная schema version/hash и инструмент вне allowlist отклоняются до запуска |
| R3, R11 | Превышение времени/вывода, запрещённая сеть, бюджет или residency блокируют вызов согласно переданным ограничениям |
| R4, R7 | Revoke между proposal и выполнением блокирует эффект; изменение подтверждённого входа требует нового решения |
| R5, R6 | Рестарт, cancel, status и потеря ответа сохраняют operation id; reconcile находит исход без второго эффекта и преждевременного release; remote-вызов выполняется вне транзакции/lock |
| R8, R9 | ПД отсутствуют в логах/трассах успеха и ошибок; adversarial prompt/output не расширяет полномочия или ограничения |
| R10 | Запись доменного факта проходит только через владельца; прямой доступ инструмента к его таблицам запрещён |
| Сохраняемые свойства | Consent/purpose и entitlement проверяются до вызова, metering согласован с исходом, crisis fallback работает при полностью отключённом генеративном AI |

## Контрактные результаты до реализации адаптера

- Организационный выбор сделан: AgenTools, без CoreX Operations и отдельного Botkit;
  Edufy владеет host adapter, AgenTools — общими механизмами.
- Нужны versioned production entry/SPI для AssistantSession/Turn/Run/Invocation и Actions,
  один model loop, durable continuation, usage и delivery refs.
- State/cancel/status/reconcile mapping должен сохранять старые unresolved операции,
  PHP/Dart/native fixtures, один writer и текущий money/disclosure контракт.
- Квалификация требует совместимого Composer graph и no-dev consumer на выбранном revision.
  Точное имя класса из проекта порта выше не является обещанием upstream API.
- До выполнения этих условий текущее исполнение и удержание unknown остаются в Edufy.
