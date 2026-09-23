---
tags: [edufy, design, sockit, consumption, privacy, social]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P4.1
contract: sockit.privacy-scopes v1.1 (бамп P4.3 — D16/D17 SOCKIT)
moved-from: plans/EDUFY-2/root/10_design/16_SOCKIT_CONSUMPTION.md
---

# 16 — Спека потребления SocKit (посты/ленты/группы/privacy-scopes)

> Item P4.1 (EDUFY-2). Авторинг: Fable 5, 2026-07-11. Edufy — первый потребитель
> пакета SocKit (D4; вердикт build-new — ECOSYSTEM P5.3). Документ ре-маппит
> доменный проход DP-05 (`root/10_design/domains/DP-05_social-showcase.md`,
> авторился 2026-07-07 — ДО заморозки контрактов SocKit 2026-07-10) на
> контрактные поверхности SocKit. Источники: `05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts/
> contract-privacy-scopes.md` v1.1 + `privacy-scopes.schema.json` (read-only,
> замороженные); `05-Projects/03-Packages/SocKit/plans/SOCKIT/plan.md` §1–§2, D1–D15; `root/delta-schema-v2.md`
> (P2.5 — identity, министерский контур); `04_ACCESS_MODEL.md` §0, §3–§4;
> `02_DATA_MODEL.md` §3.6–3.7; `20_research/R-04_school-social.md`.
> Контракты SocKit здесь НЕ правятся: несоответствия — в §10 (gap-кандидаты,
> вход P4.3). Кода нет (D3); DDL-наброски — только host-side таблицы Edufy.

## 0. Вердикты-резюме

1. **Одна соцсеть, не две.** Собственная `soc_`-схема DP-05 (5 таблиц §3.6
   канона) в реализацию НЕ идёт — контент/членство/видимость несёт SocKit.
   Host-side остаются: доменная надстройка над постами (`soc_post_meta`, §5.2),
   опросы (§5.3), витрина `pub_*` as-is, конфиг-проекция `set_`-ключей.
2. **Tenant = платформа Edufy (один tenant), не школа.** Школа — уровень
   контура ВНУТРИ tenant'а, не граница tenant'а (§1.1).
3. **Contour-реестр Edufy: `contour_levels = [class, school]`** (от узкого к
   широкому). Клуб и предмет — НЕ уровни контура (это `group`-скоуп);
   `platform`/`public` — самостоятельные скоупы контракта, в реестр не входят (§2).
4. **Министерство — вне соц-поверхностей** (подтверждение P2.2, не пересмотр):
   `ministry` НЕ входит в `contour_levels`, чиновник не резолвится в актора
   SocKit (§2.2). Анализ обратного не показал — эскалации нет.
5. **Private-by-default несовершеннолетних** выражается штатным механизмом
   контракта (`minor_default_scope`/`minor_max_scope` per-surface floor, §3) —
   параллельный механизм не изобретается.
6. **Скоупы `followers`/`circles` в школьном контуре Edufy v1 не включаются**
   (конфиг `allowed_scopes`, не gap): персональный соц-граф чужд
   институциональной модели школы — ни один донор R-04 (Сферум/ClassDojo/
   Seesaw/Remind) follower-механики в K-12 не несёт.
7. Найдено **5 gap-кандидатов** (§10) — все кандидаты на минорные
   уточнения/верификацию, мажорных несовместимостей нет; вердикт D4
   (потребление SocKit) подтверждён.

## 1. Резолюция tenant / actor (multi-school identity P2)

### 1.1 TenantResolver: tenant = инсталляция Edufy (платформа)

**Вердикт: гранулярность tenant — платформа целиком, одна запись tenant'а на
инсталляцию Edufy. Школа tenant'ом НЕ является.**

Обоснование (все три довода независимо достаточны):

