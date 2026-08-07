---
tags: [edufy, design, domain-pass, social, showcase, safety]
created: 2026-07-07
status: draft
moved-from: plans/EDUFY-2/root/10_design/domains/DP-05_social-showcase.md
---

# DP-05 — Соцсеть (`soc_`) + публичная витрина (`pub_`)

> Доменный проход P3.5 (D18). Авторинг: Fable 5, 2026-07-07. Источники:
> `02_DATA_MODEL.md` §3.6–3.7 (`soc_`/`pub_`); `04_ACCESS_MODEL.md` §3
> (обоснование 11 — витрина вне матрицы), §4 (согласия `social_participation`/
> `media_publication`); `20_research/R-04_school-social.md` («public shell +
> private core», МЭШ/Дневник.ру); `10_design/domains/DP-04_messenger-moderation.md`
> (`mod_`-контракты — общая модерация, кризис-стык `ai_crisis_events` D-1
> переиспользуется, не расширяется заново). Методика — `phases/P3.md` Phase
> Context. Дельты фундамента НЕ вносятся в `02_DATA_MODEL.md` (консолидация
> в P4).

## 0. РЕШЕНИЕ: портфолио ученика — kind поста, не отдельная сущность

**Вердикт: портфолио НЕ отдельная сущность — переиспользуется `soc_posts`
(`kind=achievement`), с одной дельтой: новая nullable-колонка
`about_student_id` (кого касается достижение), отдельная от `author_id`
(кто написал — обычно учитель).**

Обоснование: фундамент уже даёт `kind=achievement` для самого факта
«достижение», но НЕ различает «кто написал» от «о ком пост» — `author_id`
это учитель/классрук (staff), а не сам ученик в большинстве сценариев
(достижение публикует взрослый). Портфолио «к выпуску» — это запрос
`WHERE kind=achievement AND about_student_id=X ORDER BY published_at`,
работающий поперёк всех сообществ (в т.ч. архивных классов прошлых лет —
см. §4.1 инв. 35), а не отдельная таблица с собственным жизненным циклом:
заводить `soc_portfolios`/`soc_achievements` означало бы дублировать
модерацию/консенты/видимость, которые `soc_posts` уже несёт. Отдельная
сущность оправдана была бы, если бы портфолио агрегировало данные ВНЕ
`soc_` (оценки, посещаемость, сертификаты courses) — это НЕ решается здесь
(см. §5 открытый вопрос 4, кандидат P3.9 «на вырост»); в границах прохода
достаточно тонкого расширения.

## 1. Сценарный стресс-тест

