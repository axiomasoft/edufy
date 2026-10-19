Да. Ниже — готовый Markdown-документ с целевой архитектурой Edufy: логические границы всех 21 модулей, начальная схема deployable-сервисов, правила взаимодействия, владения данными, контракты, процессы, инфраструктура и миграционный план. Его можно сохранить как `docs/03_Dev/design/20_TARGET_ARCHITECTURE.md`.

***

# Edufy Target Architecture

**Статус:** Proposed  
**Архитектурная база:** [`6bf7aa7`](https://github.com/axiomasoft/edufy/commit/6bf7aa7fe788483ba3af0b721d34261904819993)  
**Предлагаемый файл:** `docs/03_Dev/design/20_TARGET_ARCHITECTURE.md`

## Краткое решение

Edufy следует строить как **модульную гибридную сервисную платформу**:

- Каждый bounded context реализуется отдельным кодовым модулем.
- Несколько тесно связанных модулей могут развёртываться одним service cell.
- Модуль не становится отдельным микросервисом автоматически.
- Каждый service cell имеет собственные данные, контракты, process roles, наблюдаемость и эксплуатационного владельца.
- Внешние клиенты работают через gateway и специализированные BFF.
- Синхронные обращения используются только для немедленных авторитетных решений.
- Распространение фактов, аналитика, уведомления и интеграции работают асинхронно.
- Границы описываются машинными манифестами и проверяются CI.
- Изменение физической топологии не должно требовать переписывания доменной модели.

Главная архитектурная единица здесь — **не микросервис, а устойчивый bounded context**. Физическая граница развёртывания выбирается отдельно: один bounded context может оставаться модулем внутри service cell, а затем выделиться в самостоятельный сервис без изменения публичной модели.

Такой подход соответствует DDD: bounded context задаёт предел модели, агрегат — предел транзакционной согласованности, а удалённый сервис не должен быть меньше агрегата или охватывать несколько несвязанных контекстов. Излишнее дробление следует прекращать, когда количество удалённых взаимодействий начинает расти быстрее автономности компонентов. [learn.microsoft](https://learn.microsoft.com/en-us/azure/architecture/microservices/model/tactical-ddd)

***

## Архитектурные уровни

В системе должны быть явно разделены шесть понятий.

| Понятие | Значение |
|---|---|
| Domain | Крупная предметная область: Education, Commerce, Community |
| Bounded context | Область, внутри которой действует одна модель и терминология |
| Module | Кодовая реализация bounded context |
| Application | Laravel composition root |
| Service cell | Один или несколько модулей, собираемых и развёртываемых вместе |
| Process role | Конкретный runtime-процесс: HTTP, worker, scheduler, realtime, migrate |

Например:

- `Journal` — bounded context и модуль.
- `school-core` — service cell.
- `apps/school-core` — Laravel application.
- `school-core-http` и `school-core-worker` — process roles.
- `journal.mark.published.v1` — integration event.
- `POST /internal/v1/marks` — публичная операция владельца.

Нельзя использовать `module`, `service`, `application` и `process` как взаимозаменяемые слова.

***

# Финальная карта

## Логические контексты

В репозитории присутствуют 21 доменный модуль. Предлагаемое логическое деление сохраняет их, но меняет физическую группировку.

| Domain | Bounded context | Модуль |
|---|---|---|
| Platform | Platform Control | Platform |
| Identity | Identity and Access | Identity |
| Storage | File Custody | Files |
| Communication | Notification Delivery | Notifications |
| Trust | Trust and Safety | Moderation |
| School | School Organization | SchoolOrg |
| School | Student Contingent | Contingent |
| School | Timetable | Timetable |
| School | Academic Journal | Journal |
| School | School Insights | Analytics |
| School | Extracurricular Activities | Clubs |
| Community | Social Network | Social |
| Community | Messaging | Messenger |
| AI | AI Execution | AiCore |
| Commerce | Billing and Ledger | Billing |
| Commerce | Marketplace | Marketplace |
| Government | Government Oversight | Government |
| Content | Learning Library | Library |
| Content | Content Production | ContentStudio |
| Learning | Tutoring | Tutoring |
| Public | Public Showcase | Showcase |

Bounded context является стабильной логической границей. Service cell является изменяемой эксплуатационной границей.

## Начальные service cells

Для текущего этапа рекомендуется 12 owner-сервисов и отдельный edge-слой.

| Service cell | Модули | Причина группировки |
|---|---|---|
| `platform-control` | Platform | Техническое управление платформой |
| `identity` | Identity | Отдельная security boundary |
| `school-core` | SchoolOrg, Contingent, Timetable, Journal, Analytics, Clubs | Высокая предметная связанность и частые пользовательские сценарии |
| `community` | Social, Messenger | Общая пользовательская и realtime-модель |
| `trust-safety` | Moderation | Отдельные полномочия, санкции и кризисные процессы |
| `notifications` | Notifications | Независимые провайдеры и профиль нагрузки |
| `files` | Files | Объектное хранилище, scanning и retention |
| `content-learning` | Library, ContentStudio, Tutoring | Tutoring пока не реализован как самостоятельный продукт |
| `ai` | AiCore | Особые стоимость, масштабирование и провайдеры |
| `commerce` | Billing, Marketplace | Общая коммерческая команда и процессы |
| `government` | Government | Отдельный security/compliance-контур |
| `public-showcase` | Showcase | Публичные данные и отдельный blast radius |

Помимо них создаётся edge-слой:

- `edge-public`.
- `edge-student`.
- `edge-parent`.
- `edge-staff`.
- `edge-government`.
- При необходимости `edge-mobile`.

Это не владельцы доменных данных. Они выполняют аутентификацию, клиентскую агрегацию, rate limiting и адаптацию ответа.

## Возможные выделения

Следующие компоненты должны быть готовы к физическому выделению, но не должны выделяться заранее:

| Кандидат | Условие выделения |
|---|---|
| Analytics из `school-core` | Аналитические запросы или rebuild проекций мешают transactional workload |
| Messenger из `community` | Realtime-соединения и message throughput требуют отдельного масштабирования |
| Tutoring из `content-learning` | Появился работающий B2C-продукт, отдельная команда и коммерческий lifecycle |
| Marketplace из `commerce` | Появились продавцы, payouts, disputes и отдельный темп релизов |
| Clubs из `school-core` | Клубы становятся межорганизационным продуктом, а не функцией школы |
| Library из `content-learning` | Ingestion, embeddings и поиск требуют отдельного storage/compute |
| Audit из `platform-control` | Объём аудита требует отдельного append-only pipeline |

Физическое выделение выполняется по измеряемой причине, а не ради «чистоты микросервисов».

***

# Edge и клиенты

## Внешняя граница

Мобильные и веб-клиенты не должны напрямую обращаться к доменным сервисам.

```text
Web / Mobile / Partner
        |
        v
API Gateway / WAF
        |
        +--> Public BFF
        +--> Student BFF
        +--> Parent BFF
        +--> Staff BFF
        +--> Government BFF
                    |
                    v
              Owner services
```

Gateway отвечает только за:

- TLS termination.
- WAF.
- Routing.
- Rate limiting.
- Request size limits.
- Проверку формата access token.
- Correlation ID.
- Базовые IP/device policies.

BFF отвечает за:

- Клиентскую агрегацию.
- Представление данных.
- Pagination.
- Locale и timezone.
- Сокрытие внутренней топологии.
- Параллельные обращения к owner-сервисам.
- Клиентские feature flags.
- Преобразование доменных ошибок в стабильные API errors.

BFF не имеет права:

- Владеть бизнес-таблицами.
- Принимать доменные решения.
- Создавать собственную копию authorization rules.
- Записывать данные напрямую в чужую БД.
- Выполнять распределённую транзакцию.
- Становиться универсальным «backend god service».

## Mobile API

Для мобильных приложений рекомендуется versioned REST API. GraphQL допустим внутри BFF, но не должен превращаться в общую шину между доменными сервисами.

Пример:

```text
/api/mobile/v1/home
/api/mobile/v1/schedule
/api/mobile/v1/journal
/api/mobile/v1/messages
/api/mobile/v1/notifications
```

`/home` может агрегировать несколько read models, но создание отметки, отправка сообщения или оплата маршрутизируются к соответствующему владельцу.

***

# Platform Control

## Назначение

`Platform` должен перестать восприниматься как универсальный бизнес-сервис. Его задача — обеспечить технический control plane:

- Tenant directory.
- Home region каждого tenant.
- Feature policy.
- Versioned settings.
- Lifecycle policy definitions.
- Архитектурный service directory.
- Общие audit transport primitives.
- Maintenance state.
- Service acknowledgements.
- Platform-wide operational policy.

Текущий Platform уже содержит tenancy, settings, lifecycle, audit и transport concerns. Его необходимо сохранить, но запретить накопление бизнес-семантики.

## Владеет

- `tenant`.
- `tenant_region_assignment`.
- `tenant_state`.
- `settings_definition`.
- `settings_snapshot`.
- `feature_policy`.
- `lifecycle_policy_definition`.
- `service_registration`.
- `maintenance_window`.
- Техническими audit envelopes до передачи в audit storage.

## Не владеет

- School membership.
- Ролями учителя или директора.
- Отметками.
- Подписками.
- Правами министерства.
- Модерационными санкциями.
- AI entitlement.
- File visibility бизнес-объекта.

## Взаимодействие

Настройки не должны запрашиваться синхронно при каждом пользовательском запросе. Текущий `school` потребляет набор мелких `platform.settings_port.*` операций, что создаёт потенциальную runtime-зависимость от Platform ([`apps/school/service.json`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/apps/school/service.json)).

Целевая модель:

1. Platform публикует `platform.settings.snapshot_changed.v1`.
2. Consumer сохраняет локальный versioned snapshot.
3. Бизнес-операция использует локальную подтверждённую версию.
4. Для особенно чувствительной операции версия настройки записывается в outcome.
5. Синхронный запрос используется только при отсутствии обязательного snapshot.
6. Недоступный Platform не останавливает весь портал.

## Пакеты chassis

Из Platform должны быть физически отделены переиспользуемые пакеты:

```text
packages/
  kernel/
  tenancy/
  authorization/
  contracts/
  events/
  observability/
  idempotency/
  outbox/
  testing/
  laravel-chassis/
```

Эти пакеты не имеют права содержать:

- Eloquent models предметной области.
- Бизнес-роли.
- Таблицы конкретного сервиса.
- Доменные события конкретного продукта.
- Обращения к owner APIs.

***

# Identity

## Назначение

Identity является владельцем идентичности, аутентификации и глобальных отношений между людьми.

## Владеет

- Account.
- Credential.
- Session.
- MFA.
- Device trust.
- Account status.
- Canonical account and merge history.
- Parent/guardian relationship.
- Global platform grant.
- Consent.
- Delegation.
- Authentication audit.
- Principal exchange.

## Не владеет

- School membership.
- Staff position.
- Class enrollment.
- Ministry appointment.
- Club membership.
- Tutor profile.
- Marketplace seller status.

Школьная принадлежность — факт School Core. Identity может предоставлять совместимый facade во время миграции, но он должен явно считаться deprecated projection, а не authoritative owner.

Сейчас `school` одновременно предоставляет school membership operations и потребляет аналогичные `identity.school_membership_reader.*` операции. Такое двоевластие следует устранить ([`apps/school/service.json`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/apps/school/service.json)).

## Публичные операции

Пример coarse-grained API:

```text
identity.principal.authenticate
identity.principal.refresh
identity.principal.resolve
identity.principal.exchange
identity.account.status
identity.account.merge
identity.guardianship.read
identity.consent.read
identity.consent.grant
identity.consent.revoke
identity.global_grants.evaluate
```

Не следует публиковать отдельную удалённую операцию для каждого внутреннего reader-интерфейса.

## События

```text
identity.account.created.v1
identity.account.suspended.v1
identity.account.restored.v1
identity.account.merged.v1
identity.guardianship.changed.v1
identity.consent.granted.v1
identity.consent.revoked.v1
identity.session.revoked.v1
```

События не должны содержать секреты, session token, credential или избыточные персональные данные.

***

# School Core

## Общая граница

`school-core` — основной transactional service cell системы. В начальной версии он включает:

- SchoolOrg.
- Contingent.
- Timetable.
- Journal.
- Analytics.
- Clubs.

Co-location этих модулей не означает объединение таблиц и моделей. Между ними сохраняются модульные границы, отдельные namespaces, migrations и contracts.

Текущий school application предоставляет и потребляет десятки низкоуровневых HTTP-операций. Это признак того, что внутренние PHP-порты были слишком буквально преобразованы в удалённые API ([`apps/school/service.json`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/apps/school/service.json)). В целевой архитектуре внутренние порты остаются детальными, а remote API становится coarse-grained.

## SchoolOrg

### Назначение

Владелец организационной структуры школы.

### Владеет

- School.
- Campus.
- Academic year.
- Term.
- Grade level.
- School class.
- Room.
- Staff position definition.
- Organizational unit.
- School status.
- School policy binding.
- School-to-ministry denormalized reference.

### Не владеет

- Student enrollment.
- Mark.
- Lesson occurrence.
- Timetable allocation.
- Account.
- Ministry jurisdiction history.

### Агрегаты

```text
School
AcademicYear
SchoolClass
Campus
Room
StaffPosition
```

### Операции

```text
school.organization.create
school.organization.update
school.academic_year.open
school.academic_year.close
school.class.create
school.class.archive
school.rooms.validate
school.staff_position.configure
```

### События

```text
school.organization.created.v1
school.organization.status_changed.v1
school.academic_year.opened.v1
school.academic_year.closed.v1
school.class.created.v1
school.class.archived.v1
school.room.changed.v1
```

## Contingent

### Назначение

Владелец жизненного цикла учащегося и сотрудника внутри школы.

### Владеет

- School enrollment episode.
- Class enrollment.
- Education form.
- Leave episode.
- Transfer.
- Promotion.
- Student school status.
- Staff membership.
- Staff verification.
- Enrollment application decision.

### Не владеет

- Account identity.
- Parent relationship.
- School class definition.
- Marks.
- Ministry staff.
- Club membership.

### Агрегаты

```text
StudentEnrollment
ClassEnrollment
LeaveEpisode
TransferCase
PromotionCase
StaffMembership
StaffVerification
```

### Инварианты

- У одного человека не может быть пересекающихся несовместимых enrollment episodes.
- Class enrollment должен попадать внутрь school enrollment.
- Transfer закрывает старый enrollment и создаёт контролируемый переход.
- Promotion не переписывает историю предыдущего года.
- Staff authority действует только внутри активного verified membership.

### События

Текущие события Contingent в целом корректны и должны сохраниться с явной версией:

```text
contingent.enrollment.opened.v1
contingent.enrollment.activated.v1
contingent.enrollment.closed.v1
contingent.class_enrollment.opened.v1
contingent.class_enrollment.closed.v1
contingent.education_form.changed.v1
contingent.leave.granted.v1
contingent.leave.returned.v1
contingent.transfer.completed.v1
contingent.promotion.applied.v1
contingent.staff_verification.resolved.v1
```

## Timetable

### Назначение

Владелец планового расписания и ресурсных конфликтов.

### Владеет

- Timetable plan.
- Timetable version.
- Scheduled lesson slot.
- Room allocation.
- Teacher allocation.
- Audience/class allocation.
- Substitution plan.
- Schedule exception.
- Publication state.

### Не владеет

- Фактом проведения урока.
- Оценками и посещаемостью.
- Staff membership.
- Классом или комнатой как организационными сущностями.

### Агрегаты

```text
TimetablePlan
ScheduledLesson
Substitution
ScheduleException
```

### Инварианты

- В одной опубликованной версии нет конфликтов помещения.
- Учитель не назначается на пересекающиеся занятия.
- Класс не участвует в несовместимых слотах.
- Изменение опубликованного расписания создаёт новую версию или amendment.
- Timetable не изменяет Journal задним числом.

### События

```text
timetable.version.published.v1
timetable.lesson.scheduled.v1
timetable.lesson.rescheduled.v1
timetable.lesson.cancelled.v1
timetable.substitution.assigned.v1
```

Journal создаёт фактический lesson occurrence на основе опубликованного расписания, но не использует Timetable как удалённый repository во время каждого действия учителя.

## Journal

### Назначение

Владелец академического факта.

### Владеет

- Lesson occurrence.
- Attendance.
- Mark.
- Mark correction history.
- Behavior record.
- Homework assignment.
- Homework submission reference.
- Academic dispute.
- Teacher report.
- Parent-visible academic projection.

### Не владеет

- Расписанием.
- School enrollment.
- AI task.
- File bytes.
- Notification delivery.
- Moderation case.

### Агрегаты

```text
LessonOccurrence
StudentAssessment
AttendanceRegister
HomeworkAssignment
AcademicDispute
BehaviorRecord
```

Mark должен изменяться только через Journal. AI может создать предложение, но не отметку. Эта граница уже отражена в [`AiCore/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/ai/AiCore/CONTEXT.md): AiCore не должен писать product-domain truth.

### События

```text
journal.lesson.started.v1
journal.lesson.completed.v1
journal.lesson.amended.v1
journal.mark.recorded.v1
journal.mark.published.v1
journal.mark.corrected.v1
journal.attendance.recorded.v1
journal.behavior.recorded.v1
journal.homework.issued.v1
journal.homework.submitted.v1
journal.dispute.opened.v1
journal.dispute.resolved.v1
```

## Analytics

### Назначение

Analytics является владельцем производных read models, но не бизнес-фактов.

### Владеет

- Агрегированными школьными показателями.
- Risk indicators.
- Attendance trends.
- Academic progress projections.
- Government-safe aggregates.
- Projection checkpoints.
- Rebuild state.
- Provenance каждого показателя.

### Не владеет

- Оценками.
- Enrollment.
- Санкциями.
- Government visibility.
- AI knowledge map.
- Источниками данных.

### Правила

- Analytics не изменяет owner tables.
- Проекции создаются из integration events.
- Каждая проекция имеет `source_event_id`, `source_version`, `computed_at`.
- Любая проекция должна быть rebuildable.
- Аналитический ответ обозначает freshness.
- Government получает данные из privacy-filtered projection, а не из School tables.

Analytics можно оставить отдельной module/schema внутри `school-core`, но worker и connection pool должны быть отдельными. При значительной нагрузке модуль выделяется в `insights` без изменения контрактов.

## Clubs

### Назначение

Владелец школьной внеучебной активности.

Текущий модуль правильно отделяет club membership от class enrollment, требует verified leader и проверяет расписание ([`Clubs/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/academy/Clubs/CONTEXT.md)).

### Владеет

- Club.
- Club lifecycle.
- Club membership.
- Leader appointment.
- Vetting decision.
- Club schedule.
- Club session.
- Club attendance.

### Не владеет

- Staff verification.
- Class enrollment.
- Social post.
- File object.
- Academic attendance.

### Взаимодействия

- SchoolOrg/Contingent — локальные typed ports внутри `school-core`.
- Timetable — проверка конфликтов через локальный модульный порт.
- Social — событие `clubs.activity.promoted.v1`.
- Files — attachment capability.
- Notifications — notification intent.

Clubs следует оставить в `school-core`: его инварианты слишком тесно связаны со школьной структурой, сотрудниками и расписанием.

***

# Community

## Social

### Владеет

- Post.
- Comment.
- Reaction.
- Feed item.
- Audience binding.
- Community membership.
- Promotion request.
- Social publication state.

### Не владеет

- Public school page.
- Moderation case.
- Attachment bytes.
- Notification delivery.
- School membership.

### Publication flow

```text
Draft created locally
        |
        v
Moderation prescreen
        |
  +-----+------+
  |            |
allow        hold/reject
  |            |
publish      moderation case
  |
emit social.post.published
```

Недоступность Moderation не должна мешать сохранению draft. Она должна блокировать публикацию или переводить материал в `held`.

### События

```text
social.post.published.v1
social.post.updated.v1
social.post.withdrawn.v1
social.comment.published.v1
social.content.reported.v1
social.item.promoted.v1
```

`Showcase` принимает только `social.item.promoted.v1`, а не читает Social database.

## Messenger

### Владеет

- Conversation.
- Conversation membership.
- Message.
- Message edit history.
- Delivery status.
- Read cursor.
- Message attachment reference.
- Abuse report reference.

### Не владеет

- File bytes.
- School membership.
- Notification provider delivery.
- Moderation sanction.
- Account.

### Горячий путь

Отправка сообщения не должна синхронно вызывать пять сервисов.

Перед открытием conversation:

1. Проверить участников и business scope.
2. Сохранить membership snapshot.
3. При каждом сообщении проверять локальное активное membership.
4. Отправить prescreen только для поверхностей, где это обязательно.
5. Записать message и outbox в одной транзакции.
6. Доставку по WebSocket и push выполнять после commit.

Messenger является одним из первых кандидатов на выделение из `community`, если realtime-нагрузка начнёт влиять на Social.

***

# Trust and Safety

## Moderation

Модуль уже определяет held content, mandatory prescreen, reports, sanctions, appeals и crisis flow ([`Moderation/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/moderation/Moderation/CONTEXT.md)).

## Владеет

- Moderation report.
- Moderation case.
- Evidence reference.
- Prescreen request.
- Prescreen result.
- Human review.
- Sanction.
- Appeal.
- Crisis signal.
- Safety policy version.

## Не владеет

- Исходным контентом.
- Account status.
- School employment.
- Финансовой блокировкой.
- File object.
- Message visibility.

## Правило санкций

Moderation принимает решение, но фактическое применение происходит владельцем затронутой capability.

Пример:

```text
moderation.sanction.activated.v1
    |
    +--> Social disables publication
    +--> Messenger disables sending
    +--> School disables teaching action
    +--> Identity applies platform-wide suspension only if sanction scope=platform
```

Нельзя позволять Moderation напрямую обновлять таблицы Social, School или Identity.

## Prescreen

Prescreen — синхронный publication gate для защищённых поверхностей:

- Social publication.
- Public showcase publication.
- Generated learning content.
- Определённые сообщения.
- Government documentary flow.
- AI-generated user-visible output.

Стратегия недоступности:

| Surface | Поведение |
|---|---|
| Draft | Сохранить draft |
| Public post | `held` |
| Private low-risk content | Политика сервиса |
| Crisis report | Принять human signal без AI |
| Government verification | Fail closed |
| AI generation | Не публиковать результат |

## Crisis

Кризисный сигнал должен иметь отдельный короткий путь:

```text
Source service
   |
   +--> local durable crisis fact
   +--> outbox
          |
          v
   Trust & Safety
          |
          +--> Notifications
          +--> School stakeholders
          +--> human queue
```

Генеративный AI не должен быть обязательной частью этого пути. Такое правило уже присутствует в AiCore и Moderation.

***

# Notifications

## Назначение

Notifications отвечает за гарантированную попытку доставки, а не за бизнес-решение «кому и почему отправить».

## Владеет

- Notification intent.
- Recipient channel.
- Template version.
- Provider attempt.
- Delivery receipt.
- User inbox.
- Suppression.
- Quiet hours.
- Retry state.
- Provider health.
- Delivery audit.

## Не владеет

- Business event.
- Parent relationship.
- School membership.
- Crisis decision.
- Billing entitlement.
- Социальный контент.

## Intent contract

```json
{
  "intentId": "uuid",
  "category": "journal.mark_published",
  "producer": "school-core",
  "recipientSubjects": ["uuid"],
  "template": "journal.mark_published.v2",
  "parameters": {
    "studentDisplayName": "..."
  },
  "priority": "normal",
  "deduplicationKey": "...",
  "expiresAt": "...",
  "correlationId": "..."
}
```

Секретные и особо чувствительные значения не должны попадать в push payload. Push сообщает о наличии обновления, а данные загружаются после авторизации.

Регистрация notification category должна происходить на build/deploy этапе из каталога. Текущие runtime-операции `notifications.category_registry.register` не должны вызываться из пользовательского запроса.

***

# File Custody

## Назначение

Files владеет физической и криптографической сохранностью файла. Текущий модуль уже отделяет attachment visibility, publication, hold, archive и retention ([`Files/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/files/Files/CONTEXT.md)).

## Владеет

- Upload intent.
- Object key.
- File version.
- Content hash.
- MIME type.
- Scan result.
- Quarantine.
- Storage class.
- Retention.
- Legal/investigation hold.
- Download grant receipt.
- Physical deletion state.

## Не владеет

- Связью «это домашнее задание».
- Связью «это доказательство модерации».
- Связью «это фотография поста».
- Разрешением редактировать Journal/Message/Post.
- Бизнес-жизненным циклом владельца.

## Разделение attachment

Каждый доменный сервис владеет своей ссылкой:

```text
Journal:
  homework_attachment(file_id, homework_id, purpose)

Files:
  file(file_id, hash, storage_key, state)
```

Files не должен знать все типы доменных объектов.

## Capability ticket

Для устранения сложных callback-цепочек owner-сервис выдаёт короткоживущий подписанный capability ticket:

```json
{
  "issuer": "school-core",
  "subject": "account-uuid",
  "tenant": "school-uuid",
  "action": "file.upload",
  "objectType": "journal.homework",
  "objectId": "homework-uuid",
  "constraints": {
    "maxBytes": 10485760,
    "mimeTypes": ["application/pdf", "image/jpeg"]
  },
  "expiresAt": "...",
  "nonce": "uuid"
}
```

Files проверяет:

- Подпись владельца.
- Expiry.
- Nonce.
- Actor binding.
- Tenant.
- Ограничения.
- Replay.

После загрузки Files публикует:

```text
files.object.accepted.v1
files.object.scanned.v1
files.object.quarantined.v1
files.object.deleted.v1
```

Owner связывает `file_id` со своим объектом только после acceptable scan state.

## Download

Для приватного файла возможны две модели:

- Короткоживущий download capability от owner.
- Авторизационный callback к owner для особо чувствительного объекта.

Первый вариант используется по умолчанию. Второй — для Government, moderation evidence и материалов с немедленной revocation semantics.

***

# Content and Learning

## Library

Library отвечает за источники и цитируемые сегменты. Сейчас публичные порты практически отсутствуют, а suite помечен как `NO TESTS`, поэтому выделять Library в отдельный сервис преждевременно ([`Library/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/content/Library/CONTEXT.md)).

### Владеет

- Learning source.
- Edition.
- Provenance.
- Digitization job.
- Segment.
- Citation.
- Embedding reference.
- Ingestion status.
- Rights metadata.

### Не владеет

- File bytes.
- AI knowledge map.
- Generated course.
- Publication entitlement.
- Student progress.

### События

```text
library.source.ingested.v1
library.source.versioned.v1
library.segments.ready.v1
library.source.withdrawn.v1
```

## ContentStudio

ContentStudio отвечает за authoring, production и publication manifests. Его существующие инварианты — legal, age, moderation и entitlement gates — следует сохранить ([`ContentStudio/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/content/ContentStudio/CONTEXT.md)).

### Владеет

- Knowledge entry.
- Content project.
- Draft.
- Content version.
- Production manifest.
- Provider selection.
- Legal review.
- Publication state.
- Source references.
- Generated asset binding.

### Не владеет

- Library source.
- AI execution.
- Payment ledger.
- File bytes.
- Moderation case.

### AI flow

```text
ContentStudio creates production request
        |
        v
AiCore executes provider task
        |
        v
AiCore returns proposal
        |
        v
ContentStudio validates:
  source provenance
  rights
  age
  moderation
  entitlement
        |
        v
ContentStudio publishes
```

AiCore не публикует ContentStudio material самостоятельно.

## Tutoring

Tutoring сейчас имеет статус `structure_ready`, но product behavior остаётся `skeleton_not_implemented` ([`Tutoring/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/learning/Tutoring/CONTEXT.md)). Поэтому его следует оставить внутри `content-learning`, но с отдельной schema/module boundary.

### Будущая собственность

- Tutor profile.
- Tutor verification reference.
- Course.
- Course offering.
- Tutoring session.
- Booking.
- Learning contract.
- Attendance confirmation.
- Cancellation policy.
- Session outcome.

### Не владеет

- Payment ledger.
- Marketplace order.
- AI session.
- Knowledge map.
- School lesson.
- Library source.

### Отделение от школы

`TutoringSession` и `JournalLesson` — разные сущности:

- Journal lesson существует внутри школьной программы.
- Tutoring session является коммерческой образовательной услугой.
- School enrollment не требуется для B2C tutoring.
- Tutoring может ссылаться на subject/topic, но не на школьный lesson aggregate.

***

# AI Execution

## Назначение

AiCore — сервис выполнения AI-задач, а не универсальный владелец интеллектуальных функций.

## Владеет

- Agent definition.
- Agent task.
- Provider execution.
- Proposal.
- Confirmation state.
- Usage metering.
- AI session.
- Knowledge map.
- Voice session.
- AI crisis detection.
- Provider manifest.
- Prompt/template version.
- Evaluation result.

## Не владеет

- Mark.
- Journal report.
- Published content.
- Payment ledger.
- Moderation sanction.
- User consent.
- School membership.

## Основное правило

AI производит:

- Proposal.
- Recommendation.
- Classification.
- Draft.
- Derived personal learning state.

AI не производит authoritative domain truth.

Пример отметки:

```text
Journal requests AI assessment
        |
        v
AiCore reserves entitlement in Commerce
        |
        v
AiCore executes provider
        |
        v
AiCore stores proposal
        |
        v
Teacher confirms proposal
        |
        v
Journal reauthorizes teacher
        |
        v
Journal writes mark
```

Подтверждение AI task не должно автоматически писать отметку. Такое разделение уже заявлено в текущем AiCore.

## Provider isolation

Provider adapters должны находиться внутри AiCore:

```text
AiCore
  Application
  Domain
  ProviderPorts
  Providers/
    OpenAI
    Anthropic
    Local
    Voice
```

Другие сервисы не знают:

- Provider name.
- API key.
- Prompt format.
- Model-specific response.
- Retry semantics провайдера.

Они знают только AI operation и typed result.

## Cost control

Каждая AI-операция должна иметь:

- Operation ID.
- Actor.
- Subject.
- Purpose.
- Tenant.
- Estimated cost.
- Maximum cost.
- Entitlement decision.
- Provider policy.
- Data residency requirement.
- Consent requirement.
- Confirmation requirement.
- Retention class.

Длительная AI-операция всегда асинхронна:

```text
POST /ai-runs -> 202 Accepted + runId
GET /ai-runs/{runId}
event ai.run.completed.v1
```

***

# Commerce

## Billing

### Владеет

- Credit account.
- Monetary ledger.
- Reservation.
- Capture.
- Release.
- Refund.
- Subscription.
- Entitlement.
- Invoice.
- Payment attempt.
- Reconciliation state.

### Не владеет

- AI task.
- Course.
- Marketplace listing.
- Tutoring session.
- School membership.

### Денежные правила

- Ledger append-only.
- Любая корректировка — новая запись.
- Reservation/capture/release идемпотентны.
- Idempotency key обязателен.
- Money operation никогда не определяется по локальному fallback другого сервиса.
- Недоступность Commerce означает отсутствие разрешения на billable effect.
- Неизвестный результат не трактуется как отказ или успех.

## Marketplace

### Владеет

- Listing.
- Offer.
- Seller profile reference.
- Order.
- Order lifecycle.
- Fulfilment.
- Commission rule.
- Payout instruction.
- Review.
- Dispute.

### Не владеет

- Credit ledger.
- Course content.
- Tutor verification.
- File.
- Account.

### Commerce cell

Billing и Marketplace можно сначала развёртывать вместе, но:

- Они имеют разные schemas.
- Marketplace обращается к Billing только через contract.
- Marketplace не пишет ledger tables.
- Общая транзакция между order и ledger запрещена.
- Order/payment process реализуется saga.
- Модули должны быть физически разделимы позднее.

***

# Government

## Назначение

Government владеет государственной юрисдикцией и privacy-filtered oversight.

Текущий модуль уже проводит важное различие: ministry view — фильтрованный агрегат, а не прямой доступ к school/person tables ([`Government/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/government/Government/CONTEXT.md)).

## Владеет

- Country/region/ministry hierarchy.
- Ministry staff membership.
- Ministry staff verification.
- School jurisdiction history.
- Reporting obligation.
- Government projection.
- Disclosure decision.
- Government export.
- Review case.
- Visibility level.

## Не владеет

- Школьной организацией.
- Учащимся.
- Оценкой.
- Account.
- File bytes.
- Исходными Analytics metrics.

## Data flow

Government не должен строить отчёт через десятки синхронных вызовов к School.

```text
School/Analytics events
        |
        v
Government projection worker
        |
        v
gov_* privacy-filtered projections
        |
        v
Government API
```

Каждый показатель содержит:

```text
source service
source event/version
source period
projection time
freshness
suppression rule
visibility level
```

## PII

Government получает PII только через отдельную authorizable operation:

```text
government.subject_disclosure.request
```

Операция должна требовать:

- Текущего ministry membership.
- Jurisdiction.
- Purpose.
- Legal basis.
- Case/reference ID.
- Audit до выдачи данных.
- Ограниченного набора полей.
- Expiry и replay protection.

Агрегированная статистика и персональное раскрытие не должны использовать один endpoint.

***

# Public Showcase

## Назначение

Showcase владеет публичным представлением школы, новостями и enrollment funnel. Это доменный сервис, а не BFF. Его текущая модель уже отделяет public news projection от исходного Social item ([`Showcase/CONTEXT.md`](https://github.com/axiomasoft/edufy/blob/6bf7aa7fe788483ba3af0b721d34261904819993/modules/public/Showcase/CONTEXT.md)).

## Владеет

- Public school profile.
- Public page.
- Public news projection.
- Publication schedule.
- SEO metadata.
- Enrollment lead.
- Enrollment funnel.
- Public media binding.

## Не владеет

- Social post.
- School.
- Enrollment.
- File.
- Moderation decision.

## Взаимодействие

```text
Social promotes item
        |
        v
social.item.promoted.v1
        |
        v
Showcase creates public projection
        |
        v
Moderation/publication gates
        |
        v
Public page
```

Showcase должен продолжать работать на собственных read models даже при временной недоступности Social или School.

***

# Университеты

Будущий University domain не следует добавлять внутрь SchoolOrg путём расширения `school_type`.

У школы и университета различаются:

- Academic structure.
- Enrollment.
- Course offering.
- Credits.
- Assessment.
- Transcript.
- Faculties.
- Programs.
- Semesters.
- Research.
- Staff appointments.

Целевая схема:

```text
Platform tenant directory
        |
        +--> School Core
        |
        +--> University Core
        |
        +--> Tutoring
        |
        +--> Government
```

Будущие модули:

```text
UniversityOrg
UniversityAdmissions
UniversityPrograms
UniversityEnrollment
UniversityScheduling
UniversityAssessment
UniversityTranscript
UniversityResearch
```

Общими должны быть только:

- Account ID.
- Tenant ID.
- Institution reference.
- File custody.
- Notifications.
- Commerce.
- AI execution.
- Контрактные примитивы.

Не следует создавать общий `UniversalEducationEntity`, `UniversalEnrollment` или одну таблицу для school class и university course.

***

# Модель данных

## Логическая изоляция

Каждый service cell имеет отдельную logical database:

```text
platform_db
identity_db
school_db
community_db
moderation_db
notifications_db
files_db
content_db
ai_db
commerce_db
government_db
public_db
```

Внутри составного service cell допускаются schemas модулей:

```text
school_db:
  school_org
  contingent
  timetable
  journal
  analytics
  clubs
```

## Физическое размещение

На начальном этапе несколько logical databases могут находиться в одном PostgreSQL cluster. Это экономит ресурсы, но не должно менять правила владения.

Обязательные ограничения:

- Отдельный runtime role на service cell.
- Отдельный migrator role.
- Нет cross-database SQL.
- Нет cross-schema write grant.
- Нет foreign key через module/service boundary.
- Нет shared Eloquent model.
- Нет database views, скрывающих cross-service join.
- Backup/restore проверяется для каждого owner.
- Любой service database должна быть переносима в отдельный cluster.

## Рекомендуемое размещение

| Класс | Сервисы |
|---|---|
| Security/PII | Identity, School, Government, Moderation |
| Financial | Commerce на отдельном cluster |
| High-volume | Community/Messenger, Notifications |
| Analytical | Analytics после выделения |
| Content | Content, Public |
| Metadata | Files metadata; bytes остаются в object storage |

## Multi-tenancy

В каждой tenant-bound таблице обязателен явный scope:

- `tenant_id`.
- `school_id`.
- `ministry_id`.
- Или другой owner-defined scope.

Правила:

- Tenant context неизменяем в рамках request/job.
- Job обязан содержать tenant context в durable payload.
- Tenant не выводится из случайной связанной строки.
- Cache key включает tenant.
- Idempotency key namespace включает producer и tenant.
- Глобальные запросы запрещены без специальной operator capability.
- RLS может применяться как defence-in-depth, но не заменяет application authorization.

***

# Региональная модель

Для будущего масштабирования по странам следует разделить:

## Global control plane

Не содержит образовательных или персональных данных:

- Tenant routing.
- Home region.
- Deployment metadata.
- Service catalog.
- Global feature policy.
- Public service health.

## Regional data plane

Содержит:

- Identity PII.
- School.
- Community.
- Files.
- AI personal artifacts.
- Government.
- Commerce в выбранной legal region.

```text
Global Gateway
     |
Tenant/Institution routing
     |
     +--> SG data plane
     +--> EU data plane
     +--> other regional data planes
```

У каждого tenant есть `home_region`. Межрегиональная передача персональных данных запрещена по умолчанию.

Не нужно реализовывать multi-region немедленно, но необходимо:

- Не использовать один глобальный auto-increment ID.
- Не зашивать database hostname в domain code.
- Хранить region в service catalog.
- Поддерживать region-aware object storage.
- Описывать residency в AI provider policy.
- Не строить глобальные SQL-запросы.

***

# Взаимодействия

## Четыре типа сообщений

| Тип | Значение | Пример |
|---|---|---|
| Command | Просьба одному владельцу выполнить действие | `RecordMark` |
| Query | Получение текущего ответа без изменения состояния | `CanTeachClass` |
| Domain event | Внутренний факт bounded context | `MarkRecorded` |
| Integration event | Публичная версия факта | `journal.mark.published.v1` |

Domain event не обязан покидать service cell. Integration event является версионируемым публичным контрактом.

## Когда использовать HTTP

Синхронный owner call допустим, если без ответа невозможно безопасно продолжить операцию:

- Проверка текущей авторизации.
- Денежная reservation.
- Проверка current consent.
- Получение capability.
- Немедленная доменная команда.
- Чувствительное раскрытие данных.

Не следует использовать HTTP:

- Для обновления аналитики.
- Для отправки уведомления.
- Для копирования факта в read model.
- Для public feed.
- Для массового government report.
- Для lifecycle cleanup.
- Для реакции на уже завершившийся факт.

## Ограничения sync-графа

Для пользовательского запроса:

- Не более двух последовательных owner hops.
- Fan-out BFF — не более четырёх зависимостей.
- Внутренний сервис не вызывает BFF.
- Запрещены циклы `A → B → A`.
- Запрещён HTTP под SQL lock.
- Запрещён HTTP внутри database transaction.
- Timeout обязателен.
- Retry разрешён только для идемпотентной операции.
- Команда имеет operation ID.
- Неизвестный результат сохраняется как `unknown`, а не автоматически повторяется.

## Event envelope

```json
{
  "id": "uuid",
  "type": "journal.mark.published",
  "version": 1,
  "source": "school-core",
  "subject": "mark/uuid",
  "tenant": "school/uuid",
  "occurredAt": "2026-10-19T10:00:00Z",
  "correlationId": "uuid",
  "causationId": "uuid",
  "traceparent": "...",
  "schema": "contracts/events/journal/mark-published/v1/schema.json",
  "data": {}
}
```

Envelope не содержит credential и не предоставляет authority.

## Delivery semantics

- Transactional outbox.
- At-least-once delivery.
- Consumer inbox.
- Идемпотентный effect.
- Ordering только внутри явно заданного aggregate/partition key.
- DLQ.
- Retry с exponential backoff и jitter.
- Retention.
- Replay.
- Consumer lag.
- Schema compatibility.
- Никаких заявлений об exactly-once end-to-end.

AsyncAPI следует использовать для channels, operations и messages; спецификация позволяет явно описать, какие сообщения сервис отправляет и принимает. [asyncapi](https://asyncapi.com/docs/concepts/asyncapi-document/structure)

***

# Ключевые процессы

## Enrollment

```text
Public/Staff BFF
      |
      v
School Core: enrollment command
      |
      +--> Identity: current account/guardian check
      +--> local SchoolOrg class validation
      |
      v
Contingent transaction
      |
      +--> enrollment state
      +--> audit
      +--> outbox
      |
      v
contingent.enrollment.activated.v1
      |
      +--> Notifications
      +--> Analytics
      +--> Identity compatibility projection
      +--> Government projection if required
```

Только Contingent изменяет enrollment.

## Mark publication

```text
Teacher BFF
    |
    v
Journal reauthorizes teacher locally
    |
    v
Journal transaction
    |
    +--> mark version
    +--> audit
    +--> outbox
    |
    v
journal.mark.published.v1
    |
    +--> Analytics
    +--> Notifications
    +--> Parent read model
    +--> Government aggregate projection
```

Notifications не участвует в transaction публикации отметки.

## AI assessment

```text
Journal creates AI request
       |
       v
AiCore checks consent and entitlement
       |
       +--> Commerce reservation
       |
       v
Provider execution
       |
       v
AI proposal
       |
       v
Teacher confirms
       |
       v
Journal performs current authorization
       |
       v
Journal records domain fact
```

## Social publication

```text
Social draft
    |
    v
Moderation prescreen
    |
    +--> allow -> Social publish
    +--> hold  -> review queue
    +--> reject
    |
    v
social.post.published.v1
    |
    +--> feed projections
    +--> Notifications
    +--> Showcase only after explicit promotion
```

## Crisis signal

```text
AI / Social / Messenger / School
        |
        v
Local durable crisis fact
        |
        v
Trust & Safety crisis intake
        |
        +--> Human queue
        +--> School stakeholders
        +--> Notifications high-priority intent
        |
        v
Receipt events return to source
```

AI provider failure не блокирует human crisis signal.

## Payment

```text
Marketplace/Tutoring/AI
       |
       v
Commerce reserve
       |
       v
Owner performs effect
       |
       +--> success -> capture
       +--> known failure -> release
       +--> unknown -> reconciliation
```

Нельзя автоматически release reservation, если результат внешней операции неизвестен.

## File upload

```text
Domain owner issues upload capability
       |
       v
Files accepts bytes
       |
       v
Scan/quarantine
       |
       v
files.object.scanned.v1
       |
       v
Domain owner binds file reference
```

## Government report

```text
School/Analytics events
       |
       v
Government projection
       |
       v
Suppression + visibility
       |
       v
Government BFF
```

Нет runtime fan-out по школам во время открытия отчёта.

***

# Машинный каталог

## Структура

```text
architecture/
  schemas/
    service.schema.json
    module.schema.json
    api.schema.json
    event.schema.json
    process.schema.json
    slo.schema.json
    task-envelope.schema.json
    agent-report.schema.json
  catalog/
    systems/
    services/
    modules/
    resources/
    teams/
  processes/
  policies/
  generated/
```

Backstage можно добавить позднее. Его модель Components, APIs и Resources подходит для такого каталога, причём API рассматриваются как первоклассные машинно читаемые границы. [backstage](https://backstage.io/docs/next/features/software-catalog/system-model/)

## Service manifest

```yaml
apiVersion: architecture.edufy/v1
kind: ServiceCell

metadata:
  name: school-core
  owner: team-school
  criticality: tier-1

spec:
  application: apps/school-core
  regionMode: tenant-home-region

  modules:
    - school-org
    - contingent
    - timetable
    - journal
    - analytics
    - clubs

  processes:
    http:
      replicas:
        min: 2
        max: 20
    worker:
      queues:
        - school-domain
        - school-projections
    scheduler: true
    migrate: true

  data:
    database: school_db
    schemas:
      - school_org
      - contingent
      - timetable
      - journal
      - analytics
      - clubs
    classifications:
      - pii
      - minors
      - academic

  contracts:
    openapi: contracts/http/school-core/v1/openapi.yaml
    asyncapi: contracts/events/school-core/v1/asyncapi.yaml

  slo:
    availability: 99.95
    commandAcceptanceP95Ms: 700
    readP95Ms: 400

  runbooks:
    - docs/runbooks/school-core.md
```

## Module manifest

```yaml
apiVersion: architecture.edufy/v1
kind: Module

metadata:
  name: journal
  owner: team-school

spec:
  boundedContext: academic-journal
  deployable: school-core

  owns:
    tables:
      - journal.lesson_occurrences
      - journal.marks
      - journal.attendance
      - journal.homework
      - journal.disputes

  aggregates:
    - LessonOccurrence
    - StudentAssessment
    - HomeworkAssignment
    - AcademicDispute

  publicContracts:
    commands:
      - journal.mark.record
      - journal.mark.correct
      - journal.homework.issue
    queries:
      - journal.student.summary
    events:
      - journal.mark.published.v1
      - journal.attendance.recorded.v1

  dependencies:
    local:
      - school-org
      - contingent
      - timetable
    remote:
      - identity
      - files
      - ai
```

## Производные материалы

Из каталога автоматически строятся:

- Module graph.
- Service graph.
- HTTP dependency graph.
- Event producer/consumer graph.
- Data ownership graph.
- PII flow.
- Deployment graph.
- SLO dependency graph.
- ADR map.
- Impact report.
- Contract compatibility matrix.
- Agent context pack.

Ручной Markdown не должен дублировать списки `provides/consumes`. Он должен объяснять причины и инварианты. Списки генерируются из OpenAPI, AsyncAPI и manifests.

***

# Контекст агентов

## Паспорт модуля

Существующие `CONTEXT.md` следует сохранить, но привести к одному шаблону:

```markdown
# Module name

## Purpose
## Ubiquitous language
## Owner
## Aggregates
## Invariants
## Owned data
## Public commands
## Public queries
## Published events
## Consumed contracts
## Authorization
## Failure modes
## Entry points
## Tests
## ADRs
## Non-goals
## Open risks
```

## Context pack

Команда:

```bash
tools/bin/context-pack \
  --service=school-core \
  --module=journal \
  --task=EDU-123
```

Генерирует:

```text
.context/EDU-123/
  task-envelope.json
  service.yaml
  module.yaml
  context.md
  invariants.md
  openapi-slice.yaml
  asyncapi-slice.yaml
  dependency-slice.json
  owned-tables.json
  related-adrs.md
  relevant-migrations.txt
  entrypoints.txt
  tests.txt
  impact.md
```

В пакет попадают:

- Целевой модуль.
- Один уровень upstream dependencies.
- Один уровень downstream consumers.
- Контракты, затронутые задачей.
- Таблицы владельца.
- Инварианты.
- Связанные ADR.
- Реальные команды тестирования.
- Текущий diff.

Агент не должен читать весь репозиторий, если задача относится к одному модулю.

## Impact engine

Для каждого diff CI определяет:

1. Какие модули изменены.
2. Изменены ли public contracts.
3. Изменены ли migrations.
4. Изменены ли authorization rules.
5. Какие consumers затронуты.
6. Какие contract tests обязательны.
7. Нужен ли ADR.
8. Нужен ли security review.
9. Нужен ли data migration review.
10. Какие deployables требуется пересобрать.

Пример:

```text
modules/school/Journal/src/Domain/Mark.php
  -> Journal tests
  -> School Core tests

contracts/events/journal/mark-published/v1/schema.json
  -> Journal tests
  -> Analytics consumer tests
  -> Notifications consumer tests
  -> Government projection tests
  -> Compatibility check
```

## Отчёт агента

```json
{
  "task": "EDU-123",
  "service": "school-core",
  "modulesChanged": ["journal"],
  "contractsChanged": [],
  "databaseObjectsChanged": [],
  "authorizationChanged": false,
  "securityImpact": [],
  "checks": [
    {
      "command": "make test-module MODULE=Journal",
      "result": "passed"
    }
  ],
  "notRun": [],
  "rollback": {
    "application": "previous-image-digest",
    "database": "forward-fix"
  },
  "openRisks": []
}
```

CI валидирует отчёт по JSON Schema.

***

# Laravel-структура

## Модуль

```text
modules/school/Journal/
  composer.json
  CONTEXT.md
  module.yaml
  routes.php
  src/
    Domain/
      Aggregates/
      Entities/
      ValueObjects/
      Events/
      Policies/
      Services/
    Application/
      Commands/
      Queries/
      Handlers/
      DTO/
      Ports/
    Contracts/
      Commands/
      Queries/
      Events/
    Infrastructure/
      Persistence/
      Clients/
      Messaging/
      Providers/
    Presentation/
      Http/
      Console/
      Consumers/
    JournalServiceProvider.php
  database/
    migrations/
  tests/
    Unit/
    Feature/
    Contract/
```

## Правила зависимостей

```text
Presentation -> Application
Infrastructure -> Application
Application -> Domain
Application -> Contracts
Domain -> nothing framework-specific
```

Запрещено:

- Domain зависит от Laravel.
- Domain зависит от Eloquent.
- Module импортирует чужой `Infrastructure`.
- Чужая Eloquent model используется напрямую.
- Controller содержит business transaction.
- Event listener незаметно выполняет удалённую команду.
- Service locator используется вместо явного порта.

## Transaction boundary

Транзакция открывается application handler владельца.

Внутри транзакции допустимы:

- Owner-local reads.
- Owner-local writes.
- Audit append.
- Outbox append.
- Inbox record.
- Idempotency outcome.

Внутри транзакции запрещены:

- HTTP.
- LLM.
- Payment provider.
- Object storage.
- Email/SMS.
- DNS.
- Другой database owner.
- Длительное CPU-задание.

***

# Надёжность

## SLO-классы

Предлагаемые стартовые ориентиры:

| Tier | Примеры | Availability |
|---|---|---:|
| Tier 0 | Identity authentication, crisis intake | 99.95% |
| Tier 1 | School commands, Commerce ledger, Files authorization | 99.9–99.95% |
| Tier 2 | Social, Content, Public Showcase | 99.9% |
| Tier 3 | Analytics rebuild, batch export | Freshness/completion SLO |

Это проектные ориентиры, которые следует откалибровать после появления production workload.

## Health probes

- `startup` — процесс загрузился и завершил обязательную инициализацию.
- `liveness` — процесс не застрял и способен обслуживать runtime loop.
- `readiness` — процесс готов принимать конкретный тип трафика.

Liveness не должна падать из-за недоступности внешнего сервиса. Иначе временный отказ зависимости вызовет restart storm. Readiness исключает неготовый pod из трафика, а liveness перезапускает действительно сломанный процесс. [kubernetes](https://kubernetes.io/docs/tasks/configure-pod-container/configure-liveness-readiness-startup-probes/)

## Degradation

Каждая зависимость описывает failure mode:

```yaml
dependencies:
  - target: moderation
    operation: moderation.prescreen
    timeoutMs: 500
    onUnavailable: hold

  - target: commerce
    operation: commerce.reserve
    timeoutMs: 700
    onUnavailable: reject_billable_effect

  - target: notifications
    mode: async
    onUnavailable: retain_outbox
```

## Circuit breaker

Circuit breaker задаётся для каждой remote operation, а не для сервиса целиком. Ошибка `identity.status` не должна автоматически закрывать circuit для всех Identity operations.

***

# Наблюдаемость

OpenTelemetry применяется во всех приложениях. Общие semantic conventions позволяют одинаково именовать traces, metrics, logs и resources во всех сервисах. [opentelemetry](https://opentelemetry.io/docs/specs/semconv/general/)

## Resource attributes

```text
service.name
service.namespace
service.version
deployment.environment
deployment.region
edufy.service_cell
edufy.process_role
```

Tenant или account ID не следует бесконтрольно добавлять как metric label из-за высокой cardinality.

## Trace spans

- Incoming HTTP.
- Outgoing HTTP.
- Database query/transaction.
- Outbox append.
- Relay publish.
- Consumer receive.
- Inbox deduplication.
- Application command.
- File storage.
- AI provider.
- Payment provider.

## Метрики

### HTTP

- Request rate.
- Error rate.
- Duration.
- Timeout count.
- Circuit state.

### Messaging

- Outbox oldest age.
- Outbox unpublished count.
- Consumer lag.
- Retry count.
- DLQ count.
- DLQ oldest age.
- Processing duration.

### Database

- Pool saturation.
- Transaction duration.
- Lock wait.
- Deadlocks.
- Replication lag.
- Storage growth.

### Business

- Enrollment completion.
- Mark publication delay.
- Notification delivery delay.
- Crisis acknowledgement.
- Payment reconciliation backlog.
- AI run completion.
- Government projection freshness.

## Логи

Структурированный JSON:

```json
{
  "timestamp": "...",
  "level": "error",
  "service": "school-core",
  "module": "journal",
  "operation": "journal.mark.record",
  "traceId": "...",
  "correlationId": "...",
  "tenantScope": "school",
  "errorCode": "teacher_not_authorized"
}
```

Запрещено логировать:

- Access token.
- Password.
- File bytes.
- Message content.
- AI prompt с персональными данными.
- Медицинские и кризисные подробности.
- Полный request body по умолчанию.

***

# Docker и supply chain

## Один образ — несколько ролей

Для каждого service cell строится один immutable image:

```text
school-core:<git-sha>
```

Из него запускаются:

```text
http
worker
scheduler
migrate
console
```

Это обеспечивает одинаковый код, но разное масштабирование.

## Container requirements

- Multi-stage build.
- Non-root.
- Read-only root filesystem.
- Drop Linux capabilities.
- `no-new-privileges`.
- Только необходимые PHP extensions.
- Production Composer dependencies.
- Immutable digest.
- SBOM.
- Vulnerability scan.
- Provenance.
- Signature.
- Resource requests/limits.
- Graceful shutdown.
- Worker max jobs/max time/max memory.

SLSA provenance фиксирует, какая build platform и какое build definition произвели конкретный артефакт. [slsa](https://slsa.dev/spec/v1.0/provenance)

## GitHub Actions

Все сторонние actions закрепляются полным commit SHA. GitHub указывает, что full-length SHA является способом получить immutable reference стороннего action. [docs.github](https://docs.github.com/en/enterprise-server@3.18/actions/reference/security/secure-use)

Обязательные gates:

```text
manifest-schema
generated-catalog-drift
module-boundaries
composer-validation
phpstan
deptrac
unit-tests
module-tests
contract-tests
migration-tests
security-tests
openapi-lint
asyncapi-lint
event-compatibility
secret-scan
dependency-review
composer-audit
container-scan
sbom
provenance
image-sign
architecture-impact
ci-gate
```

***

# Security

## Service identity

Каждый process role имеет отдельную workload identity:

```text
school-core-http
school-core-worker
school-core-scheduler
school-core-migrator
```

`migrator` не принимает трафик. `runtime` не выполняет DDL.

## End-user authority

Service credential доказывает, какой сервис выполняет запрос, но не заменяет пользователя.

Каждая user-originated команда содержит:

- Проверенный actor context.
- Audience.
- Tenant scope.
- Expiry.
- Operation ID.
- Authentication strength.
- Delegation chain при необходимости.

Credential не хранится:

- В таблице команды.
- В outbox.
- В event payload.
- В audit body.
- В job payload.
- В логе.

В durable state сохраняются только не являющиеся секретом доказательства принятого решения:

- Actor ID.
- Authority basis.
- Policy version.
- Decision time.
- Scope.
- Outcome.

## Authorization

Authorization выполняется владельцем эффекта.

Примеры:

- Journal решает, может ли actor записать mark.
- Files решает, можно ли выдать bytes, используя capability/owner check.
- Government решает, может ли ministry actor видеть projection.
- Commerce решает, можно ли зарезервировать средства.
- Identity решает, действителен ли principal.

BFF не является окончательным authorization boundary.

***

# Что изменить в текущей системе

## Устранить двоевластие

1. School membership принадлежит School Core, не Identity.
2. Ministry membership принадлежит Government.
3. Club membership принадлежит Clubs.
4. Tutor membership/profile принадлежит Tutoring.
5. Marketplace seller status принадлежит Marketplace.
6. Identity владеет account и global grants.

## Укрупнить удалённые API

Внутренние операции вроде:

```text
school.school_membership_reader.in_school
school.school_membership_reader.school_ids
school.school_permission_reader.role_for
school.school_permission_reader.actor_ids_for
```

могут остаться локальными портами, но remote consumer должен получать coarse-grained ответ:

```text
school.actor_context.resolve
```

Пример ответа:

```json
{
  "actor": "uuid",
  "school": "uuid",
  "membership": {
    "active": true,
    "kind": "staff",
    "role": "teacher"
  },
  "capabilities": [
    "journal.mark.record",
    "journal.lesson.manage"
  ],
  "decisionVersion": "..."
}
```

Для критического действия owner всё равно проверяет конкретный инвариант.

## Убрать runtime-регистрации

Следующие данные должны быть build-time/catalog-driven:

- Notification categories.
- Service operations.
- Event types.
- Consumer registrations.
- Queue names.
- Required scopes.
- Lifecycle handlers.

Runtime не должен регистрировать структуру архитектуры через сетевые вызовы.

## Уменьшить Platform dependency

Настройки доставляются как versioned snapshots. Audit публикуется через локальный outbox. Tenant context приходит через проверенный request/job context.

## Перевести Government на projections

Government не должен строить отчёт синхронным обходом School, Analytics и Contingent.

## Ввести file capabilities

Это сократит callback-цепочки и сложные distributed prepare flows между Government, Files и Identity. Для особо чувствительных операций callback сохраняется, но становится исключением.

***

# Правила выделения сервиса

Модуль выделяется в отдельный deployable, если выполняются минимум три условия:

- Отдельный профиль масштабирования.
- Отдельный SLO.
- Отдельная security boundary.
- Независимая команда.
- Независимый темп релизов.
- Значимый blast-radius benefit.
- Coarse-grained API.
- Низкая частота cross-boundary transaction.
- Низкая change coupling.
- Собственная эксплуатационная ответственность.

Не выделять, если:

- Модули постоянно изменяются вместе.
- Большинство операций требуют немедленного ответа соседа.
- Нужны общие транзакции.
- Нет отдельной команды.
- Нет production workload.
- Выделение создаёт только HTTP-копию PHP-интерфейса.

***

# Запрещённые решения

- Один общий Laravel root для всех сервисов.
- Одна общая Composer lock для всех deployables.
- Прямой SQL между сервисами.
- Cross-service foreign keys.
- Общие бизнес-Eloquent models.
- Универсальный Platform god-service.
- Общая таблица пользователей со школьными, министерскими и коммерческими ролями.
- Удалённый вызов для каждого repository method.
- Синхронное уведомление внутри бизнес-транзакции.
- Сетевой вызов под SQL lock.
- Автоматический retry неидемпотентной команды.
- Event payload как источник полномочий.
- AI как владелец доменной истины.
- Универсальная модель School + University.
- Введение Kafka, Kubernetes или service mesh без измеренной необходимости.
- Выделение skeleton-модуля в отдельный микросервис.

***

# Репозиторий

## Целевая структура

```text
apps/
  platform-control/
  identity/
  school-core/
  community/
  trust-safety/
  notifications/
  files/
  content-learning/
  ai/
  commerce/
  government/
  public-showcase/
  edge/
    public/
    student/
    parent/
    staff/
    government/

modules/
  platform/Platform/
  identity/Identity/
  files/Files/
  notifications/Notifications/
  moderation/Moderation/
  school/SchoolOrg/
  school/Contingent/
  school/Timetable/
  school/Journal/
  school/Analytics/
  academy/Clubs/
  community/Social/
  community/Messenger/
  ai/AiCore/
  commerce/Billing/
  commerce/Marketplace/
  government/Government/
  content/Library/
  content/ContentStudio/
  learning/Tutoring/
  public/Showcase/

contracts/
  http/
    identity/
    school-core/
    files/
    commerce/
  events/
    identity/
    school-core/
    community/
    moderation/
  schemas/

architecture/
  schemas/
  catalog/
  processes/
  policies/
  generated/

docs/
  03_Dev/
    ADR/
    design/
    runbooks/
```

***

# План перехода

## Этап 1: зафиксировать модель

- Принять этот документ как proposed architecture.
- Создать ADR о service cells.
- Утвердить 21 bounded context.
- Зафиксировать owners.
- Запретить появление новых deployables без ADR.
- Назначить authoritative owner каждому типу данных.
- Устранить терминологическую неоднозначность.

## Этап 2: каталог

- Создать JSON Schema/YAML Schema.
- Добавить `service.yaml` в каждый app.
- Добавить `module.yaml` в каждый module.
- Сгенерировать provides/consumes.
- Сделать CI drift check.
- Создать dependency и data ownership graphs.
- Создать context-pack generator.

## Этап 3: API

- Разделить local module ports и remote APIs.
- Укрупнить school remote operations.
- Описать HTTP через OpenAPI.
- Описать события через AsyncAPI.
- Удалить runtime category registration.
- Добавить idempotency contract.
- Добавить standard error model.
- Ввести compatibility policy N/N-1.

## Этап 4: данные

- Создать отдельные logical databases.
- Отдельные runtime/migrator roles.
- Запретить cross-owner SQL на уровне PostgreSQL.
- Добавить data classification.
- Добавить backup/restore tests.
- Добавить projection rebuild tests.
- Добавить migration compatibility checks.

## Этап 5: процессы

Реализовать и проверить эталонные контуры:

1. Enrollment.
2. Mark publication.
3. Social moderation.
4. AI assessment.
5. Crisis signal.
6. Payment reservation.
7. File upload.
8. Government report.

Каждый контур должен иметь:

- Sequence diagram.
- Happy path.
- Timeout.
- Duplicate.
- Lost response.
- Consumer outage.
- Rollback.
- Reconciliation.
- Observability.
- Security assertions.

## Этап 6: эксплуатация

- OpenTelemetry.
- SLO.
- Dashboards.
- Alerts.
- Runbooks.
- Load tests.
- Failure injection.
- Queue backlog recovery.
- Database restore.
- Region-routing rehearsal.
- Incident drill.

## Этап 7: supply chain

- Full-SHA actions.
- Dependency review.
- Secret scanning.
- Composer audit.
- SBOM.
- Provenance.
- Signing.
- Immutable deployment digest.
- Admission policy.

***

# Условия стабильного ядра

Архитектурное ядро можно считать достаточно стабильным, когда:

- Каждый факт имеет ровно одного owner.
- Каждый модуль имеет паспорт и machine manifest.
- Каждый сервис имеет OpenAPI и AsyncAPI.
- Remote API не повторяет внутренние repository methods.
- Нет cross-service SQL.
- Нет HTTP внутри SQL transaction.
- Все команды идемпотентны или явно помечены как non-retriable.
- Все integration events проходят outbox/inbox.
- Все consumers выдерживают duplicate.
- Архитектурный граф генерируется автоматически.
- CI вычисляет impact каждого contract change.
- Контекст агента собирается одной командой.
- Есть production-like load profile.
- Есть восстановление после consumer outage.
- Есть backup/restore proof.
- Есть SLO и telemetry.
- Есть signed immutable images.
- Есть доказанные ключевые end-to-end contours.

## Окончательный вид

Идеальная целевая модель Edufy — это не набор десятков мелких Laravel-приложений и не один большой монолит. Это:

- **21 устойчивый bounded context**.
- **12 начальных owner-service cells**.
- **Специализированный edge/BFF-слой**.
- **Logical database per service cell**.
- **Module/schema ownership внутри составного cell**.
- **Coarse-grained synchronous owner APIs**.
- **Асинхронное распространение завершённых фактов**.
- **Отдельные transactional и projection workloads**.
- **Независимые AI, Commerce, Government, Files и Trust boundaries**.
- **Явная готовность к университетам и региональному размещению**.
- **Машинный архитектурный каталог**.
- **Автоматические context packs для агентов**.
- **Возможность объединять и разделять deployables без изменения доменной модели**.

Именно такой фундамент даёт одновременно гибкость, производительность и возможность постепенно превратить Edufy в большой портал, не создавая ни распределённого монолита, ни неуправляемого набора микросервисов.