1. **Сам контракт так размечает Edufy.** Пример реестра контуров в контракте
   §1: «пример Edufy: `class → school → platform → public`» — школа стоит
   ВНУТРИ иерархии контуров tenant'а. При tenant=школа скоуп `platform`
   («все аутентифицированные акторы tenant'а», контракт §1) означал бы «вся
   школа» — и семантика примера контракта разрушилась бы.
2. **Multi-school identity P2 (delta-schema §6, инв. 74/77).** Человек — один
   `users`-аккаунт с N членствами в N школах; карта знаний и портфолио —
   person-level (инв. 77). Tenant=школа раскалывает одного человека на N
   акторов SocKit: лента ребёнка из двух школ, портфолио к выпуску поперёк
   лет и школ (DP-05 §0), родитель с детьми в разных школах — всё это
   потребовало бы кросс-tenant агрегации, которую пакет by design не даёт.
   Это воспроизводило бы ровно ту 1:1-привязку «человек↔школа», которую P2
   снял (§A т.5).
3. **Школьная автономия конфига не теряется.** Floor-конфиг контракта — «per
   tenant/поверхность» (schema `PolicyFloor.description`): ужесточение на
   уровне школы выражается per-surface floor'ами поверхностей этой школы
   (§3.2), tenant-граница для этого не нужна.

Host-адаптер `TenantResolver` Edufy возвращает константный tenant инсталляции.
Мульти-инсталляции (если появятся) — каждая со своим tenant'ом; кросс-инсталляционных
сценариев волна не несёт.

### 1.2 ActorResolver: users → актор SocKit, 1:1

- **Актор = `users.id`** (person-level), НЕ членство: один человек — один
  актор независимо от числа школ (следствие §1.1 и инв. 74). Роли/контексты
  актора SocKit не хранит — принадлежность к контурам резолвится host-side
  (§1.3).
- **`age_band`** (enum контракта `child/teen/adult/unknown` — НЕ дата
  рождения, SOCKIT D12) резолвится Edufy из identity-слоя: дата рождения
  профиля → полоса. Правило Edufy: актор без резолвимой полосы получает
  `unknown`, и floor-политика Edufy трактует `unknown` как несовершеннолетнего
  (применяет `minor_*`) — это ужесточение платформенного минимума, floor-правилом
  контракта §3 разрешено. Ученики по построению всегда получают `child`/`teen`
  (дата рождения обязательна при зачислении — as-is identity).
- **Институциональное авторство** (official-посты школы, DP-05 сценарий 5,
  `author_id=NULL` в старой `soc_`-схеме): в SocKit пост без актора
  невыразим — Edufy заводит **сервис-актора школы** («Школа N, официально»),
  которого ActorResolver резолвит для действий «от имени школы»; право
  действовать этим актором — permission-грант admin/director/methodist
  (ACCESS_MODEL §2, инв. 33 — носитель переезжает в host-гейт перед вызовом
  SocKit API). Кандидат на верификацию — §10 GC-4.
- **Чиновник министерства актором не становится** — §2.2.
- **AI-агент актором не становится**: у агентов нет публикационного пути в
  SocKit вообще (enforcement инв. 34, §8) — черновики живут host-side до
  человеческого действия.

### 1.3 Резолюция принадлежности к контуру (host-семантика уровней)

Контракт §1: «Ядро НЕ знает семантики уровней — только порядок „уже/шире"».
Значит, аудиторию уровня определяет Edufy. Канон аудиторий:

| Уровень | Аудитория (host-правило) | Источник истины |
|:--|:--|:--|
| `class` (контур поверхности класса) | активные ученики класса (`idt_student_enrollments`) + преподающие в классе (`idt_class_subjects` + homeroom `org_classes.homeroom_staff_id`) + родители учеников класса (`idt_parent_links` — режим observer, DP-05/ACCESS §3) | оба зерна членства P2 (delta-schema §3.1) |
| `school` (контур поверхности школы) | все активные члены школы: ученики (`idt_school_enrollments` status=active/academic_leave), staff (`idt_school_staff`), родители через детей школы | школьное зерно (инв. 91–92) |

- **Архив/выпускники (DP-05 сценарий 8, инв. 35):** для деактивированной
  поверхности класса аудитория контура включает **исторических** членов
  (закрытые enrollment-строки этого класса) — читаемость портфолио годами
  позже. Это host-семантика уровня, ядру безразлична; снапшотная сторона —
  §10 GC-3.
- Контракт §4 явно вменяет хосту «резолвит tenant/актора (host-адаптеры)»,
  но резолвер контурной принадлежности как host-обязанность не назван —
  §10 GC-1.

## 2. Contour-реестр Edufy

### 2.1 Реестр

Реестр контуров Edufy: **`contour_levels = ["class", "school"]`** (от УЗКОГО
к ШИРОКОМУ, по schema-описанию поля). Носитель реестра — tenant-дефолтный
PolicyFloor (полный, schema-валидный; per-surface floors — §3.2):

```json
{
  "allowed_scopes": ["contour", "group", "direct"],
  "default_scope": "contour",
  "max_scope": "contour",
  "minor_max_scope": "contour",
  "minor_default_scope": "contour",
  "contour_levels": ["class", "school"]
}
```

Обоснование границ реестра:

- **`class`, `school`** — институциональные контуры с внешне-заданным
  членством (enrollment/staff/parent_link), ровно то, что контракт называет
  «институциональным контуром поверхности».
- **Клуб/кружок — НЕ уровень контура**, а `group`-скоуп (`sockit_groups`):
  членство в клубе — opt-in с join_policy (DP-05 сценарий 7, DP-11), а не
  институциональная принадлежность; уровни реестра упорядочены «уже/шире»,
  клуб же поперечен классам и школам (внешкольные клубы `school_id=NULL`,
  delta-schema №5) и в линейную иерархию не встраивается.
- **Предметное сообщество — тоже `group`** (та же логика поперечности).
- **`platform` и `public`** — самостоятельные скоупы словаря контракта §1,
  в реестр contour_levels не входят (реестр — только уровни скоупа `contour`).
  Фраза контракта «пример Edufy: class → school → platform → public» описывает
  ПОЛНЫЙ порядок «уже/шире» иерархии, машинный реестр по schema — `[class, school]`.

### 2.2 Вердикт по министерскому контуру

**`ministry` в реестр contour_levels НЕ входит; министерство не участвует в
соц-поверхностях ни в какой роли.** Обоснование:

- Инв. 81 (delta-schema §2): роль чиновника — read-only буквально, только
  `gov.*.view`; соц-лента — не gov-витрина.
- Инв. 80/82: гос-контур изолирован; министерские витрины не содержат PII
  несовершеннолетних — а любая соц-поверхность школы структурно содержит
  UGC/PII детей.
- Уровень `ministry` в реестре означал бы скоуп «виден всем школам
  юрисдикции» — сценария-потребности не существует (§C т.9: мин-ву нужна
  статистика, не контент).

**Enforcement-точки (host-side):** (а) ActorResolver не выдаёт актора SocKit
для министерского контекста (`idt_ministry_staff` не порождает соц-членств);
(б) соц-роуты/поверхности не монтируются в gov-панель — чиновник до
query-scope API SocKit не дотягивается. Скоуп `platform` при этом безопасен:
«все аутентифицированные акторы tenant'а» = множество РЕЗОЛВНУТЫХ акторов,
куда чиновник не попадает by construction.

Анализ обратного (нужда мин-ва в соц-поверхностях) не подтвердился —
предпосылка P2.2 не меняется, эскалация не требуется.

## 3. Floor-конфиг Edufy (per-tenant + per-surface)

### 3.1 Двухступенчатая проекция

Контракт §3 — floor «per-tenant, поверх дефолтов пакета», schema —
«per-tenant/поверхность». Edufy проецирует политику в две ступени, каждая
только УЖЕСТОЧАЕТ предыдущую (floor-правило контракта §3):

1. **Платформенный минимум Edufy (tenant-уровень)** — таблица §3.2, строка
   «tenant-дефолт». Задаёт самое широкое допустимое.
2. **Школьные настройки** (`set_`-ключи категории `social`, DP-05 §4.2 —
   остаются host-side) проецируются в **per-surface floors** поверхностей
   этой школы. Прямого редактирования floor'ов школе не даётся — только
   через типизированные `set_`-ключи (меньше свободы = меньше ошибок
   конфигурации; согласуется с D10 плана про enforcement-точки).

Нормализация on-save (контракт §3) — серверная, обходу клиентом не подлежит;
Edufy-UI обязан показывать ПРИМЕНЁННЫЙ дескриптор из ответа API (понижение —
не ошибка).

### 3.2 Матрица floor'ов по поверхностям

| Поверхность (host_type) | allowed_scopes | default_scope | max_scope | minor_max | minor_default | contour_levels |
|:--|:--|:--|:--|:--|:--|:--|
| tenant-дефолт (минимум Edufy) | contour, group, direct | contour | contour | contour | contour | [class, school] |
| `class_community` (сообщество класса) | contour, direct | contour | contour | contour | contour | [class] |
| `school_community` (сообщество школы) | contour, direct | contour | contour | contour | contour | [school] |
| `club` / `subject` (группа) | group, direct | group | group | group | group | — (нет contour) |
| `school_public` (публичная страница школы) | public | public | public | direct¹ | direct¹ | — |
| `platform_announcements` (официоз платформы) | platform, public | platform | public | direct¹ | direct¹ | — |

¹ Несовершеннолетний на публичных/платформенных поверхностях не публикует
вовсе: floor не имеет значения «запрещено публиковать», поэтому авторство
гейтится host-side (право постить на поверхность — permission-гейт до вызова
SocKit API: `school_public` — только сервис-актор школы, инв. 33), а
`minor_* = direct` — страховочное дно на случай ошибки гейта: даже
проскочивший пост нормализуется до «только явные адресаты», наружу не
выйдет. Двойной рубеж, не дублирующий механизм.

Пример floor'а поверхности класса (сверен с `privacy-scopes.schema.json`,
`PolicyFloor`: required `allowed_scopes`/`default_scope`/`max_scope`
присутствуют, `additionalProperties:false` соблюдён):