| № | Сценарий | Прогон по модели | Находка |
|:-:|:--|:--|:--|
| 1 | Онбординг школы: авто-создание communities | `soc_communities(kind=class, class_id, visibility=members, owner_id=homeroom_staff)` — по одной на каждую строку `org_classes` (учебный год!, DP-02: класс — per-year); `soc_communities(kind=school, visibility=school, owner_id=директор/админ)` — ровно одна на школу (as-is инвариант §3.6). | Без делты. Уточнение: `kind=class` community создаётся ПОВТОРНО на каждый новый учебный год (новая строка `org_classes` → новая community, не переиспользуется старая) — это прямое следствие DP-02 «классы = per-year строки»; явно зафиксировать как процесс, иначе портфолио разбредётся по N обособленных сообществ без общего запроса (закрыто §0 — `about_student_id` не зависит от community). |
| 2 | Пост ученика в сообществе класса (premoderation) | `soc_posts(community_id=class, author_id=student, kind=post, status=draft→…)`; `soc.student_posting` (as-is seed, default `premoderated`) → `status=pending` до одобрения; параллельно, если `soc.ai_moderation_enabled=true`, синхронный AI-prescreen резолвит `moderation_status` (аналог `msg_` инв. 25 DP-04). | Без схемной делты — процесс/инвариант (см. §4.1 инв. 34): нужно явно зафиксировать порядок «AI-prescreen → человек» (тот же паттерн, что `msg_`), иначе `soc.student_posting=free` (AI выключен на уровне школы) не имело бы вообще проверки безопасности. |
| 3 | Достижение (`kind=achievement`) — кто публикует, попадает ли родителю/в портфолио | `soc_posts(kind=achievement, author_id=учитель/классрук, about_student_id=ученик, community_id=class обычно)`. Видимость родителю — через `see: dashboard` матрицы (ACCESS_MODEL §3) + сам пост виден в community, где родитель `observer`. | ДЕЛЬТА (см. §3, D-1: `about_student_id`) — решение §0. Дополнительно: «кто вправе публиковать» — не хардкод (§4.2, `soc.achievement_publish_role`). |
| 4 | Опрос (poll) | `soc_posts(kind=poll, poll jsonb={options, votes?})` — as-is колонка `poll` уже jsonb, голоса можно хранить внутри (опрос — не высокочастотное событие, PG уместен, не ClickHouse-кандидат: агрегат маленький, не телеметрия). | Без делты — as-is `poll jsonb` достаточен для голосования (агрегация на чтении). |
| 5 | Официальная новость школы (`author_id=NULL`) → публикация в `public_page` | `soc_posts(community_id=public_page-community школы, author_id=NULL, kind=news, status)`; `public_page` — ровно одна на школу (as-is инвариант §3.6); рендерится витриной `pub_pages`/сайтом напрямую (as-is §3.7: «новости = soc_posts community kind=public_page»). | Без схемной делты. Инвариант доступа: кто вправе публиковать от имени школы (author_id=NULL) — не «любой сотрудник» (см. §4.1 инв. 33). |
| 6 | **Перенос поста из закрытого контура на витрину** (media_publication-согласие каждого ребёнка на фото!) | Пост из `class`/`school`-community промоутится в `public_page`; депикчеренные несовершеннолетние должны иметь активный `idt_consents(media_publication)` (инвариант 4 фундамента) — фундамент НЕ содержит поля «кто изображён на посте», консент проверить не по чему. | ДЕЛЬТА (см. §3, D-2: `depicted_student_ids`) + ДЕЛЬТА (см. §3, D-3: `source_post_id` — promotion создаёт НОВУЮ строку в `public_page`, не двигает оригинал) + инвариант enforcement-точки §5.4 (см. §4.1 инв. 31/36). Это **самый опасный сценарий прохода** (Implementation Rules). |
| 7 | Клуб/кружок (межклассовое сообщество) | `soc_communities(kind=club, class_id=NULL, join_policy=auto/approval/invite/closed, owner_id)` — участники из разных классов через `soc_community_members`. | Без схемной делты. Развилка «кто вправе создать клуб» (только staff или и ученик-инициатор кружка?) — не в фундаменте, закрывается настройкой (§4.2, `soc.student_created_communities_enabled`). |
| 8 | Выпускники (архивация сообществ) | Класс расформирован (DP-02: `org_classes` не архивируется явно, просто перестаёт быть `academic_year.is_current`) → соответствующая `soc_communities(kind=class)` должна пережить выпуск как ИСТОРИЯ (портфолио §0 читает её посты годами позже), не удаляться. | Без схемной делты — процесс + инвариант (см. §4.1 инв. 35): архивация = `is_active=false`, физическое удаление запрещено (additive-only D3 распространяется и на пользовательский контент, не только структуру); момент архивации — настройка (§4.2, `soc.graduation_archive_mode`). |
| 9 | Заявка с витрины (`pub_enrollment_requests` → воронка школы) | `pub_enrollment_requests(site_id, school_id, parent_name, phone, child_grade, status=new)` — as-is таблица уже покрывает лидген буквально; школа обрабатывает через `status` (new→contacted→enrolled/rejected). | Без делты. Открытый вопрос (не блокирует): кто уведомляется о новой заявке — принадлежит `ntf_` (P3.8), не решается здесь (см. §5, п.2). |
| 10 | Кастомный домен/тема витрины | `pub_sites(custom_domain, theme, settings jsonb)` — as-is колонки достаточны; верификация владения доменом (DNS TXT) — процесс вне схемы. | Без делты. Открытый вопрос реализации (не архитектурный) — см. §5, п.1. |
| 11 | AI-черновик новости (`school_copilot`) | `soc_posts(kind=news, ai_task_id→ai_tasks, status=draft)` — as-is колонка `ai_task_id` уже предусмотрена именно для этого (комментарий схемы «AI-черновик новости»). Публикация — только человеком (тот же принцип, что `jrn_marks`/D13, применённый к контенту). | Без схемной делты — инвариант (см. §4.1 инв. 34-продолжение): пост с `ai_task_id IS NOT NULL` не может перейти в `published` без явного действия человека (`status`-переход `pending→published`, никогда автоматически агентом). |

**Итог стресс-теста:** 11 сценариев прогнаны (≥10 ✅, переток закрытое→
публичное с согласиями — сценарий 6, обязателен ✅). Решение по портфолио
зафиксировано (§0). 3 схемные дельты (D-1 `about_student_id`, D-2
`depicted_student_ids`, D-3 `source_post_id`) + 1 seed-дельта (D-4, 5
ключей). 8 новых инвариантов (31–38). Противоречий фундаменту не найдено —
все находки укладываются как углубление/уточнение (Phase Context методика);
кризис-стык (`ai_crisis_events`) переиспользует полиморфный указатель D-1
DP-04 (`source_type=soc_posts/soc_comments`) без новой схемной дельты — тот
указатель уже общий для `msg_`/`soc_` по конструкции DP-04.

