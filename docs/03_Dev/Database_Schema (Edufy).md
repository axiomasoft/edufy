---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - database
  - schema
  - postgresql
  - architecture
  - tutoring
  - v2
created: 2026-05-30
updated: 2026-06-17
---

# 🗄️ Схема базы данных

> [!info] Связанные документы
> ← [[Архитектура и стек]] | → [[Аналитика ученика]] | → [[Открытые вопросы (Edufy)]]

> [!note] Технологический стек БД
> **PostgreSQL 16** — основная OLTP БД (профили, сессии, иерархия организаций, учебный контент)
> **pgvector** — векторные эмбеддинги учебных материалов (`lib_embeddings`) внутри PostgreSQL
> **ClickHouse** — аналитическая БД (события уроков/сессий); запись через HTTP-интерфейс, **не** Laravel-миграциями
> **Redis** — кеш и pub/sub (очереди событий, состояние сессии)

> [!abstract] Версии и контуры схемы
> **v1** (разделы 2–11) — школьный режим: помощь с ДЗ, классы, учителя; ИИ-сессия как первичная сущность.
> **v2** (раздел 12) — двухрежимная платформа: + репетиторство, платформенные курсы, цифровые учебники, региональные программы с наследованием. Урок (`lessons`) становится ядром, `ai_sessions` — подчинённой сущностью.
> Реализованы **справочный и операционный контуры** v2 (все 9 доменов, 39 PostgreSQL-таблиц). Роли/права — через AzGuard. `lesson_events` — в ClickHouse (вне Laravel-миграций).

---

## 0. Соглашение об именовании (префиксы → папки)

Доменные таблицы используют **короткий префикс**, который маппится в **полное имя папки** моделей `App\Models\<Папка>` (зеркально — `App\Enums\<Папка>`, `Database\Factories\<Папка>`). Имя таблицы задаётся атрибутом `#[Table(name: '...')]` на модели; в миграциях имя берётся через `(new Model)->getTable()` — без хардкода строк. Framework/пакетные таблицы (`users`, `cache`, `jobs`, `plans`/`subscriptions`, полиморфная `embeddings`) — **без префикса**.

| Префикс | Папка (`App\Models\…`) | Домен | Контур |
|---|---|---|---|
| `org_` | Organization | Министерства, регионы, школы, классы | справочный ✅ |
| `edu_` | Education | Методики, дисциплины, материалы | справочный ✅ |
| `prg_` | Program | Региональные программы и их состав | справочный ✅ |
| `lib_` | Library | Цифровые учебники, страницы, эмбеддинги, оцифровка | справочный ✅ |
| `crs_` | Course | Платформенные курсы, шаги, прогресс | операционный ✅ |
| `tut_` | Tutoring | Регистрации, ученики, расписания, цели | операционный ✅ |
| `lsn_` | Lesson | Уроки (ядро), задания, задачи, медиа, скриншоты | операционный ✅ |
| `ai_` | AI | ИИ-сессии, VLM-результаты, кризисы | операционный ✅ |
| `idt_` | Identity | Профили, карта знаний, связи родитель-ученик, согласия, штат школы | операционный ✅ |

> Роли/права (RBAC) — через пакет **AzGuard** (как в flexcrm: `roles`, `model_has_roles`,
> `model_has_scopes`), без собственных таблиц ролей. `idt_` покрывает только доменные сущности.

> v1-разделы ниже описывают таблицы под старыми именами (`ministries`, `schools`, `ai_sessions`); в v2 они получают префиксы (`org_ministries`, `org_schools`, `ai_sessions`) и расширяются — см. раздел 12.

---

## 1. ER-диаграмма (общая схема)

```mermaid
erDiagram
    ministries ||--o{ schools : "управляет"
    schools ||--o{ school_classes : "имеет"
    schools ||--o{ school_staff : "содержит"
    school_classes ||--o{ student_enrollments : "включает"
    school_classes ||--o{ class_subjects : "ведёт"

    users ||--o{ school_staff : "работает"
    users ||--o{ student_profiles : "является учеником"
    users ||--o{ parent_links : "является родителем"
    student_profiles ||--o{ parent_links : "связан с"
    users ||--o{ consents : "фиксирует"

    student_profiles ||--o{ ai_sessions : "проводит"
    ai_sessions ||--o{ session_events : "генерирует"
    ai_sessions ||--o{ vlm_analysis_results : "содержит"
    ai_sessions ||--o{ session_tasks : "решает"
    ai_sessions ||--o{ crisis_events : "может породить"
    assignments ||--o{ session_tasks : "источник задач"

    student_profiles ||--o{ knowledge_map : "имеет"

    subscriptions ||--o{ invoices : "порождает"
    b2b_contracts ||--o{ invoices : "порождает"
    schools ||--o{ b2b_contracts : "заключает"
```

> Роли и их назначение (`roles`, `model_has_roles`, `model_has_scopes`) — **таблицы пакета AzGuard**,
> не edufy, поэтому в ER-диаграмме не показаны (см. §3.1 и §13). `users` связаны с ролями через AzGuard.

---

## 2. Иерархия организаций

### 2.1 `ministries` — Министерства / Ведомства