```json
{
  "allowed_scopes": ["contour", "direct"],
  "default_scope": "contour",
  "max_scope": "contour",
  "minor_max_scope": "contour",
  "minor_default_scope": "contour",
  "contour_levels": ["class"]
}
```

### 3.3 Minor-политика

- `age_band` child/teen → применяются `minor_*` (контракт §3); `unknown` →
  Edufy трактует как minor (ужесточение, §1.2).
- Private-by-default (несущее M5): дефолт несовершеннолетнего ВСЕГДА не шире
  контура своего класса/группы; `public`/`platform`/`followers` для minors
  недостижимы ни на одной поверхности (максимум — `contour`).
- Появление ребёнка в public-контенте регулируется НЕ скоупом его поста, а
  консент-гейтом `media_publication` при promotion (инв. 31, §7 сценарий 6) —
  два разных механизма, не смешивать.
- `minor_max_scope = contour` не различает уровень контура (class vs school) —
  выразительное ограничение floor-модели: §10 GC-2. Практическое следствие
  снято per-surface floor'ами (на поверхности класса физически только
  `contour_levels=[class]`).

### 3.4 Судьба `set_`-ключей DP-05 §4.2 (D-4)

| Ключ | Судьба при потреблении SocKit |
|:--|:--|
| `soc.achievement_publish_role` | host-side (achievement-слой — продуктовый, SOCKIT D11; гейт до вызова API) |
| `soc.showcase_promotion_role` | host-side (promotion — host-процесс, §7 сц.6) |
| `soc.student_created_communities_enabled` | host-side гейт создания `sockit_groups` учеником |
| `soc.club_default_join_policy` | host-side конфиг → параметр join_policy при создании группы SocKit |
| `soc.graduation_archive_mode` | host-side процесс архивации поверхности класса (§7 сц.8) |

