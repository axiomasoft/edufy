---
parent: "[[Edufy]]"
type: glossary
tags: [edufy, glossary, dev]
created: 2026-06-23
updated: 2026-06-23
---

# 🧩 Глоссарий кода

> «Как что называется в коде и почему». Этот документ описывает **технические имена**: классы, таблицы, енумы, конвенции слоёв и API. Предметные (бизнес) термины — см. [[Glossary]] в 02_Workflow.

---

## (1) Предметное понятие → код

| Понятие (РУ) | Модель | Таблица | Енумы / ключевые классы |
|---|---|---|---|
| **Ученик** | `User` + `StudentProfile` | `users` + `idt_student_profiles` | `UserRole` |
| **Опекун / Родитель** | `User` | `users` | `ParentRelation` |
| **Связь ученик↔родитель** | `ParentLink` | `idt_parent_links` | — |
| **Согласие (ФЗ-152)** | `Consent` | `idt_consents` | `ConsentType` (PdProcessing, VoiceProcessing, CameraNotebook, CameraFace, Marketing) |
| **Карта знаний** | `KnowledgeMap` | `idt_knowledge_map` | — |
| **Зачисление в класс** | `StudentEnrollment` | `idt_student_enrollments` | — |
| **Сотрудник школы** | `SchoolStaff` | `idt_school_staff` | — |
| **Класс / учебная группа** | `SchoolClass` | `org_classes` | — |
| **Школа / учреждение** | `School` | `org_schools` | `SchoolType` (Private, State, Center, Online, TutoringCenter); `SchoolPlan` (Pilot, School, Enterprise) |
| **Регион** | `Region` | `org_regions` | — |
| **Министерство образования** | `Ministry` | `org_ministries` | — |
| **Дисциплина / предмет** | `Discipline` | `edu_disciplines` | — |
| **Методика обучения** | `Methodology` | `edu_methodologies` | `MethodologyScope` (Global, Ministry, Regional, School, Platform) |
| **Учебный материал** | `Material` | `edu_materials` | `MaterialType` (Textbook, Workbook, Course, Supplement, ProblemSet); `MaterialScope` (Global, Regional, School, Platform) |
| **Оцифрованный учебник** | `DigitalTextbook` | `lib_textbooks` | `ProcessingStatus` (Pending, Processing, Ready, Failed) |
| **Страница учебника** | `TextbookPage` | `lib_pages` | — |
| **Эмбеддинг материала** | `MaterialEmbedding` | `lib_embeddings` | `ChunkType` (Page, Paragraph, Task, TheoryBlock, Example) |
| **Заявка на оцифровку** | `DigitizationRequest` | `lib_digitization_requests` | `DigitizationRequestStatus` (Pending, Approved, Rejected, InProcessing, Completed) |
| **Задача оцифровки** | `DigitizationJob` | `lib_digitization_jobs` | `DigitizationJobType` (Ocr, VlmParse, TaskExtraction, EmbeddingGeneration); `DigitizationJobStatus` (Queued, Running, Completed, Failed) |
| **Учебная программа** | `Program` | `prg_programs` | `ProgramOverrideMode` (Extend, Replace) |
| **Дисциплина в программе** | `ProgramDiscipline` | `prg_disciplines` | — |
| **Материал в программе** | `ProgramMaterial` | `prg_materials` | `ProgramMaterialOverrideScope` (Regional, School) |
| **Переопределение программы** | `ProgramOverride` | `prg_overrides` | `OverrideAction` (Add, Disable, Replace); `OverrideEntityType` (Discipline, Material, Methodology) |
| **ИИ-сессия** | `Session` | `ai_sessions` | `SessionStatus` (Active, Completed, Interrupted) |
| **Результат VLM** | `VlmResult` | `ai_vlm_results` | `VlmTriggerType` (Timeout, SpeechMarker, Pause, ParentRequest) |
| **Кризисное событие** | `CrisisEvent` | `ai_crisis_events` | `CrisisTriggerSource` (Speech, Text, Vlm); `CrisisCategory` (SelfHarm, Violence, Abuse, SevereDistress); `CrisisVerdict` (TruePositive, FalsePositive); `CrisisAction` (SessionPaused, SupportScreenShown, ParentNotified) |
| **Эмбеддинг (вектор)** | `Embedding` | `embeddings` | `EmbeddingType` (Text, Image) |
| **Урок** | `Lesson` | `lsn_lessons` | `LessonType` (School, Tutoring); `LessonStatus` (Scheduled, Active, Completed, Missed, Cancelled, Interrupted); `MissedReason` (StudentAbsent, TechnicalIssue, CancelledByParent, Other) |
| **Задача в сессии** | `SessionTask` | `lsn_tasks` | `TaskSource` (Assignment, StudentPhoto, StudentVoice, AiGenerated); `TaskStatus` (InProgress, Solved, Abandoned, NeedsReview) |
| **Задание** | `Assignment` | `lsn_assignments` | `AssignmentSource` (Teacher, Parent, TextbookPhoto, AiGenerated, CourseStep) |
| **Медиа урока** | `LessonMedia` | `lsn_media` | `LessonMediaType` (Video, Audio) |
| **Скриншот урока** | `LessonScreenshot` | `lsn_screenshots` | `ScreenshotTrigger` (WritingPause, SpeechMarker, Timeout, ParentRequest) |
| **Событие на уроке** | `LessonEvent` | `lsn_events` | `LessonEventType` (AttentionUpdate, ScreenshotTaken, HintGiven, AnswerCorrect, AnswerWrong); `LessonEventTrigger` (Auto, Speech, Pause, Parent); `StudentPose` (Sitting, Standing, Absent) |
| **Курс (платформенный)** | `Course` | `crs_courses` | `CourseScope` (School, Tutoring, Both) |
| **Шаг курса** | `CourseStep` | `crs_steps` | `CourseStepType` (Theory, Example, Task, Test, Review) |
| **Прогресс курса** | `StudentCourseProgress` | `crs_progress` | `CourseProgressStatus` (InProgress, Completed, Paused, Abandoned) |
| **Регистрация репетиторства** | `TutoringRegistration` | `tut_registrations` | `RegistrationStatus` (Active, Paused, Cancelled) |
| **Ученик-репетитор** | `TutorStudent` | `tut_students` | `LearningMode` (Textbook, ProblemSet, PlatformCourse, Mixed) |
| **Расписание репетитора** | `TutorSchedule` | `tut_schedules` | `ScheduleType` (Recurring, OneTime); `ScheduleStatus` (Active, Paused, Cancelled) |
| **Учебная цель** | `LearningGoal` | `tut_goals` | `GoalSource` (Parent, Teacher, Admin, AiDetected); `GoalStatus` (Active, Completed, Paused, Cancelled); `GoalTargetMetric` (Mastery, CompletedLessons, ErrorReduction); `GoalPriority` (Low, Medium, High) |
| **Панель родителя** | `ParentDashboard` | `parent_dashboards` | `DashboardType` (School, Tutoring, Combined) |
| **Журнал аудита** | `AuditLog` | `audit_log` | — |