## 2. Процессы

### 2.1 FSM: `soc_posts.status` (жизненный цикл поста)

```mermaid
stateDiagram-v2
  [*] --> draft: автор создаёт (student/staff/AI-агент via ai_task_id)
  draft --> pending: требует ревью\n(soc.student_posting=premoderated И author=student)\nИЛИ ai_task_id IS NOT NULL (AI-черновик)\nИЛИ promotion в public_page (сценарий 6, ВСЕГДА)
  draft --> published: не требует ревью\n(author=staff, soc.student_posting не гейтит,\nmoderation_status∈{ok,flagged})
  pending --> published: человек одобряет\n(+ для promotion: ВСЕ depicted_student_ids\nимеют активный media_publication, иначе блок)
  pending --> removed: человек отклоняет (draft отброшен)
  published --> hidden: mod_reports resolution=content_hidden\n(жалоба/AI-эскалация, mod_-контракт DP-04)
  published --> removed: автор удаляет (soft, статус — не отдельная deleted_at колонка)
  hidden --> published: апелляция удовлетворена (resolution пересмотрен)
```

Комментарий счётчика: `status` — контур авторства/публикации;
`moderation_status` (as-is enum `ok/pending/flagged`, без `hidden` —
хватает трёх, т.к. `status=hidden` уже несёт финальное состояние скрытия,
в отличие от `msg_messages`, где `moderation_status` — единственный носитель
verdict'а) — контур AI-prescreen verdict'а, резолвится синхронно ДО
перехода `draft→{pending|published}` (инв. 34, тот же паттерн, что
`msg_` инв. 25 DP-04). Комбинация: verdict `pending`/`hidden`-эквивалент
(`queue_to_human`/`hard_block`) форсирует `status=pending` независимо от
`soc.student_posting`.

### 2.2 Sequence: переток «закрытое → публичное» (promotion, сценарий 6)

1. Сотрудник школы (роль по `soc.showcase_promotion_role`, §4.2) выбирает
   опубликованный пост из `class`/`school`/`club`-community для показа на
   витрине.
2. Сервис читает/требует заполнения `depicted_student_ids` исходного поста
   (если пусто — сотрудник обязан явно указать, кто из несовершеннолетних
   изображён, ИЛИ подтвердить «на медиа нет узнаваемых детей» — UI-деталь,
   не схема).
3. Для каждого `id` в `depicted_student_ids` (и для `about_student_id`,
   если пост `kind=achievement`) сервис проверяет действующий
   `idt_consents(type=media_publication)`; отсутствие хотя бы одного —
   **hard block**, promotion не создаётся (инв. 31).
4. При успехе — создаётся НОВАЯ строка `soc_posts(community_id=public_page
   школы, source_post_id=оригинал.id, author_id=NULL или инициатор,
   status=pending — ВСЕГДА, независимо от verdict'а, инв. 36)`.
5. AI-prescreen прогоняется повторно для публичной копии (риск-профиль
   публичного контента выше — сообщение допустимое в закрытом классе может
   требовать иного порога на публике; вместо отдельных публичных порогов
   (не решается здесь, YAGNI) — просто ВСЕГДА требуем финальное
   человеческое подтверждение, см. инв. 36).
6. Человек (та же роль `soc.showcase_promotion_role`) подтверждает
   `pending→published` — витрина (`pub_pages`, рендерящая `soc_posts` из
   `public_page`-community) отражает пост.

### 2.3 Кризис-стык (переиспользование DP-04 D-1)

`ai_crisis_events(source_type=soc_posts|soc_comments, source_id=...)` —
та же полиморфная точка входа, что и `msg_` (DP-04 §2.3), без новой
дельты: агент `moderation`/`crisis` может распознать риск-сигнал в
комментарии/посте (буллинг, самоповреждение) независимо от verdict'а
доставки, событие создаётся тем же контрактом (владение механикой —
P3.6). Формализуется здесь только точка ИСПОЛЬЗОВАНИЯ, не новая структура.

## 3. Дельта к 02_DATA_MODEL

| # | Таблица | Изменение | Зачем | Тип |
|:-:|:--|:--|:--|:--|
| D-1 | `soc_posts` | `+about_student_id uuid? → users` | Решение §0: портфолио — `kind=achievement` посты «о ком», не «кем написан» (`author_id` — обычно staff). Запрос портфолио к выпуску — `WHERE kind=achievement AND about_student_id=X`. | additive nullable |
| D-2 | `soc_posts` | `+depicted_student_ids jsonb?` (массив `user_id` несовершеннолетних, узнаваемых на медиа поста) | Сценарий 6: без поля не по чему проверять инвариант 4 фундамента (`media_publication`) при promotion в public — консент-гейт был бы декларативным, не enforce-ируемым. | additive nullable |
| D-3 | `soc_posts` | `+source_post_id uuid? → soc_posts` (self-FK) | Сценарий 6: promotion создаёт НОВУЮ строку в `public_page`-community (не двигает оригинал — иначе меняется аудитория/модерация уже существующего поста задним числом, ломая историю комментариев закрытого контура); `source_post_id` — traceability «публичная копия ↔ оригинал». | additive nullable |
| D-4 | `set_definitions` (seed) | 5 новых ключей категории `social` (см. §4.2) | Сценарии 3/6/7/8 — закрывают развилки «кто публикует достижение», «кто промоутит на витрину», «кто создаёт клубы», «когда архивируется класс» настройками с дефолтом (D16), не хардкодом. | seed-данные, без структурных изменений `set_definitions`/`set_values` |

Схема `soc_communities`/`soc_community_members`/`soc_comments`/`soc_reactions`/
`pub_sites`/`pub_pages`/`pub_enrollment_requests` — структурных делт сверх
D-1..D-3 не требуется: сценарии 1, 2, 4, 5, 7, 8, 9, 10, 11 закрываются
процессом/инвариантом на as-is колонках (тот же принцип YAGNI, что DP-02
сценарий 10 / DP-03 сценарии 12–14 / DP-04 сценарии 1,3,4,6,7,9,10,11).

## 4. Инварианты и настройки

### 4.1 Новые инварианты (нумерация продолжает `02_DATA_MODEL.md §5` + DP-01 (9–12) + DP-02 (13–18) + DP-03 (19–24) + DP-04 (25–30), консолидация в P4)

31. **Enforcement-точка инварианта 4 фундамента** (несовершеннолетний в
    `visibility=public` только при `media_publication`): проверяется сервисом
    publish/promotion В МОМЕНТ перехода `soc_posts.status → published` ВНУТРИ
    community с `visibility=public`, для каждого `id` в `depicted_student_ids`
    (D-2) И для `about_student_id` (D-1), если `kind=achievement`; отсутствие
    хотя бы одного активного консента — hard block перехода (не soft-warning).
32. `soc_posts.about_student_id` (D-1) заполняется только если целевой
    ученик имеет активное (или историческое на дату поста) членство
    `idt_student_enrollments` в той же школе, что и community поста —
    достижение не может быть привязано к ученику вне контекста школы.
33. `soc_posts.author_id=NULL` (official-контент) допустим ТОЛЬКО в
    community `kind∈{school, public_page}` и только действием сотрудника с
    permission-грантом уровня admin/director/methodist (AzGuard,
    `04_ACCESS_MODEL.md` §2) — student/parent никогда не публикуют
    official-контент от имени школы.
34. Синхронный AI-prescreen (агент `moderation`, при `soc.ai_moderation_enabled
    =true`) резолвит `moderation_status` ДО перехода `draft→{pending|
    published}` — тот же паттерн атомарности, что инв. 25 DP-04 (`msg_`);
    verdict, эквивалентный `queue_to_human`/`hard_block`, форсирует
    `status=pending` и атомарно создаёт `mod_reports` (переиспользование
    механизма DP-04 инв. 26, не новая структура). Пост с `ai_task_id IS NOT
    NULL` (AI-черновик, сценарий 11) ДОПОЛНИТЕЛЬНО не может перейти в
    `published` без явного действия человека — автономная публикация
    агентом запрещена независимо от verdict'а (аналог D13 применительно к
    контенту, не только к оценке).