`soc.student_posting` / `soc.ai_moderation_enabled` (as-is seed) — контур
модерации, потребление prescreen-контракта — P4.4 (здесь только стык, §7 сц.2).

## 4. Маппинг сущностей DP-05 → SocKit (вердикт по каждой)

| # | Сущность/аспект DP-05 (`soc_`-схема §3.6) | Куда ложится в SocKit | Вердикт |
|:-:|:--|:--|:--|
| 1 | `soc_communities` kind=`class` | Поверхность SocKit (`sockit_surfaces`, host_type `class_community`, D5 — типизированная панель, привязка к `org_classes` через host-реестр); контент — scope `contour:class` | **SocKit** |
| 2 | `soc_communities` kind=`school` | Поверхность host_type `school_community`; scope `contour:school` | **SocKit** |
| 3 | `soc_communities` kind=`club` | `sockit_groups` (join_policy auto/approval/invite/closed ↔ DP-05 словарь совпадает); связка с учебной сущностью — §5.4 | **SocKit** |
| 4 | `soc_communities` kind=`subject` | `sockit_groups` (та же механика, что клуб) | **SocKit** |
| 5 | `soc_communities` kind=`public_page` | Поверхность host_type `school_public`, посты scope=`public`; рендер витриной — через query-scope API (контракт §4: мимо таблиц не читать) | **SocKit** (посты) + **host-side** (рендер `pub_`) |
| 6 | `soc_community_members` (club/subject) | Членство групп SocKit; консент-гейт `social_participation` (инв. 37) — host-side через consent-hook ядра (SOCKIT D12) ДО активации членства | **SocKit** + host-гейт |
| 7 | `soc_community_members` (class/school) | Строк членства НЕТ — принадлежность к институциональному контуру резолвится host-side из enrollment/staff/parent_link (§1.3); auto-create членств при онбординге исчезает как понятие | **host-side** (резолюция), таблица умирает |
| 8 | `soc_posts` kind=`post`/`news` | Посты SocKit (+edits, D14); kind — host-таксономия в `soc_post_meta` (§5.2), ядру не нужна | **SocKit** (+ host-мета) |
| 9 | `soc_posts` kind=`achievement` + `about_student_id` (D-1) | Пост SocKit + host-side `soc_post_meta.about_student_id`: achievement-семантика — продуктовый слой Edufy по прямому решению SOCKIT D11 («achievements — НЕ ядро») | **host-side** (семантика), SocKit (носитель) |
| 10 | `soc_posts` kind=`poll` + `poll jsonb` | Опросы в MVP-ядре SocKit отсутствуют (D14 перечисляет панели MVP исчерпывающе); Edufy: пост SocKit — якорь, механика опроса — host-side (§5.3). Rule of Three: второй потребитель опросов не заявлен → не contribution | **host-side** |
| 11 | `depicted_student_ids` (D-2) | host-side `soc_post_meta` — консент-гейт promotion (инв. 31) исполняет host-процесс | **host-side** |
| 12 | `source_post_id` (D-3) | host-side `soc_post_meta.source_post_ref` (public-id исходного поста SocKit); promotion создаёт НОВЫЙ пост SocKit (семантика D-3 сохранена) | **host-side** |
| 13 | `author_id=NULL` (official-контент) | Сервис-актор школы через ActorResolver (§1.2); инв. 33 — host-гейт | **host-side** решение; верификация — GC-4 |
| 14 | `soc_comments` | Комменты SocKit — дефолт-драйвер D6 (adjacency+ltree); Edufy принимает дефолт-драйвер, Chatom-драйвер не требуется для соцсети | **SocKit** |
| 15 | `soc_reactions` (цели soc_posts/soc_comments) | `sockit_marks` (D8, typed FK + lookup kinds) | **SocKit** |
| 16 | `soc_reactions` (цель `msg_messages` — морф as-is §3.6) | Вне SocKit: реакции на сообщения мессенджера — домен Chatom, граница передаётся P4.2 | **boundary → P4.2** |
| 17 | `soc_posts.ai_task_id` (AI-черновик, сц.11) | host-side: черновики агентов живут в host-контуре (`ai_tasks`), в SocKit попадают только человеческим действием публикации (§8, инв. 34) | **host-side** |
| 18 | `soc_posts.status`-FSM DP-05 §2.1 | Жизненный цикл поста — SocKit (PENDING/PUBLISHED/HELD/REJECTED из prescreen-контракта); премодерационные ветки Edufy — стык P4.4; promotion-ветка — host-side staging (§7 сц.6) | **SocKit** + стык P4.4; GC-5 |
| 19 | `pub_sites` / `pub_pages` / `pub_enrollment_requests` | Целиком host-side (Scope Excluded; SocKit витрину не покрывает); единственная точка стыка — promotion (§7 сц.6) | **host-side** |
| 20 | `set_`-ключи D-4 (5 шт.) | §3.4 — host-side конфиг, проекция в floors/параметры API | **host-side** |
| 21 | Ленты (хронология) | Feeds SocKit, дефолт-хронология (D9); ранжирование не проектируем (Scope Excluded — принять дефолт) | **SocKit** |
| 22 | Медиа постов (`media jsonb` → `att_files`) | Носитель медиа — граница SocKit ↔ corex/media (Related Packages плана SOCKIT); Edufy `att_files` остаётся host-side для своих контуров (`jrn_`/`msg_`/`tch_`); стык — реализационный, контрактной поверхности не касается | **SocKit** (соц-медиа) / host-side (остальное) |
| 23 | Кризис-стык `ai_crisis_events` (DP-05 §2.3) | host-side, переиспользование полиморфного указателя DP-04 D-1; источник-триггер при SocKit — prescreen-поток P4.4 | **host-side**, стык P4.4 |
| 24 | Пост-модерация (`mod_reports` морф на soc-цели) | host-side as-is (P4.4 Scope: `mod_reports`-поток остаётся host-side); морф-цель для SocKit-контента — public-id поста/коммента SocKit (строковая морф-цель `sockit_post`/`sockit_comment`) | **host-side** |