---

## (2) Архитектурные конвенции именования

| Имя / паттерн | Что значит | Пример файла |
|---|---|---|
| **`*Action`** | Мутация под транзакцией. `final readonly class`, единственный публичный метод `execute(Command): Model`. Владеет `DB::transaction()`, оркеструет репозитории и доменные события. | `app/Actions/AI/StartSessionAction.php`, `app/Actions/Identity/RecordConsentAction.php` |
| **`*ReadRepository`** | Слой чтения: поиск, выборки, пагинация. Не владеет транзакцией. | `app/Repositories/AI/SessionReadRepository.php`, `app/Repositories/Identity/StudentReadRepository.php` |
| **`*StoreRepository`** | Слой записи: insert/update. Вызывается изнутри Action, транзакцией не владеет. | `app/Repositories/AI/SessionStoreRepository.php`, `app/Repositories/Identity/ErasureStoreRepository.php` |
| **`*Resolver` (Service)** | Бизнес-резолвер без состояния (`readonly class`): переводит вход в доменное значение. | `app/Services/Identity/ActiveConsentResolver.php`, `app/Services/Education/SubjectDisciplineResolver.php` |
| **`*Guard`** | Проверка доступа на уровне предметной связи (защита от IDOR). Кидает `ApiError` при нарушении. | `app/Support/Auth/GuardianGuard.php` (`ensureGuardianOf()`) |
| **`ApiError`** | Доменное исключение с машиночитаемым кодом: `ApiError(statusCode, errorCode, message)`. Ловится render-хуком и сериализуется в `{error:{code,message}}`. | `app/Exceptions/ApiError.php` |
| **Render-хук ошибок** | Глобальный обработчик в `bootstrap/app.php` (`withExceptions`): превращает `ApiError` в JSON-конверт `{error:{code,message}}` с нужным HTTP-статусом. | `bootstrap/app.php` |
| **`*Request` (FormRequest)** | Валидация входа до контроллера. | `app/Http/Requests/Identity/StoreConsentRequest.php`, `app/Http/Requests/AI/StartSessionRequest.php` |
| **`*Controller`** | Тонкий контроллер: чтение через `*Repository`, запись через `*Action`, авторизация через `*Guard`/policy, ответ через `*Resource`. | `app/Http/Controllers/Api/V1/SessionController.php` |
| **`*Resource` / конверт `{data}`** | `JsonResource`, чей `toArray()` всегда оборачивается в `{data: ...}`. Единая форма успешного ответа. | `app/Http/Resources/AI/SessionResource.php`, `app/Http/Resources/Identity/ConsentStateResource.php` |
| **`*Permission` (enum прав)** | Enum-права AzGuard для scoped-проверок в контроллере/политике. | `StudentPermission::Create` |