```sql
CREATE TABLE ministries (
    id          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    name        VARCHAR(255) NOT NULL,           -- «Министерство просвещения РФ»
    region      VARCHAR(100),                    -- «Москва», «Федеральный уровень»
    code        VARCHAR(50) UNIQUE,              -- Код органа (для справочников)
    is_active   BOOLEAN NOT NULL DEFAULT true,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

> Используется для B2G-направления (государственные школы). На старте (MVP) заполняется одной записью как заглушка.

---

### 2.2 `schools` — Учебные заведения

```sql
CREATE TABLE schools (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    ministry_id     UUID REFERENCES ministries(id),   -- NULL для частных школ
    name            VARCHAR(255) NOT NULL,             -- «Частная школа "Солнечная"»
    type            VARCHAR(50) NOT NULL,              -- private | state | center | online
    city            VARCHAR(100),
    address         TEXT,
    inn             VARCHAR(12) UNIQUE,               -- ИНН для B2B-контрактов
    contact_email   VARCHAR(255),
    contact_phone   VARCHAR(20),
    plan            VARCHAR(50) NOT NULL DEFAULT 'pilot',  -- pilot | school | enterprise
    is_active       BOOLEAN NOT NULL DEFAULT true,
    onboarded_at    TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

---

### 2.3 `school_classes` — Классы / Группы

```sql
CREATE TABLE school_classes (
    id          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    school_id   UUID NOT NULL REFERENCES schools(id) ON DELETE CASCADE,
    name        VARCHAR(50) NOT NULL,      -- «9А», «Группа математики»
    grade       SMALLINT,                  -- 7, 8, 9... (NULL для кружков)
    year        SMALLINT NOT NULL,         -- Учебный год: 2026
    is_active   BOOLEAN NOT NULL DEFAULT true,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

---

## 3. Пользователи и роли (RBAC)

### 3.1 Роли — через AzGuard (своих таблиц нет)

> [!important] RBAC делегирован пакету AzGuard
> Роли/права edufy **не заводит** собственной таблицей `roles` — их даёт пакет
> `axioma-studio/azguard-core` своими миграциями (`roles`, `model_has_roles`,
> `model_has_scopes`, `az_guard_role_permissions`, `az_direct_grants`; авто-`loadMigrationsFrom`).
> Полное описание — раздел 13 ниже. В edufy-миграциях таблицы `roles` нет.

**7 ролей AzGuard** (имена через дефис, `App\Roles\*`; синхронизация `php artisan guard:sync-roles`):

| Код роли (AzGuard) | Назначение |
|---|---|
| `super-admin` | Суперадминистратор платформы (wildcard; встроенная роль AzGuard) |
| `ministry-officer` | Сотрудник министерства |
| `school-director` | Директор школы |
| `tutor-admin` | Администратор репетиторства (v2) |
| `teacher` | Учитель |
| `parent` | Родитель |
| `student` | Ученик |

> [!note] `users.role` — лёгкий primary-role, не для авторизации
> Колонка `users.role` хранит enum `App\Enums\User\UserRole` (только `user` · `moderator` · `admin`)
> как простой признак для UI/служебной логики. Контроль доступа выполняется **только** через
> AzGuard (`hasPermission` / `hasRole` / scoped-роли), не через эту колонку.

---

### 3.2 `users` — Базовые учётные записи

```sql
CREATE TABLE users (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    email           VARCHAR(255) UNIQUE,              -- NULL для учеников < 10 лет
    phone           VARCHAR(20),
    full_name       VARCHAR(255) NOT NULL,
    birth_date      DATE,
    avatar_url      TEXT,
    locale          VARCHAR(10) NOT NULL DEFAULT 'ru',
    is_active       BOOLEAN NOT NULL DEFAULT true,
    email_verified  BOOLEAN NOT NULL DEFAULT false,
    last_login_at   TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

> [!important] Авторизация
> Хранение паролей, токенов, OAuth — делегировано пакету **[[AzGuard]]** (проект ролевой системы авторизации). Таблица `users` содержит только профильные данные, не учётные.

---

### 3.3 Назначение ролей — таблицы AzGuard (`model_has_roles` / `model_has_scopes`)

> Своей таблицы `user_roles` edufy **не заводит**. Назначение ролей хранит AzGuard:
> глобальные роли — `model_has_roles`, scoped (привязка к школе/классу) — `model_has_scopes`.
> morph-колонки настроены на **uuid** (`config/az-guard.php` → `morph_type=uuid`), т.к. `users` в edufy — UUID.
> Назначение из кода: `assignRole($role)` / `assignScopedRole($role, $school)` (трейты
> `HasAzGuard` + `HasScopedRoles` + `HasDirectGrants` на модели `User`).

**Примеры назначений (концептуально):**

| user | роль (AzGuard) | scope | объект | Смысл |
|:---|:---|:---|:---|:---|
| usr_1 | school-director | school | sch_abc | Директор школы ABC |
| usr_2 | teacher | class | cls_xyz | Учитель в классе XYZ |
| usr_3 | student | school | sch_abc | Ученик школы ABC |
| usr_4 | parent | — | — | Родитель (доступ к ученику — через `idt_parent_links`) |

---

### 3.4 `school_staff` — Сотрудники школы

```sql
CREATE TABLE school_staff (
    id          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id     UUID NOT NULL REFERENCES users(id),
    school_id   UUID NOT NULL REFERENCES schools(id),
    position    VARCHAR(100),   -- «Учитель математики», «Завуч»
    hired_at    DATE,
    fired_at    DATE,
    is_active   BOOLEAN NOT NULL DEFAULT true,
    UNIQUE (user_id, school_id)
);
```

---

### 3.5 `class_subjects` — Привязка учителей к предметам в классе

```sql
CREATE TABLE class_subjects (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    class_id        UUID NOT NULL REFERENCES school_classes(id),
    subject         VARCHAR(50) NOT NULL,   -- mathematics | physics | russian | english
    teacher_id      UUID REFERENCES users(id),   -- NULL = ведёт только ИИ
    ai_enabled      BOOLEAN NOT NULL DEFAULT true,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

---

## 4. Ученики и родители

### 4.1 `student_enrollments` — Зачисление в класс

```sql
CREATE TABLE student_enrollments (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    student_id      UUID NOT NULL REFERENCES users(id),
    class_id        UUID NOT NULL REFERENCES school_classes(id),
    enrolled_at     DATE NOT NULL,
    left_at         DATE,
    is_active       BOOLEAN NOT NULL DEFAULT true,
    UNIQUE (student_id, class_id)
);
```

---

### 4.2 `parent_links` — Связь родитель ↔ ученик

```sql
CREATE TABLE parent_links (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    parent_id       UUID NOT NULL REFERENCES users(id),
    student_id      UUID NOT NULL REFERENCES users(id),
    relation        VARCHAR(50) NOT NULL DEFAULT 'parent',  -- parent | guardian | other
    consent_given   BOOLEAN NOT NULL DEFAULT false,          -- ФЗ-152: согласие на обработку ПД
    consent_at      TIMESTAMPTZ,
    consent_ip      INET,
    is_primary      BOOLEAN NOT NULL DEFAULT true,           -- Основной контакт
    UNIQUE (parent_id, student_id)
);
```

> [!caution] Обязательное поле `consent_given`
> Без `consent_given = true` ИИ-сессии для данного ученика запускаться не должны. Проверяется на уровне бизнес-логики перед каждой сессией.
> `consent_given` — **денормализованный кеш** актуального состояния. Источник истины — таблица `consents` (версии, отзыв, аудит).

---

### 4.3 `consents` — Согласия на обработку ПД (источник истины, ФЗ-152)

```sql
CREATE TABLE consents (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    parent_id       UUID NOT NULL REFERENCES users(id),
    student_id      UUID NOT NULL REFERENCES users(id),
    type            VARCHAR(50) NOT NULL,
        -- pd_processing      — обработка ПД несовершеннолетнего (базовое)
        -- voice_processing   — обработка голоса (биометрия)
        -- camera_notebook    — камера тетради
        -- camera_face        — камера лица (Edge AI, опционально)
        -- marketing          — рассылки (отдельно, never bundled)
    policy_version  VARCHAR(20) NOT NULL,    -- версия текста согласия/политики
    granted         BOOLEAN NOT NULL,
    granted_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    revoked_at      TIMESTAMPTZ,             -- отзыв согласия (новая строка, не UPDATE)
    ip              INET,
    user_agent      TEXT,
    evidence_hash   VARCHAR(64)              -- SHA256 текста формы, который видел родитель
);

CREATE INDEX idx_consents_student ON consents(student_id, type, granted_at DESC);
```

> [!important] Append-only + retention 3 года
> Согласия не редактируются и не удаляются — только добавляются (отзыв = новая запись с `granted = false`). При Right to Erasure (F-CONSENT-3) записи `consents` **сохраняются** минимум 3 года после удаления аккаунта — это правовое основание обработки, его уничтожение лишает компанию защиты при проверке РКН.

---

## 5. Учебный процесс

### 5.1 `student_profiles` — Образовательный профиль ученика

```sql
CREATE TABLE student_profiles (
    student_id              UUID PRIMARY KEY REFERENCES users(id),
    school_id               UUID REFERENCES schools(id),
    grade                   SMALLINT,                    -- Текущий класс
    psychotype_tags         TEXT[],                      -- ['anxious', 'visual', 'analytical']
    motivation_type         VARCHAR(50),                 -- progress_bars | competition | stories
    optimal_session_min     SMALLINT DEFAULT 40,
    peak_hours              SMALLINT[],                  -- [16, 17, 18] — часы дня
    subject_affinity        JSONB,                       -- {"mathematics": 0.8, "physics": 0.4}
    active_methodology      VARCHAR(50),                 -- vygotsky | makarenko | socratic
    profile_confidence      FLOAT DEFAULT 0.0,           -- 0–1, растёт с каждой сессией
    total_sessions          INT DEFAULT 0,
    total_study_minutes     INT DEFAULT 0,
    streak_days             INT DEFAULT 0,
    last_session_at         TIMESTAMPTZ,
    updated_at              TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

---

### 5.2 `knowledge_map` — Карта знаний ученика

```sql
CREATE TABLE knowledge_map (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    student_id      UUID NOT NULL REFERENCES users(id),
    subject         VARCHAR(50) NOT NULL,    -- mathematics
    topic           VARCHAR(100) NOT NULL,   -- quadratic_equations
    subtopic        VARCHAR(100),            -- discriminant
    mastery         FLOAT NOT NULL DEFAULT 0.0,   -- 0.0 – 1.0
    sessions_count  INT DEFAULT 0,
    error_count     INT DEFAULT 0,
    error_patterns  JSONB,                   -- {"arithmetic": 5, "sign_error": 3}
    last_practiced_at TIMESTAMPTZ,
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- UNIQUE с NULL-able subtopic — через функциональный индекс (COALESCE для NULL-able колонки):
CREATE UNIQUE INDEX uq_knowledge_map_topic
    ON knowledge_map (student_id, subject, topic, COALESCE(subtopic, ''));
```

---

### 5.3 `assignments` — Задания (источник условия задачи)

> Закрывает дыру «откуда система знает условие задачи» (BRD F-TASK).

```sql
CREATE TABLE assignments (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    source          VARCHAR(30) NOT NULL,
        -- teacher        — задал учитель через B2B-панель
        -- parent         — задал родитель
        -- textbook_photo — ученик сфотографировал страницу учебника (VLM распознал условие)
        -- ai_generated   — сгенерировано ИИ по карте знаний
    created_by      UUID REFERENCES users(id),
    class_id        UUID REFERENCES school_classes(id),  -- NULL для индивидуальных
    student_id      UUID REFERENCES users(id),           -- NULL если на весь класс
    subject         VARCHAR(50) NOT NULL,
    title           VARCHAR(255),
    description     TEXT NOT NULL,           -- условие задания (распознанный/введённый текст)
    topics          TEXT[],                  -- привязка к темам карты знаний
    due_at          TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

---

### 5.4 `session_tasks` — Задачи внутри сессии

```sql
CREATE TABLE session_tasks (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    session_id      UUID NOT NULL REFERENCES ai_sessions(id),
    assignment_id   UUID REFERENCES assignments(id),     -- NULL для ad-hoc задач
    task_text       TEXT NOT NULL,           -- условие конкретной задачи
    task_source     VARCHAR(30) NOT NULL,    -- assignment | student_photo | student_voice | ai_generated
    status          VARCHAR(20) NOT NULL DEFAULT 'in_progress',
        -- in_progress | solved | abandoned | needs_review
    attempts        SMALLINT DEFAULT 0,
    hints_used      SMALLINT DEFAULT 0,
    started_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    completed_at    TIMESTAMPTZ
);
```

> ИИ обязан **подтвердить понятое условие** перед началом решения («Итак, нужно найти X, верно?») — защита от VLM-ошибки в распознавании условия.

---

## 6. ИИ-сессии

### 6.1 `ai_sessions` — Сессии обучения

```sql
CREATE TABLE ai_sessions (
    id                  UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    student_id          UUID NOT NULL REFERENCES users(id),
    school_id           UUID REFERENCES schools(id),
    class_id            UUID REFERENCES school_classes(id),
    subject             VARCHAR(50) NOT NULL,
    started_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    ended_at            TIMESTAMPTZ,
    duration_sec        INT,                      -- Вычисляется при закрытии
    attention_avg       FLOAT,                    -- Среднее за сессию
    tasks_total         SMALLINT DEFAULT 0,
    tasks_completed     SMALLINT DEFAULT 0,
    hint_requests       SMALLINT DEFAULT 0,
    self_corrections    SMALLINT DEFAULT 0,
    active_methodology  VARCHAR(50),
    llm_model           VARCHAR(100),             -- Какая модель использовалась
    vlm_model           VARCHAR(100),
    stt_provider        VARCHAR(50),
    status              VARCHAR(20) DEFAULT 'active',  -- active | completed | interrupted
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

---

### 6.2 `vlm_analysis_results` — Результаты анализа тетради

```sql
CREATE TABLE vlm_analysis_results (
    id                  UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    session_id          UUID NOT NULL REFERENCES ai_sessions(id),
    triggered_at        TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    trigger_type        VARCHAR(30) NOT NULL,   -- timeout | speech_marker | pause | parent_request
    image_hash          VARCHAR(64),            -- SHA256 скриншота (не сам скриншот!)
    recognized_text     TEXT,
    current_step        TEXT,
    progress_percent    SMALLINT,
    errors              JSONB,                  -- [{step, type, severity, description}]
    hint_type           VARCHAR(20),            -- gentle | direct | question
    pedagogy_tag        VARCHAR(50),
    vlm_confidence      FLOAT,                  -- 0–1
    vlm_latency_ms      INT,
    raw_response        JSONB                   -- Полный ответ модели для отладки
);
```

> [!important] Скриншоты тетради не хранятся
> В БД попадает только `image_hash` (отпечаток для аудита) и результаты анализа. Сами изображения удаляются с сервера сразу после обработки.

---

### 6.3 `crisis_events` — Кризисные события (F-SAFE-1)

> Каждое срабатывание детекции кризиса (суицидальные маркеры, насилие, тяжёлый стресс) фиксируется для аудита, уведомления родителя и ручного ревью.

```sql
CREATE TABLE crisis_events (
    id                  UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    session_id          UUID REFERENCES ai_sessions(id),
    student_id          UUID NOT NULL REFERENCES users(id),
    detected_at         TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    trigger_source      VARCHAR(30) NOT NULL,   -- speech | text | vlm
    category            VARCHAR(50) NOT NULL,   -- self_harm | violence | abuse | severe_distress
    confidence          FLOAT,                  -- 0–1 от классификатора
    transcript_fragment TEXT,                   -- минимально необходимый фрагмент (data minimization)
    action_taken        VARCHAR(50) NOT NULL,   -- session_paused | support_screen_shown | parent_notified
    parent_notified_at  TIMESTAMPTZ,
    reviewed_by         UUID REFERENCES users(id),  -- ручное ревью оператором
    reviewed_at         TIMESTAMPTZ,
    review_verdict      VARCHAR(30),            -- true_positive | false_positive
    notes               TEXT
);

CREATE INDEX idx_crisis_events_unreviewed ON crisis_events(detected_at)
    WHERE reviewed_at IS NULL;
```

> [!caution] SLA ревью
> Каждое кризисное событие проходит ручное ревью ≤ 24 ч. `review_verdict` питает eval-набор детекции ([[Eval_Design]]) — false positive rate нужно снижать, не отключая чувствительность.

---

## 7. События сессии (ClickHouse)

> Высокочастотные события пишутся в **ClickHouse** для быстрой аналитики. PostgreSQL для них не подходит — слишком много вставок.

```sql
-- ClickHouse DDL
CREATE TABLE session_events (
    session_id      UUID,
    student_id      UUID,
    ts              DateTime64(3) DEFAULT now(),
    attention_score Float32,
    gaze_on_screen  UInt8,          -- bool
    is_writing      UInt8,          -- bool
    writing_pause_sec UInt16,
    pose            LowCardinality(String),    -- sitting | standing | absent
    trigger_type    LowCardinality(String),    -- auto | speech | pause | parent
    event_type      LowCardinality(String)     -- attention_update | screenshot_taken | hint_given | answer_correct | answer_wrong
) ENGINE = MergeTree()
ORDER BY (student_id, session_id, ts)
PARTITION BY toYYYYMM(ts)
TTL ts + INTERVAL 2 YEAR;
```

---

## 8. Уведомления и отчёты

### 8.1 `notifications` — Очередь уведомлений

```sql
CREATE TABLE notifications (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id         UUID NOT NULL REFERENCES users(id),
    type            VARCHAR(50) NOT NULL,   -- session_complete | weekly_report | attention_alert
    channel         VARCHAR(20) NOT NULL,   -- push | email | telegram
    title           VARCHAR(255),
    body            TEXT,
    payload         JSONB,
    is_sent         BOOLEAN DEFAULT false,
    sent_at         TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

---

## 9. Финансы и подписки

### 9.1 `subscriptions` — B2C Подписки

```sql
CREATE TABLE subscriptions (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id         UUID NOT NULL REFERENCES users(id),
    plan            VARCHAR(50) NOT NULL,   -- basic | standard | premium | family
    status          VARCHAR(20) NOT NULL DEFAULT 'trial', -- trial | active | paused | cancelled
    trial_ends_at   TIMESTAMPTZ,
    current_period_start TIMESTAMPTZ,
    current_period_end   TIMESTAMPTZ,
    price_rub       INT NOT NULL,
    payment_method  VARCHAR(50),            -- yookassa | tbank
    external_id     VARCHAR(255),           -- ID в платёжной системе
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

### 9.2 `b2b_contracts` — B2B Контракты со школами

```sql
CREATE TABLE b2b_contracts (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    school_id       UUID NOT NULL REFERENCES schools(id),
    plan            VARCHAR(50) NOT NULL,       -- pilot | school | enterprise | white_label
    seats           INT NOT NULL,               -- Кол-во лицензий
    price_per_seat  INT NOT NULL,               -- Рублей в месяц
    start_date      DATE NOT NULL,
    end_date        DATE,
    status          VARCHAR(20) DEFAULT 'active',
    contract_file_url TEXT,                     -- Ссылка на PDF договора
    signed_by       UUID REFERENCES users(id),
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

### 9.3 `invoices` — Счета и платежи

> Была в ER-диаграмме, DDL отсутствовал. Единая таблица для B2C-подписок и B2B-контрактов.

```sql
CREATE TABLE invoices (
    id              UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    subscription_id UUID REFERENCES subscriptions(id),   -- B2C
    contract_id     UUID REFERENCES b2b_contracts(id),   -- B2B
    amount_rub      INT NOT NULL,
    status          VARCHAR(20) NOT NULL DEFAULT 'pending',
        -- pending | paid | failed | refunded
    period_start    DATE,
    period_end      DATE,
    payment_method  VARCHAR(50),             -- yookassa | tbank | invoice_b2b
    external_id     VARCHAR(255),            -- ID платежа в платёжной системе
    paid_at         TIMESTAMPTZ,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CHECK (num_nonnulls(subscription_id, contract_id) = 1)  -- ровно один источник
);
```

---

## 10. Аудит и data retention

### 10.1 `audit_log` — Журнал значимых действий

```sql
CREATE TABLE audit_log (
    id          BIGSERIAL PRIMARY KEY,
    actor_id    UUID REFERENCES users(id),   -- NULL = система
    action      VARCHAR(100) NOT NULL,
        -- consent.granted | consent.revoked | erasure.requested | erasure.completed
        -- crisis.detected | crisis.reviewed | role.granted | session.force_closed
        -- contract.signed | subscription.cancelled
    object_type VARCHAR(50),
    object_id   UUID,
    payload     JSONB,
    ip          INET,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
```

### 10.2 Политика retention (сводная)

| Данные | Срок хранения | Основание |
|:---|:---|:---|
| Скриншоты тетради | ≤ 30 сек (только обработка) | Data minimization |
| Голосовые фрагменты | ≤ 24 ч после транскрипции | ФЗ-152 (биометрия) |
| Видео лица | 0 (не покидает устройство) | Edge AI by design |
| `session_events` (ClickHouse) | 2 года (TTL) | Аналитика |
| `consents`, `audit_log` | ≥ 3 года после удаления аккаунта | Защита при проверке РКН |
| Остальные ПД | До Right to Erasure | F-CONSENT-3 |

**Right to Erasure (F-CONSENT-3, BRD §7.4):** async-задача (`ExecuteErasureJob` → `App\Actions\Erasure\ExecuteErasureAction`, всё под одной транзакцией) выполняет каскад по ученику:

- активные `ai_sessions` ученика переводятся в `interrupted` (FSM-переход `active → interrupted`); сами строки сессий **не удаляются и не зануляются** — нужны для аудита;
- удаляются `student_profiles` (`idt_`), `knowledge_map` (`idt_`), `parent_links` (`idt_`), `student_enrollments` (`idt_`);
- сам `users`-ученик **обезличивается** (имя/email/аватар затёрты, пароль перезаписан невосстановимым хэшем, `remember_token` сброшен) и **мягко удаляется** (SoftDeletes);
- пишется строка `audit_log` с `action = 'erasure.completed'`.

Действие идемпотентно: повторный прогон по уже стёртому/несуществующему ученику — безопасный no-op.

**Не удаляются:** `consents` (`idt_consents`) и `audit_log` — правовое основание обработки и журнал значимых действий (retention ≥ 3 года); финансовые записи (`invoices` — налоговое законодательство, 5 лет).

> [!note] `ai_sessions.student_id` НЕ зануляется
> Колонка `ai_sessions.student_id` объявлена **NOT NULL** + `cascadeOnDelete` (migration `2026_06_17_000460`). Зануление `student_id` при стирании **не реализовано и не требуется**: User удаляется мягко (SoftDeletes), строка остаётся ради ссылочной целостности, а статистика сессий нужна для аудита. Очистка телеметрии вне Postgres (S3-медиа, ClickHouse-партиции по `student_id`) — вне зоны этого Action.

---

## 11. Индексы (критичные для производительности)

```sql
-- Быстрый поиск сессий ученика
CREATE INDEX idx_ai_sessions_student_started ON ai_sessions(student_id, started_at DESC);

-- Карта знаний по ученику и предмету
CREATE INDEX idx_knowledge_map_student_subject ON knowledge_map(student_id, subject);

-- Роли/scoped-доступ — индексы пакета AzGuard (model_has_roles / model_has_scopes), не edufy.

-- Уведомления в очереди
CREATE INDEX idx_notifications_pending ON notifications(user_id, is_sent, created_at)
    WHERE is_sent = false;

-- Зачисления активных учеников
CREATE INDEX idx_enrollments_class_active ON student_enrollments(class_id)
    WHERE is_active = true;

-- Задачи сессии
CREATE INDEX idx_session_tasks_session ON session_tasks(session_id);
CREATE INDEX idx_assignments_student ON assignments(student_id, due_at)
    WHERE student_id IS NOT NULL;
CREATE INDEX idx_assignments_class ON assignments(class_id, due_at)
    WHERE class_id IS NOT NULL;

-- Счета по статусу
CREATE INDEX idx_invoices_pending ON invoices(created_at) WHERE status = 'pending';

-- Аудит по объекту
CREATE INDEX idx_audit_log_object ON audit_log(object_type, object_id, created_at DESC);
```

---

# 12. v2 — Репетиторство, курсы и цифровой контент

Расширение схемы под двухрежимную модель (см. анализы в `_v2_analysis/`). Урок (`lessons`) — новое ядро, ИИ-сессия — подчинённая сущность. Все доменные таблицы — UUID PK (`HasUuids`), имена через `#[Table]`/`getTable()`.

## 12.1 Education (`edu_`) — глобальный справочник · ✅ реализовано

### `edu_methodologies` — педагогические методики
Влияют на поведение ИИ-репетитора (стиль объяснений, подача подсказок, темп, реакция), не на UI.

| Поле | Тип | Прим. |
|---|---|---|
| `id` | UUID PK | |
| `code` | VARCHAR(80) UNIQUE | `vygotsky`, `socratic`, `fgos_2025` |
| `name` · `description` · `author` | — | |
| `scope` | VARCHAR(30) | `MethodologyScope`: global·ministry·regional·school·platform |
| `ministry_id` | UUID → `org_ministries` | nullable |
| `school_id` | UUID → `org_schools` | nullable, FK через ALTER (циклы) |
| `is_active` · timestamps | | |

### `edu_disciplines` — учебные предметы (иерархия)
| Поле | Тип | Прим. |
|---|---|---|
| `id` | UUID PK | |
| `code` | VARCHAR(80) UNIQUE | `mathematics`, `algebra` |
| `name` | — | |
| `parent_id` | UUID → `edu_disciplines` | самоссылка (FK отдельным ALTER) |
| `grade_from` · `grade_to` | SMALLINT | |
| `is_active` · `created_at` | | create-only |

### `edu_materials` — каталог учебных материалов
| Поле | Тип | Прим. |
|---|---|---|
| `id` | UUID PK | |
| `discipline_id` | UUID → `edu_disciplines` | |
| `type` | VARCHAR(30) | `MaterialType`: textbook·workbook·course·supplement·problem_set |
| `title` · `author` · `publisher` · `edition_year` · `grade` | — | |
| `scope` | VARCHAR(20) | `MaterialScope`: global·regional·school·platform |
| `ministry_id` · `region_id` · `school_id` | UUID FK | nullable |
| `is_digitized` | BOOL | |
| `digital_textbook_id` | UUID → `lib_textbooks` | nullable, FK через ALTER (цикл) |
| `is_active` · timestamps | | |

## 12.2 Organization (`org_`) — иерархия · ✅ реализовано (v1-таблицы под префиксом)

- `org_ministries` (=v1 `ministries`) — **+`region_id`** → `org_regions` (вместо строки `region`).
- `org_regions` — **новая**: `code` UNIQUE (ISO `RU-MOW`), `name`, `country`, `ministry_id` (FK через ALTER — цикл с ministries).
- `org_schools` (=v1 `schools`) — **+`region_id`**, **+`program_id`** → `prg_programs`; `type` (`SchoolType`) расширен `tutoring_center`; `plan` (`SchoolPlan`).
- `org_classes` (=v1 `school_classes`) — `school_id`, `name`, `grade`, `year`; create-only. Модель `SchoolClass` (`Class` зарезервировано).

## 12.3 Program (`prg_`) — региональные программы с наследованием · ✅ реализовано

### `prg_programs` (=v1 `regional_programs`)
Наследование: `parent_program_id` (самоссылка) + флаги `inherit_disciplines/materials/methodology` + `override_mode` (`ProgramOverrideMode`: extend·replace), поверх — `prg_overrides`.

| Поле | Тип | Прим. |
|---|---|---|
| `id` | UUID PK | |
| `region_id` | UUID → `org_regions` | |
| `name` · `academic_year` · `grade_from` · `grade_to` | | |
| `default_methodology_id` | UUID → `edu_methodologies` | nullable |
| `ministry_approved` · `approved_at` | | |
| `parent_program_id` | UUID → `prg_programs` | самоссылка (FK через ALTER) |
| `inherit_*` (3×BOOL) · `override_mode` · `is_active` · timestamps | | |

- `prg_disciplines` — junction (program × discipline): `hours_per_week`, `is_mandatory`; UNIQUE `(program_id, discipline_id)`; create-only.
- `prg_materials` — материалы дисциплины программы: `program_discipline_id`, `material_id`, `is_primary`, `override_scope` (`ProgramMaterialOverrideScope`); create-only.
- `prg_overrides` — явные правки наследования: `entity_type` (`OverrideEntityType`), `entity_id` (полиморфно, без FK), `override_action` (`OverrideAction`: add·disable·replace), `replacement_entity_id`, `comment`; create-only.

## 12.4 Library (`lib_`) — цифровые учебники и оцифровка · ✅ реализовано

Принцип: материал должен быть **оцифрован заранее**; рантайм-анализа произвольного учебника нет — только заявка через `lib_digitization_requests` → конвейер.

- `lib_textbooks` (=v1 `digital_textbooks`) — `material_id`, `processing_status`/`vectorization_status` (`ProcessingStatus`), `total_pages`, `processed_pages`, `processing_model`, `*_at`, `source_file_url`, `last_embedded_at`.
- `lib_pages` (=v1 `textbook_pages`) — `digital_textbook_id`, `page_number`, `content_text`, `content_json`/`tasks`/`topics` (jsonb), `section_title`, `has_formulas`/`has_figures`, `confidence_score`; UNIQUE `(digital_textbook_id, page_number)`; create-only.
- `lib_embeddings` (=v1 `material_embeddings`) — **pgvector**: `material_id`, `textbook_page_id`?, `chunk_type` (`ChunkType`), `chunk_ref`, `content_text`, **`embedding vector(1536)`** + HNSW-индекс (`vector_cosine_ops`), `embedding_model`, `language`. Отличие от полиморфной `embeddings` (внешний store): здесь вектор лежит в PostgreSQL.
- `lib_digitization_requests` — `requested_by`→`users`, `discipline_id`, `title`/`author`/`publisher`/`edition_year`, `region_id`?, `uploaded_file_url`, `status` (`DigitizationRequestStatus`), `review_comment`, `processed_material_id`?.
- `lib_digitization_jobs` — `digital_textbook_id`, `job_type` (`DigitizationJobType`), `status` (`DigitizationJobStatus`), `queue_name`, `attempts`, `error_message`, `*_at`; create-only.

> **Зависимости БД**: pgvector требует образа PostgreSQL с расширением (`pgvector/pgvector:pg16`) и миграции `CREATE EXTENSION vector` перед `lib_embeddings`.

## 12.5 Операционный контур · ✅ реализовано

- **Identity (`idt_`)**: `idt_student_profiles` (PK student_id, `active_methodology_id`), `idt_knowledge_map` (`discipline_id` вместо строки; уникальный функциональный индекс с COALESCE(subtopic)), `idt_school_staff`, `idt_class_subjects`, `idt_student_enrollments`, `idt_parent_links` (`consent_given` — кеш), `idt_consents` (append-only, ФЗ-152, ≥3 года). Роли/права — **AzGuard**, не таблицами idt_.
- **Course (`crs_`)**: `crs_courses` (платформенные курсы, `target_weak_topics`, `scope`), `crs_steps` (theory·example·task·test·review), `crs_progress` (unique student+course).
- **Tutoring (`tut_`)**: `tut_registrations` (взрослый-регистрант, `subscription_id`→subscriptions), `tut_students` (ученик + материал/курс + `primary_goal_id`), `tut_schedules` (recurring/one_time → генерируют уроки), `tut_goals` (метрика/прогресс/дедлайн). Цикл students ↔ goals закрыт ALTER-миграцией.
- **Lesson (`lsn_`)**: `lsn_lessons` — **ядро** (school/tutoring; lifecycle scheduled→active→completed/missed/cancelled/interrupted), `lsn_assignments`, `lsn_tasks`, `lsn_media`, `lsn_screenshots`. Цикл lessons ↔ ai_sessions закрыт ALTER-миграцией.
- **AI (`ai_`)**: `ai_sessions` (подчинена уроку: `lesson_id`, `discipline_id`, `methodology_id`, `current_textbook_page`, `textbook_id`), `ai_vlm_results` (только image_hash), `ai_crisis_events` (partial-индекс непроверенных, SLA ≤24ч). Полиморфная `embeddings` (внешний store) — рядом, отдельно от pgvector `lib_embeddings`.
- **Analytics**: `parent_dashboards` (read-model дашборда родителя).
- **ClickHouse**: `lesson_events` (append-only, MergeTree, партиции `toYYYYMM(ts)`, TTL 1 год) — **не** Laravel-миграция.

## 12.6 Изменения существующих v1-таблиц (в v2)

| Таблица | Изменение |
|---|---|
| `org_ministries` | +`region_id` |
| `org_schools` | +`region_id`, +`program_id`; `type` +`tutoring_center` |
| `student_profiles` | `active_methodology_id` → `edu_methodologies` (вместо строки) |
| `knowledge_map` | `discipline_id` → `edu_disciplines` (вместо строки `subject`) |
| `ai_sessions` | +`lesson_id`, +`discipline_id`, +`methodology_id`, +`textbook_id`, +`current_textbook_page` |
| `assignments` | +`course_step_id`, +`material_id`, +`textbook_page_id` |
| роли (AzGuard) | набор ролей расширен: добавлены `parent`, `tutor-admin` (через дефис) — см. §13 |

## 12.7 Решённые открытые вопросы (v2)

| Вопрос | Решение |
|---|---|
| Q-NEW-1 Отдельная `tut_schedules`? | **Да** — recurring/one-time расписание |
| Q-NEW-2 Хранение целей родителя | **Отдельная `tut_goals`** с метрикой/прогрессом |
| Q-NEW-3 Конвейер оцифровки | **Внутренний** (`lib_digitization_jobs`) |
| Q-NEW-4 Наследование программ | **Да** — `parent_program_id` + `prg_overrides` |
| Q-NEW-5 Учебник не оцифрован | **Заявка** `lib_digitization_requests` (не рантайм-фолбэк) |
| Q-NEW-6 Хранение `lesson_events` | **ClickHouse** (MergeTree) |
| Q-NEW-7 Дашборд родителя | **Да** — отдельный модуль/read-model |

---

## 12.8 Хранение данных (дополнение v2 к разделу 10)

| Данные | Срок | Основание |
|--------|------|-----------|
| `lsn_media` (видео экрана/тетради) | ≤ 30 дней (настраивается) | Операционная необходимость |
| `lsn_screenshots` (хеши) | вместе с занятием | Аудит |
| `lesson_events` (диалог, ClickHouse) | ≤ 1 год → анонимизация | Педагогическая аналитика |
| Скриншоты тетради (сами файлы) | ≤ 30 сек после VLM | Data minimization |
| Голос ученика | ≤ 24 ч после транскрипции | Биометрия, ФЗ-152 |
| `lib_pages` | бессрочно (пока материал активен) | Учебный контент |
| `crs_progress`, `tut_students`, `tut_registrations` | до Right to Erasure | ФЗ-152 |
| `idt_consents` | ≥ 3 года после удаления аккаунта | Правовое основание (РКН) |

---

# 13. Доступы — AzGuard (RBAC) · ✅ реализовано (core)

Роли/права — пакет `axioma-studio/azguard-core` (без Filament; UI добавим вместе с Filament).
Свои таблицы ролей не заводим — их даёт AzGuard.

- **Таблицы пакета**: `roles`, `model_has_roles`, `model_has_scopes`, `az_guard_role_permissions`, `az_direct_grants` (миграции авто-loadMigrationsFrom). morph-колонки — **uuid** (`config/az-guard.php` → `morph_type=uuid`), т.к. users в edufy UUID.
- **Панель** `app` ([app/Guards/AppPanelProvider.php](../../app/Guards/AppPanelProvider.php)): каталог прав (`App\Permissions\*`) + классы ролей (`App\Roles\*`).
- **6 enum прав**: Lesson, Course, Student, Tutoring, Dashboard, Content (`#[RoleOnly]` где право только через роль).
- **7 ролей**: `super-admin` (wildcard), `ministry-officer`, `school-director`, `tutor-admin`, `teacher`, `parent`, `student`. Синхронизация: `php artisan guard:sync-roles`.
- **User**: трейты `HasAzGuard` + `HasScopedRoles` + `HasDirectGrants`. `users.role` (enum) остаётся лёгким primary-role, не для авторизации.
- **Scoped-доступ**: учитель/директор привязываются к школе/классу через `assignScopedRole($role, $school)` (`model_has_scopes`); родитель видит ученика через `idt_parent_links`.
- **Проверки**: `$user->hasPermission('app.lessons.create')`, `$user->hasRole('teacher')`, middleware `check.access:app.lessons.create`.