35. `soc_communities(kind=class)` архивируется (`is_active=false`) не ранее
    завершения `academic_year` соответствующего класса (материализация
    DP-02) и НИКОГДА не удаляется физически — история постов/достижений
    (портфолио, §0) остаётся запрашиваемой независимо от `is_active`
    community; additive-only (D3) распространяется и на пользовательский
    контент, не только на структуру таблиц.
36. Promotion поста в `public_page`-community (D-3) ВСЕГДА создаёт
    `status=pending` (никогда сразу `published`), независимо от verdict'а
    повторного AI-prescreen — публикация на витрине требует явного
    человеческого подтверждения в любом случае (более строгий дефолт для
    самой опасной границы прохода, не настройка).
37. Членство (`soc_community_members`) несовершеннолетнего в community
    `kind∈{club, subject}` (НЕ `class`/`school` — те auto-created, базовый
    доступ, не «социальная фича») требует активного `idt_consents
    (social_participation)`; отсутствие — заявка (`status=pending`) не
    может перейти в `active` до согласия.
38. `soc_reactions`/`soc_comments` наследуют `moderation_status`-контракт
    родителя (пост скрыт `published→hidden` — реакции/комментарии
    визуально скрываются вместе с постом, без отдельного enforcement на
    уровне каждой реакции — flag на посте достаточен, комментарии несут
    свой собственный `status` только для персональной модерации
    отдельного комментария, независимой от родителя).