## 5. Матрица судеб `soc_`-таблиц + host-side DDL-наброски

### 5.1 Судьбы таблиц (для транскрипции P6)

| Таблица DP-05/§3.6 | Судьба | Замена |
|:--|:--|:--|
| `soc_communities` | **умирает** | `sockit_surfaces` (class/school/public) + `sockit_groups` (club/subject) |
| `soc_community_members` | **умирает** | членство групп SocKit; институциональные контуры — резолюция §1.3 |
| `soc_posts` | **умирает** | посты SocKit + host-side `soc_post_meta` (§5.2) |
| `soc_comments` | **умирает** | комменты SocKit (дефолт-драйвер D6) |
| `soc_reactions` | **умирает** | `sockit_marks`; морф-ветка `msg_messages` — P4.2 |
| `pub_sites`/`pub_pages`/`pub_enrollment_requests` | **остаются host-side** | без изменений (as-is §3.7) |

Дельты DP-05 D-1/D-2/D-3 (колонки на `soc_posts`) переезжают в host-side
`soc_post_meta`; семантика и инварианты сохраняются (носитель меняется,
правило — нет). **Кросс-импакт на delta-schema P2.5:** `org_clubs.community_id
→ soc_communities` (№5 delta-schema, DP-11 соц-фасад клуба) при потреблении
SocKit становится ссылкой на группу SocKit — P6 при транскрипции заменяет FK
на строковый public-id группы (`sockit_group_ref str?`); решение DP-11 §0.2
«учебная сущность ≠ соц-фасад» не меняется.

### 5.2 Host-side: `soc_post_meta` (новая, DDL-набросок)

Доменная надстройка Edufy над постом SocKit (нотация §3 канона):

```
soc_post_meta
  id uuid PK
  sockit_post_ref str(40)         -- public-id поста SocKit, unique
  school_id? → org_schools        -- денорм школьного контекста поверхности
  kind str(15)=post               -- host-таксономия: post/news/achievement/poll
  about_student_id? → users       -- DP-05 D-1 (портфолио «о ком»; инв. 32)
  depicted_student_ids jsonb?     -- DP-05 D-2 (консент-гейт media_publication; инв. 31)
  source_post_ref str(40)?        -- DP-05 D-3 (promotion: публичная копия ↔ оригинал)
  ai_task_id? → ai_tasks          -- AI-черновик (сц.11; заполняется при публикации черновика человеком)
  ts
  unique(sockit_post_ref) · index(about_student_id) · index(school_id, kind)
```

Строка создаётся host-процессом публикации атомарно с вызовом SocKit API
(пост без меты допустим — kind=post дефолтен; мета без поста — нет).
Запрос портфолио (DP-05 §0) теперь: `WHERE kind='achievement' AND
about_student_id=X` по `soc_post_meta` → гидрация постов через query-scope
API SocKit (контракт §4 — мимо таблиц пакета не читать).

### 5.3 Host-side: опросы (DDL-набросок)

```
soc_polls
  id uuid PK
  sockit_post_ref str(40) unique  -- пост-якорь SocKit
  question str
  options jsonb                   -- [{id, text}]
  multiple bool=false
  closes_at ts?
  ts

soc_poll_votes
  poll_id → soc_polls
  voter_id → users
  option_ids jsonb
  ts
  unique(poll_id, voter_id)
```

Видимость опроса наследует видимость поста-якоря (проверка доступа — через
SocKit API до выдачи опроса). Голоса — host-side (агрегат маленький,
PG уместен — вердикт DP-05 сц.4 сохраняется).

### 5.4 Клубы

`org_clubs` (учебная сущность, DP-11) — host-side без изменений; соц-фасад
`community_id` → ссылка на группу SocKit (§5.1). Инв. 89 («секция ↔ соц-фасад —
раздельные контуры») выполняется теперь границей пакета: посещаемость/
расписание — host, лента клуба — SocKit.

