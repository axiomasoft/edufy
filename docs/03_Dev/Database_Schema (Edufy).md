---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - database
  - schema
  - postgresql
  - architecture
created: 2026-05-30
updated: 2026-06-10
---

# 🗄️ Схема базы данных

> [!info] Связанные документы
> ← [[Архитектура и стек]] | → [[Аналитика ученика]] | → [[Открытые вопросы (Edufy)]]

> [!note] Технологический стек БД
> **PostgreSQL 16** — основная OLTP БД (профили, сессии, иерархия организаций)
> **ClickHouse** — аналитическая БД (события сессий, потоковые логи)
> **Redis** — кеш и pub/sub (очереди событий, состояние сессии)

---

## 1. ER-диаграмма (общая схема)

```mermaid
erDiagram
    ministries ||--o{ schools : "управляет"
    schools ||--o{ school_classes : "имеет"
    schools ||--o{ school_staff : "содержит"
    school_classes ||--o{ student_enrollments : "включает"
    school_classes ||--o{ class_subjects : "ведёт"

    users ||--o{ user_roles : "имеет"
    roles ||--o{ user_roles : "назначена"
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

### 3.1 `roles` — Роли системы

```sql
CREATE TABLE roles (
    id          SMALLSERIAL PRIMARY KEY,
    code        VARCHAR(50) UNIQUE NOT NULL,  -- super_admin | ministry_officer | school_director | teacher | student | parent
    name        VARCHAR(100) NOT NULL,
    description TEXT
);

-- Начальные данные
INSERT INTO roles (code, name) VALUES
    ('super_admin',        'Суперадминистратор платформы'),
    ('ministry_officer',   'Сотрудник министерства'),
    ('school_director',    'Директор школы'),
    ('teacher',            'Учитель'),
    ('student',            'Ученик'),
    ('parent',             'Родитель');
```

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

### 3.3 `user_roles` — Назначение ролей

```sql
CREATE TABLE user_roles (
    user_id     UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    role_id     SMALLINT NOT NULL REFERENCES roles(id),
    scope_type  VARCHAR(50),   -- school | class | ministry | platform
    scope_id    UUID,          -- ID объекта (школы, класса...) или NULL для глобальных ролей
    granted_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    granted_by  UUID REFERENCES users(id)
);

-- PostgreSQL не допускает выражения в PRIMARY KEY —
-- уникальность с NULL-able scope_id обеспечивается функциональным индексом:
CREATE UNIQUE INDEX uq_user_roles_scope
    ON user_roles (user_id, role_id,
                   COALESCE(scope_id, '00000000-0000-0000-0000-000000000000'::uuid));
```

**Примеры записей:**

| user_id | role | scope_type | scope_id | Смысл |
|:---|:---|:---|:---|:---|
| usr_1 | school_director | school | sch_abc | Директор школы ABC |
| usr_2 | teacher | class | cls_xyz | Учитель в классе XYZ |
| usr_3 | student | school | sch_abc | Ученик школы ABC |
| usr_4 | parent | — | — | Родитель (нет привязки к школе) |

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

-- UNIQUE с NULL-able subtopic — через функциональный индекс (аналогично user_roles):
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

**Right to Erasure (F-CONSENT-3):** async-задача каскадно удаляет/анонимизирует `users`, `student_profiles`, `knowledge_map`, `ai_sessions` (анонимизация student_id), ClickHouse-партиции по student_id. **Не удаляются:** `consents`, `audit_log`, финансовые записи (`invoices` — налоговое законодательство, 5 лет).

---

## 11. Индексы (критичные для производительности)

```sql
-- Быстрый поиск сессий ученика
CREATE INDEX idx_ai_sessions_student_started ON ai_sessions(student_id, started_at DESC);

-- Карта знаний по ученику и предмету
CREATE INDEX idx_knowledge_map_student_subject ON knowledge_map(student_id, subject);

-- Роли пользователя в контексте
CREATE INDEX idx_user_roles_user ON user_roles(user_id);
CREATE INDEX idx_user_roles_scope ON user_roles(scope_type, scope_id);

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