**Канон слоя:** `route → Controller (тонкий) → FormRequest (валидация) → Guard/Policy (доступ) → Action (запись, транзакция) | ReadRepository (чтение) → Resource (конверт)`.

---

## (3) Префиксы таблиц БД → домен

| Префикс | Домен | Таблицы | Описание |
|---|---|---|---|
| **`idt_`** | Идентификация и права | `student_profiles`, `parent_links`, `consents`, `knowledge_map`, `student_enrollments`, `school_staff`, `class_subjects` | Профили, доступ, согласия, учебные записи |
| **`org_`** | Организационная структура | `regions`, `ministries`, `schools`, `classes` | Территория, учреждения, структура школ |
| **`edu_`** | Учебное содержание (справочники) | `disciplines`, `methodologies`, `materials` | Предметы, методики, переиспользуемые материалы |
| **`lib_`** | Цифровая библиотека | `textbooks`, `pages`, `embeddings`, `digitization_requests`, `digitization_jobs` | Оцифровка, векторизация, обработка |
| **`prg_`** | Программы обучения | `programs`, `disciplines`, `materials`, `overrides` | Региональные/школьные программы и переопределения |
| **`ai_`** | ИИ-взаимодействие | `sessions`, `vlm_results`, `crisis_events`, `embeddings` | Сессии репетитора, детекция кризисов, векторы |
| **`lsn_`** | Уроки и события | `lessons`, `tasks`, `assignments`, `media`, `screenshots`, `events` | Жизненный цикл урока, видеофиксация, события внимания |
| **`crs_`** | Платформенные курсы | `courses`, `steps`, `progress` | Курсы Edufy, их шаги и прогресс ученика |
| **`tut_`** | Репетиторство | `registrations`, `students`, `schedules`, `goals` | Репетиторские программы, расписания, цели |
| `audit_log` | Аудит | `audit_log` | Журнал действий (append-only, retention ≥3 года) |
| `parent_dashboards` | Аналитика | `parent_dashboards` | Панели опекунов (read-only из других таблиц) |