## 6. Снапшот аудитории и grants в школьных сценариях

Контракт §2: grants (`sockit_content_grants`) — единственный источник истины
point-доступа; снапшот (`sockit_post_recipients`) фиксирует аудиторию
`circles`/`direct` на момент публикации. Школьные примеры (каждый дескриптор
сверен вручную с `privacy-scopes.schema.json`):

**(а) Учитель — адресный пост двум родителям** (замечание о поведении —
вообще-то домен `msg_`, но как соц-пост «только для родителей Х и Y» легален):

```json
{
  "scope": "direct",
  "grants": [
    { "subject_type": "actor", "subject_id": "act_parent_ivanov" },
    { "subject_type": "actor", "subject_id": "act_parent_petrova" }
  ]
}
```

Схема: при `scope=direct` `grants` обязателен и непуст (allOf №4) — соблюдено;
снапшот фиксирует обоих родителей; развод/смена parent_link задним числом
видимость НЕ меняет (аудит, несовершеннолетние — семантика контракта §2).

**(б) Пост в контуре класса + точечное расширение методисту** (grants при
не-direct скоупе — «дополнительный point-доступ», schema-описание поля):

```json
{
  "scope": "contour",
  "contour_level": "class",
  "grants": [ { "subject_type": "actor", "subject_id": "act_methodist_sidorova" } ]
}
```

Схема: `contour` требует `contour_level` (allOf №1), `group_id`/`circle_ids`
запрещены — соблюдено. Состав контура НЕ снапшотится (контракт §2 — снапшот
только circles/direct): новый ученик класса видит историю ленты, выбывший —
теряет live-доступ; историческая видимость архива — host-семантика §1.3;
достаточность — GC-3.

**(в) Официальная новость на публичной странице** (применённый дескриптор
из ответа API):

```json
{ "scope": "public", "normalized": true }
```

**(г) Пост в группе клуба:**

```json
{ "scope": "group", "group_id": "grp_chess_club_lyceum2" }
```

Роль-grants (`subject_type: "role"`) в Edufy v1 не используются: роли Edufy —
членства per-school (ACCESS §1), а ключ роли per-tenant в SocKit school-скоуп
не несёт; адресация «всем учителям школы X» решается контуром/группой, не
role-grant'ом. Не gap — сознательный отказ от поверхности контракта.

## 7. Стресс-прогон сценариев DP-05 §1 против SocKit-примитивов (11/11)

| № | Сценарий (DP-05) | Прогон через SocKit | Вердикт |
|:-:|:--|:--|:--|
| 1 | Онбординг школы: авто-создание сообществ | Host-провижининг: на каждую строку `org_classes` (per-year, DP-02) — поверхность `class_community` через скаффолд/API (D5: новые панели — типизированные, не blanket-morph); одна `school_community` + одна `school_public` на школу. Членств не создаётся (§1.3 — контур резолвится). Повторное создание per-year сохранено; портфолио от community не зависит (мета §5.2) | ✅ покрыто |
| 2 | Пост ученика (premoderation) | Публикация через SocKit-пайплайн; floor класса нормализует скоуп до `contour:class`; AI-prescreen — hook-точка prescreen-контракта, `soc.student_posting=premoderated` → человеческое одобрение. Выразимость «человек обязателен поверх allow-вердикта» — GC-5, детали потребления prescreen — P4.4 | ✅ покрыто, стык P4.4 + GC-5 |
| 3 | Достижение (achievement) | Пост учителя на поверхности класса + `soc_post_meta(kind=achievement, about_student_id)` (§5.2); право публикации — host-гейт `soc.achievement_publish_role`; инв. 32 (членство целевого ученика в школе поверхности) — host-проверка при записи меты | ✅ покрыто (host-слой по D11) |
| 4 | Опрос (poll) | Пост-якорь SocKit + host-side `soc_polls` (§5.3) | ✅ покрыто (host-side, D14) |
| 5 | Официальная новость → публичная страница | Сервис-актор школы (§1.2) постит на `school_public` со scope=`public`; витрина `pub_pages` рендерит через query-scope API | ✅ покрыто; GC-4 (верификация актор-модели) |
| 6 | **Переток закрытое→публичное (promotion)** — самый опасный | Host-side staging-процесс: (1) инициатор по `soc.showcase_promotion_role`; (2) заполнение/подтверждение `depicted_student_ids` (мета исходного поста); (3) консент-гейт: активный `media_publication` для КАЖДОГО из depicted + about_student_id — отсутствие = hard block, promotion не создаётся (инв. 31); (4) человеческое подтверждение В STAGING (инв. 36 — «всегда pending» исполняется ДО SocKit: публичный пост вообще не создаётся до подтверждения человеком); (5) создание НОВОГО поста SocKit на `school_public` scope=`public` + мета с `source_post_ref` (D-3 сохранён — оригинал не трогается, аудитория закрытого контура не меняется задним числом); (6) prescreen публичной копии — штатная hook-точка (P4.4). Floor тут не гейт (посты публичной поверхности и должны быть public) — гейт консент+человек | ✅ покрыто host-процессом; инв. 31/36 живут в staging |
| 7 | Клуб/кружок | `sockit_groups` + join_policy из `soc.club_default_join_policy`; создание учеником — гейт `soc.student_created_communities_enabled`; консент `social_participation` — host-гейт до активации членства (инв. 37, consent-hook D12) | ✅ покрыто |
| 8 | Выпускники (архивация) | Деактивация поверхности класса host-процессом по `soc.graduation_archive_mode`; история читаема — аудитория архивного контура включает исторических членов (§1.3); физическое удаление не производится (инв. 35; RTBF-каскады ядра D12 — только по явному запросу субъекта) | ✅ покрыто; GC-3 (историческая видимость — верифицировать трактовку) |
| 9 | Заявка с витрины | `pub_enrollment_requests` host-side as-is — SocKit не касается | ✅ вне пакета |
| 10 | Кастомный домен витрины | `pub_sites` host-side as-is | ✅ вне пакета |
| 11 | AI-черновик новости | Черновик живёт host-side (`ai_tasks` + staging); в SocKit попадает ТОЛЬКО действием человека — у агентов нет публикационного пути в пакет (инв. 34 усилен границей пакета: enforcement-точка — отсутствие вызова API из агентского кода + сервис-актор недоступен агенту) | ✅ покрыто, enforcement усилен |