### 4.2 Новые настройки `set_` (пополнение `02_DATA_MODEL.md §3.12`, счётчик: **5 новых ключей**, категория `social`)

| key | тип | дефолт | уровни | закрывает |
|:--|:--|:--|:--|:--|
| `soc.achievement_publish_role` | enum(`teacher_of_student`/`homeroom_only`/`any_staff`) | `teacher_of_student` | school | сценарий 3 — кто вправе публиковать достижение (по умолчанию — любой учитель, ведущий предмет/класс ученика, verified через `idt_class_subjects`) |
| `soc.showcase_promotion_role` | enum(`admin_only`/`any_staff`) | `admin_only` | school | сценарий 6 — кто вправе инициировать promotion поста на витрину (самая опасная граница — узкий дефолт) |
| `soc.student_created_communities_enabled` | bool | `false` | school | сценарий 7 — может ли ученик сам создать `kind=club` (по умолчанию нет — клубы заводит staff) |
| `soc.club_default_join_policy` | enum(`auto`/`approval`/`invite`) | `approval` | school | сценарий 7 — дефолтная политика вступления для новых `kind=club` community, если создатель не указал явно |
| `soc.graduation_archive_mode` | enum(`auto_on_year_end`/`manual`) | `auto_on_year_end` | school | сценарий 8 — момент архивации `kind=class` community (автоматически по завершении `academic_year` или вручную администратором) |

## 5. Открытые вопросы

1. **Верификация владения кастомным доменом витрины** (DNS TXT-запись,
   процесс подтверждения) — реализационный вопрос, не архитектурный;
   `pub_sites.custom_domain` уже unique-колонка, процесс верификации не
   блокирует схему.
2. **Получатели уведомлений о новой заявке `pub_enrollment_requests`**
   (admin/director, конфигурируемо?) — принадлежит домену `ntf_`
   (категория уведомлений «enrollment» отсутствует в текущем `ntf_
   preferences.category` seed-списке) — адресат P3.8 (Сквозные), не
   решается здесь.
3. **Retention контента `soc_`/`pub_` несовершеннолетних** (сколько хранить
   посты/достижения/фото после отчисления или отзыва `media_publication`)
   — тот же юр-пакет, что retention `msg_`/оценок/диспутов (DP-03 §5 п.2,
   DP-04 §5 п.3, ACCESS_MODEL §6 п.4) — собирается P3.8.
4. **Портфолио «на вырост»** — текущее решение (§0) агрегирует только
   `soc_`-контент (`kind=achievement`); полноценное портфолио к выпуску
   (оценки/сертификаты courses/отзывы) агрегировало бы данные ВНЕ `soc_` —
   capability-кандидат P3.9 («на вырост»), не решается в границах прохода
   (Scope Excluded).
5. **FlexCMS-синергия конструктора витрины** (`pub_pages.blocks` — сейчас
   тонкий jsonb-контракт, без UI) — synergy-заметка, не втягивать
   реализацию (D8, зафиксировать в P3.9).

## Completion

Сценариев: 11 (≥10 ✅, переток закрытое→публичное с согласиями — сценарий
6, обязателен ✅). Решение по портфолио (§0) зафиксировано: `kind=achievement`
+ `about_student_id`, не отдельная сущность ✅. FSM `soc_posts.status`
присутствует ✅, enforcement-точка инварианта §5.4 фундамента названа явно
(инв. 31) ✅. Дельта-секция: 3 additive (`about_student_id`,
`depicted_student_ids`, `source_post_id`) + 1 seed (D-4, 5 ключей) ✅.
8 новых инвариантов (31–38), 5 новых `set_`-ключей категории `social`.
Кризис-стык переиспользует полиморфный указатель D-1 DP-04 без новой
дельты. Противоречий фундаменту не найдено — все находки укладываются как
углубление/уточнение (Phase Context методика).