**Конвенции таблиц:** атрибут `#[Table(name: 'prefix_table')]` на каждой модели; первичный ключ — GUID (`HasUuids`); часть таблиц append-only (без `updated_at`): `audit_log`, `idt_consents`, `lsn_assignments`, `idt_student_enrollments`, `org_classes`.

---

## (4) Соглашения API

- **Версия:** все эндпоинты под `/api/v1/...`.
- **Конверт успеха:** всегда `{data: ...}` (через `*Resource`).
- **Конверт ошибки:** `{error: {code, message}}` — формируется render-хуком из `ApiError`. `code` — машиночитаемый (например `NOT_GUARDIAN`, `CONSENT_REQUIRED`).
- **Авторизация:** session-based (`web` + `auth` middleware) **+ AzGuard** для scoped-прав. **Sanctum НЕ используется.**
- **Защита от IDOR:** доступ к ресурсу ученика/сессии проверяется `GuardianGuard::ensureGuardianOf()` (связь `idt_parent_links`); нарушение → `403 NOT_GUARDIAN`.
- **Consent-gate:** старт ИИ-сессии требует действующего согласия `PdProcessing`; иначе `ApiError(CONSENT_REQUIRED)`.

### Маршруты (`routes/api.php`)

```
POST   /api/v1/students                              → StudentController::store        (CreateStudentAction)
GET    /api/v1/students/{student}                    → StudentController::show         (GuardianGuard)
GET    /api/v1/students/{student}/consents           → ConsentController::index        (DISTINCT ON type)
POST   /api/v1/students/{student}/consents           → ConsentController::store        (RecordConsentAction)
POST   /api/v1/students/{student}/erasure-requests   → ErasureRequestController::store (RequestErasureAction)
GET    /api/v1/students/{student}/knowledge-map      → KnowledgeMapController::index   (read-only)
GET    /api/v1/students/{student}/sessions           → SessionController::index        (история, пагинация)
POST   /api/v1/sessions                              → SessionController::store        (StartSessionAction + consent-gate)
GET    /api/v1/sessions/{session}                    → SessionController::show         (GuardianGuard)
POST   /api/v1/sessions/{session}/end               → SessionController::end          (EndSessionAction)
POST   /api/v1/sessions/{session}/tasks             → SessionTaskController::store    (CreateSessionTaskAction)
PATCH  /api/v1/sessions/{session}/tasks/{task}      → SessionTaskController::update   (UpdateSessionTaskAction)
```

---

## Ключевые инварианты

1. **ФЗ-152 (защита ПД):** согласие — append-only история (`idt_consents`); отзыв = новая строка с `granted=false` (не UPDATE); `evidence_hash`, `ip`, `user_agent` хранятся ≥3 года; без `pd_processing=true` нельзя стартовать сессию.
2. **Защита от IDOR:** `GuardianGuard::ensureGuardianOf()` сверяет `idt_parent_links(parent_id, student_id)`; без связи → `403 NOT_GUARDIAN`.
3. **Жизненные циклы (FSM):** `SessionStatus`: Active → (Completed | Interrupted); `LessonStatus`: Scheduled → (Active | Missed | Cancelled), Active → (Completed | Interrupted). Единственный источник истины — `canTransitionTo()` в enum.
4. **Двусторонние 1:1-связи:** `lessons ↔ ai_sessions` (`lessons.ai_session_id` / `ai_sessions.lesson_id`); `tut_students ↔ tut_goals` (`tut_students.primary_goal_id` / `tut_goals.tutor_student_id`).
5. **Денормализованный кеш:** `idt_parent_links.consent_given` ← актуальное из `idt_consents`; `StudentProfile.total_sessions`, `profile_confidence` ← синтез из сессий.
6. **RBAC:** `User.role` — primary role (User | Moderator | Admin); AzGuard — scoped roles/permissions (`StudentPermission::Create` за `role:parent`); контроллер проверяет `$parent->can(AppGuard::permission(...))`.

---

> Предметные термины — см. [[Glossary]] в 02_Workflow.