Итог: 11/11 прогнано; сценарий 6 (обязательный, самый опасный) — ✅ через
host-side staging с двойным гейтом (консент + человек). Мажорных
несовместимостей нет; 5 кандидатов минорных уточнений — §10.

## 8. Инварианты DP-05 (31–38) — новые носители

| Инв. | Суть (DP-05 §4.1) | Носитель при потреблении SocKit |
|:-:|:--|:--|
| 31 | Консент-гейт `media_publication` при выходе в public | host-side promotion-staging (§7 сц.6, шаг 3) — hard block до создания публичного поста |
| 32 | `about_student_id` — только ученик той же школы | host-проверка при записи `soc_post_meta` (§5.2) |
| 33 | Official-контент — только admin/director/methodist | host-гейт доступа к сервис-актору школы (§1.2) |
| 34 | AI-prescreen до публикации + AI никогда не публикует сам | prescreen-hook SocKit (потребление — P4.4) + отсутствие публикационного пути агента в пакет (§7 сц.11) |
| 35 | Архив класса не удаляется, история читаема | host-архивация поверхности + историческая аудитория контура (§1.3, §7 сц.8) |
| 36 | Promotion всегда через человека | host-staging (§7 сц.6, шаг 4) — публичный пост не существует до подтверждения |
| 37 | Членство minor в club/subject — по `social_participation` | host-гейт через consent-hook ядра (D12) до активации членства группы |
| 38 | Реакции/комменты наследуют скрытие родителя | SocKit-примитив (видимость контента пакета); персональная модерация коммента — P4.4 |

Enforcement-реестр P6 (D10 плана) пополняется этими носителями при
транскрипции.

## 9. Глоссарий-дельта (кандидаты в `03_GLOSSARY.md`, вносит P6)

| Термин | Значение |
|:--|:--|
| Поверхность (surface) | Типизированная панель SocKit (`sockit_surfaces`, D5) — точка привязки соц-контента к host-сущности Edufy (класс/школа/публичная страница) |
| Контур (contour) | Уровень институциональной видимости из реестра `contour_levels` tenant'а; в Edufy — `class`, `school` |
| Floor-конфиг | Проекция школьных `set_`-настроек в PolicyFloor контракта; только ужесточает платформенный минимум |
| Сервис-актор школы | Актор SocKit для official-контента «от имени школы»; доступ — permission-гейт (инв. 33) |
| Промоушен (promotion) | Host-процесс выноса поста закрытого контура на публичную страницу: staging → консент-гейт → человек → новый public-пост SocKit |
| Мета поста (`soc_post_meta`) | Host-side доменная надстройка над постом SocKit: kind, портфолио, depicted, source-трассировка |

## 10. Gap-кандидаты (вход P4.3)

Формат: потребность + сценарий + цитата контракта + предварительная оценка.
Терминальные вердикты выносит P4.3 (адверсариальная перепроверка); здесь —
кандидаты, спека под дыры НЕ подгонялась (все сценарии §7 проходят контракт
общим путём).

| ID | Кандидат | Сценарий-потребность | Цитата контракта | Предв. оценка |
|:--|:--|:--|:--|:--|
| GC-1 | Резолюция контурной принадлежности не названа host-обязанностью (нет «ContourResolver» в списке адаптеров) | §1.3 — аудитории `class`/`school` определяет только хост («ядро НЕ знает семантики уровней»), но контракт вменяет хосту лишь tenant/актора | §4: «Хост-продукт: задаёт реестр contour_levels и floor-конфиг; резолвит tenant/актора (host-адаптеры)» | минорное текстовое уточнение §4 ЛИБО already-covered (панельная архитектура D5 подразумевает) |
| GC-2 | `max_scope`/`minor_max_scope` не адресуют уровень контура: значение `contour` не различает `contour:class` и `contour:school` (Scope — плоский enum без параметров) | Школа хочет «ученики публикуют не шире класса» при реестре `[class, school]` — tenant-floor это не выражает; Edufy обходит per-surface floor'ами с суженным `contour_levels` (§3.2) | §1 порядок: «direct < … < contour(узкий уровень) < contour(широкий) < …»; schema `max_scope: {"$ref": "#/$defs/Scope"}` | фиксация трактовки «per-surface floor вправе сужать contour_levels» (минор-уточнение текста) ЛИБО already-covered (schema-описание PolicyFloor уже говорит «per-tenant/поверхность») |
| GC-3 | Снапшот аудитории не покрывает `contour`-посты: историческая видимость архивных контуров (выпускники, аудит «кто видел») держится целиком на host-семантике уровня | §7 сц.8 — доступ выпускника к архиву класса; аудит видимости контента несовершеннолетних | §2: «для скоупов `circles`/`direct` аудитория фиксируется на момент публикации» | вероятно already-covered/host-side (семантика уровня — хостова by design); верифицировать, что контракт не ПРЕДПИСЫВАЕТ live-only членство контура |
| GC-4 | Институциональное авторство (пост «от имени школы») контрактом/планом не зафиксировано; Edufy обходит сервис-актором через ActorResolver | §7 сц.5 — официальные новости школы (DP-05 `author_id=NULL`) | §4: «резолвит tenant/актора (host-адаптеры)» — модель актора хостова, но «актор-не-человек» нигде не легализован явно | верифицировать против схемы ядра (P4.3); при подтверждении дыры — минорное уточнение (сервис-акторы легальны) |
| GC-5 | Выразимость политики «публикация только через человека поверх allow-вердикта AI» для premoderated-поверхностей (student posting) внутри publish-пайплайна пакета | §7 сц.2 — `soc.student_posting=premoderated`: allow от AI недостаточен, нужен человек (инв. 34-паттерн); promotion Edufy решил host-staging'ом (§7 сц.6), студенческие посты стейджить host-side = дублировать пайплайн | privacy-scopes §3 фиксирует нормализацию скоупов, но НЕ hold-политику публикации; словарь вердиктов — в prescreen-контракте (домен P4.4) | передать P4.4 (потребление prescreen) с возвратом в P4.3, если политика «hold всегда для поверхности» окажется невыразимой конфигом провайдера |

Мажорных (несовместимых) кандидатов нет — потребление SocKit возможно на
замороженном контракте (v1.0 на момент анализа; после P4.3 — v1.1); эскалации
D4 не требуется.

**Терминальные вердикты P4.3** (канон — `05-Projects/01-Products/Edufy/plans/EDUFY-2/artifacts/P4-contract-gap-register.md`;
контракт privacy-scopes бампнут 1.0.0 → 1.1.0):

| ID | Вердикт P4.3 |
|:--|:--|
| GC-1 | **fixed-in-SOCKIT (D16)** — privacy-scopes v1.1 §4: `ContourResolver` назван третьим host-адаптером (register G-1; подтверждён вторым сценарием P4.2 §9.1) |
| GC-2 | **fixed-in-SOCKIT (D17)** — privacy-scopes v1.1 §3: floors per-tenant И per-surface; сужение `contour_levels` — канонический потолок ширины контура (G-2). Floor-матрица §3.2 этой спеки теперь стоит на тексте контракта |
| GC-3 | **host-side** — контракт live-only членство контура НЕ предписывает; архивная семантика — в ContourResolver Edufy §1.3 (G-3) |
| GC-4 | **already-covered** — актор-модель хостова (§4), констрейнтов «человечности» в схемах нет; сервис-актор легален, ActorResolver отдаёт для него `age_band=adult` (G-4) |
| GC-5 | **already-covered** — premoderation = hold-политика провайдера per-surface (закрыт P4.4 §2.3, подтверждён P4.3; G-5) |

## Completion

Маппинг: 24 строки §4, каждая с вердиктом SocKit / host-side / boundary /
gap-кандидат ✅. Contour-реестр `[class, school]` + явный вердикт по
министерству (вне соц-поверхностей, enforcement-точки названы) ✅.
Floor-конфиг: матрица 6 поверхностей + minor-политика + пример PolicyFloor ✅.
Резолюция tenant (платформа, 3 довода) / actor (person-level 1:1, age_band,
сервис-актор, изоляция gov/AI) ✅. Стресс-прогон 11/11 сценариев DP-05,
сценарий 6 — через host-staging с двойным гейтом ✅. Судьбы таблиц: 5 `soc_`
умирают, `pub_*` остаются; host-side DDL-наброски `soc_post_meta`/`soc_polls`;
кросс-импакт на `org_clubs.community_id` зафиксирован для P6 ✅. Инварианты
31–38 — носители переназначены ✅. 5 gap-кандидатов (все минорные/верификация)
— вход P4.3 ✅. Каждый JSON-пример (4 дескриптора §6 + 2 PolicyFloor §2.1/§3.2)
сверен с `privacy-scopes.schema.json` вручную (обязательность параметров
per-scope, allOf-констрейнты, additionalProperties:false, required PolicyFloor)
И машинно (jsonschema Draft 2020-12 — все 6 блоков валидны) ✅.
