---
tags: [edufy, design, fsm, statecraft, moderation, teacher, process-spec]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.4
process: vetting
moved-from: plans/EDUFY-2/root/10_design/processes/FSM-20_teacher-vetting.md
---

# FSM-20 — Верификация/допуск учителя: заявка → пре-скрин → проверка → активация (`vetting`)

## 1. Контекст процесса

Отдельный процессный контур допуска учителя к роли (§8 т.8, D-модерация учителей): заявитель
подаёт заявку на школьное членство (`idt_school_staff`), проходит синхронный пре-скрин
поданных материалов (документы/анкета) по замороженному контракту `sockit.moderation.prescreen`
**v1.2.0** (ссылка исправлена `P0.15`, 2026-08-13 — D122), затем — обязательную ручную проверку. Slug — `vetting`. Учитель — роль максимального
риска (доступ к детям, инв.-класс §0 `04_ACCESS_MODEL.md`): контур НЕ сводится к общему
`mod_`-слою UGC (DP-04 покрывает контент, не допуск человека к роли).

**Форма процесса:** модерационный цикл «заявка → review → вердикт» (эталон формы — машина
`submission` из `FSM-03_tutor-course-lifecycle.md` §3.1/§4.2), БЕЗ денежной машины. Вторая
машина (в отличие от FSM-03: listing+submission+purchase) здесь не заводится — активация
членства (`idt_school_staff.is_active`) не самостоятельная машина, а Action-эффект вердикта
(паттерн close+open, не полноценный жизненный цикл: у булевого флага нет промежуточных
состояний, которые требовали бы отдельного слоя Topology).

**Носитель:** `idt_staff_verifications.status` (Delta-candidate — §7 №1; таблицы в схеме
сегодня нет, машина проектируется «на вырост», решает P6). Существующая `idt_school_staff`
(`unique(user_id, school_id)`, DP-01 сц.12) — носитель факта членства, не проверочного цикла;
`is_active` переключается Action-эффектом ребра `vetting.approve`/`vetting.reject`.

**Границы с соседними FSM:**
- модерация УЖЕ работающего учителя (жалобы на поведение, санкции) — `FSM-21_teacher-sanctions.md`
  (санкционный контур, слог `sanctions`), полностью отдельный процесс; ссылка по имени ребра —
  `sanctions.issue`, взаимный Guard-стык см. §5 Edge-cases №5;
- верификация автора-репетитора (`mkt_author_profiles.status`) — зеркальный контур FSM-03/DP-13
  §2, платформенный (без `school_id`), НЕ школьный; учитель и автор-репетитор — разные роли
  одного `users`, контуры не пересекаются;
- модерация UGC (посты/сообщения учителя) — DP-04 §2 as-is, вне scope этого item.

**Развилка: платформенная верификация vs пошкольный допуск (обязательный раздел, D5-совместимость).**

| Критерий | Платформенная (единая аттестация Edufy) | Пошкольная (институциональная привязка) |
|:--|:--|:--|
| Рыночный прецедент | НЕ найден ни в одном источнике P1.4 (США K-12, РФ) — «платформа сама судит/аттестует учителя» отсутствует как паттерн | Сферум (прямой RU-донор): верификация педагога доступна ТОЛЬКО тем, у кого уже подтверждена роль в образовательной организации — привязка к ФИО+организации, RAG:✅ `findings/P1-child-ugc-moderation.md` («Верификация учителей») |
| Совместимость с identity-моделью P2 (N:N school membership, D5) | Требует нового person-level профиля-«сертификата» (аналог `mkt_author_profiles`) — дублирующая сущность рядом с `idt_school_staff`, при этом обход школьной автономии («учитель верифицирован платформой → школа обязана принять») противоречит инв. 74 (контекст школы явный, школа — субъект решения, не получатель платформенного вердикта) | Верификация — атрибут КОНКРЕТНОГО школьного членства (`idt_school_staff` пара `user_id, school_id`); N:N membership уже несёт эту гранулярность штатно (DP-09 сц.5 «без дельты») — расширение по месту, не новая сущность рядом |
| Риск ложного доверия | Платформенный «зелёный свет» на одну школу может молчаливо легитимировать учителя в другой без её собственной проверки контекста (нагрузка, класс, репутация в конкретной школе) | Школа сохраняет полное право отказать даже ранее одобренному в другой школе учителю (Edge-case №1) — соответствует принципу «платформа НЕ имитирует независимую аттестацию» (RAG:✅ P1.4) |
| Издержки повторной проверки | Низкие (одна проверка на человека) | Смягчены fast-track-веткой (`vetting.fast_track_from_existing`, §4) — переиспользование уже пройденного пре-скрина/документов БЕЗ пропуска обязательного школьного решения |

**Решение: пошкольный допуск.** Верификация — атрибут школьного членства
(`idt_staff_verifications`, 1:1 с конкретной парой `user_id/school_id` через `school_staff_id`),
не платформенный профиль. Платформенная сертификация как самостоятельная сущность НЕ вводится —
противоречила бы D5 (школа — субъект решения о своём составе, N:N — не иерархия с платформой
на вершине). Повторная проверка при добавлении второй школы смягчена fast-track-веткой, а не
устранена: институциональное решение школы остаётся ОБЯЗАТЕЛЬНЫМ каждый раз (RAG:✅ P1.4).

**Стык с ModKit пре-скрином.** Материалы заявки (анкета/сопроводительный текст + сканы
документов) публикуются как `content.kind=profile_field` (surface = панель профиля учителя,
хост — `idt_school_staff`-заявка; сканы документов — `media[]`) через publish-pipeline SocKit,
которым Edufy как first-class потребитель уже пользуется для профильных полей (D4 —
идентити-слой). Полная семантика вердиктов — §4 (Данные/маппинг).

**Источники:** `root/delta-schema-v2.md` §2 (инв. 74, D5-совместимость), `findings/P1-child-ugc-moderation.md`
(RAG:✅ верификация роли через институциональную привязку — Сферум/K-12 США; отсутствие
рыночного прецедента платформенной аттестации), `05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts/contract-sockit-moderation-prescreen.md`
v1.1 (полностью прочитан), `domains/DP-04_messenger-moderation.md` §2 (граница с UGC-модерацией),
`FSM-03_tutor-course-lifecycle.md` (образец модерационного цикла), инв. 55 (`02_DATA_MODEL.md` §5
п.55 — ретроактивный автокаскад не существует).

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1) | Участие |
|:--|:--|:--|
| Заявитель-учитель | заявка на `idt_school_staff` (до одобрения — без активной роли) | `submit`, `resubmit`, `withdraw` |
| Школьный проверяющий | `idt_school_staff(role=admin/director)` школы, куда подана заявка | `request_changes`, `approve`, `reject` |
| Платформенный модератор | платформенная роль (контур `mod_`) | `request_changes`, `approve`/`reject` (спорные/эскалированные кейсы, fast-track сверка) |
| Система (ModKit-провайдер контракта) | `sockit.moderation.prescreen` вебхук/синхронный вызов | `start_prescreen`, `prescreen_allow`, `prescreen_hold`, `prescreen_reject`, `prescreen_resolved_allow`, `prescreen_resolved_reject` |

## 3. Состояния

### 3.1 Машина verification (`idt_staff_verifications.status`, Delta-candidate)

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `submitted` | `status=submitted` | заявка подана, очередь пре-скрина | нет |
| `prescreen` | `status=prescreen` | синхронный вызов `sockit.moderation.prescreen` выполняется | нет |
| `prescreen_hold` | `status=prescreen_hold` | provider вернул `hold`; ожидание `ModerationResolution` (`case_id` обязателен) | нет |
| `in_review` | `status=in_review` | у школьного/платформенного проверяющего (премодерация обязательна — по аналогии инв. 100 маркетплейса, safety-минимум роли максимального риска) | нет |
| `changes_requested` | `status=changes_requested` | возвращено заявителю с замечаниями (в т.ч. по итогу пре-скрина материалов) | нет |
| `approved` | `status=approved` | допуск выдан | **да** |
| `rejected` | `status=rejected` | отказано | **да** |
| `withdrawn` | `status=withdrawn` | отозвано заявителем | **да** |

```mermaid
stateDiagram-v2
  [*] --> submitted: vetting.submit
  [*] --> in_review: vetting.fast_track_from_existing
  submitted --> prescreen: vetting.start_prescreen
  prescreen --> in_review: vetting.prescreen_allow
  prescreen --> prescreen_hold: vetting.prescreen_hold
  prescreen --> changes_requested: vetting.prescreen_reject
  prescreen_hold --> in_review: vetting.prescreen_resolved_allow
  prescreen_hold --> changes_requested: vetting.prescreen_resolved_reject
  in_review --> changes_requested: vetting.request_changes
  changes_requested --> submitted: vetting.resubmit
  in_review --> approved: vetting.approve
  in_review --> rejected: vetting.reject
  submitted --> withdrawn: vetting.withdraw
  prescreen --> withdrawn: vetting.withdraw
  prescreen_hold --> withdrawn: vetting.withdraw
  in_review --> withdrawn: vetting.withdraw
  changes_requested --> withdrawn: vetting.withdraw
  approved --> [*]
  rejected --> [*]
  withdrawn --> [*]
```

## 4. Рёбра

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `vetting.submit` | `[*]` → `submitted` | нет нетерминальной `idt_staff_verifications` по `school_staff_id` (частичный unique — §7 №1); заявитель заполнил обязательные поля анкеты (состав — юр-пакет, DP-13-паттерн делегирования) | заявитель | upsert `idt_school_staff(is_active=false)` (если строки нет — создать; `unique(user_id, school_id)` as-is); создать `idt_staff_verifications(status=submitted)`; `ntf_` `category=moderation` школьному проверяющему |
| `vetting.start_prescreen` | `submitted` → `prescreen` | — | система | синхронный вызов `PrescreenRequest` (`content.kind=profile_field`, `media[]`=сканы документов, `actor.age_band=adult`) |
| `vetting.prescreen_allow` | `prescreen` → `in_review` | `PrescreenResponse.verdict=allow` | система | если `content_out` присутствует — заменить текст анкеты очищенным (§3 контракта); очередь проверяющего, приоритет normal; `ntf_` `category=moderation` |
| `vetting.prescreen_hold` | `prescreen` → `prescreen_hold` | `PrescreenResponse.verdict=hold` | система | сохранить `case_id` (обязателен по схеме при `hold`) |
| `vetting.prescreen_reject` | `prescreen` → `changes_requested` | `PrescreenResponse.verdict=reject` (синхронный) | система | `review_notes` из `reasons[]`; `ntf_` заявителю — материалы отклонены пре-скрином, НЕ заявка целиком (безопасный дефолт: AI не выносит окончательный вердикт о человеке — эталон FSM-03 edge-case 3) |
| `vetting.prescreen_resolved_allow` | `prescreen_hold` → `in_review` | получен `ModerationResolution(case_id, verdict=allow)` | система (вебхук) | очередь проверяющего, приоритет elevated (был hold); `ntf_` |
| `vetting.prescreen_resolved_reject` | `prescreen_hold` → `changes_requested` | получен `ModerationResolution(case_id, verdict=reject)` | система (вебхук) | `review_notes` из `reasons[]`; `ntf_` заявителю |
| `vetting.request_changes` | `in_review` → `changes_requested` | — | школьный/платформенный проверяющий | `review_notes`; `ntf_` заявителю |
| `vetting.resubmit` | `changes_requested` → `submitted` | — | заявитель | `ntf_` проверяющему |
| `vetting.approve` | `in_review` → `approved` | — | школьный проверяющий (институциональное решение школы, §1 развилка) | `reviewed_by`, `resolved_at`; атомарно `idt_school_staff.is_active=true`; `ntf_` `category=moderation` заявителю+школе |
| `vetting.reject` | `in_review` → `rejected` | — | школьный проверяющий (эскалация к платформенному — только по спорным/повторным кейсам) | `reviewed_by`, `review_notes`, `resolved_at`; `idt_school_staff` остаётся `is_active=false` (запись — исторический факт отказа, не удаляется); `ntf_` |
| `vetting.withdraw` | `submitted \| prescreen \| prescreen_hold \| in_review \| changes_requested` → `withdrawn` | — | заявитель | `resolved_at`; `idt_school_staff` остаётся `is_active=false` |
| `vetting.fast_track_from_existing` | `[*]` → `in_review` | у заявителя ЕСТЬ ≥1 `idt_staff_verifications(status=approved)` на ДРУГОЙ школе (person-level факт пройденной проверки); НЕТ активной санкции `mod_sanctions(kind IN (teaching_suspension, platform_ban), status=active)` у заявителя (кросс-стык `FSM-21_teacher-sanctions.md`, Edge-case №5) | заявитель (инициирует заявку по новой школе) | создать `idt_staff_verifications(status=in_review, reused_from_verification_id=<исходная approved-запись>)`, минуя `submitted`/`prescreen` (документы переиспользуются по ссылке, не дублируются); `ntf_` `category=moderation` школьному проверяющему НОВОЙ школы — институциональное решение школы всё равно обязательно (Guard `vetting.approve`/`vetting.reject` не меняется) |

## 5. Edge-cases

1. **Multi-school (обязательный прогон, §A т.1)** — учитель верифицирован в школе A, подаёт в
   школу B: `vetting.fast_track_from_existing` переиспользует пройденный пре-скрин/документы, но
   школа B принимает СОБСТВЕННОЕ решение (`vetting.approve`/`vetting.reject` school-scoped,
   Policy не меняется веткой fast-track) — совместимо с identity-моделью P2 (N:N membership,
   инв. 74: контекст школы явный субъект решения, не пассивный получатель платформенного
   вердикта). Покрыт рёбрами.
2. **`prescreen_hold` без ответа провайдера (таймаут)** — контракт не определяет таймаут
   резолюции (только таймаут синхронного вызова, §5 контракта, дефолт 2000мс — для `hold`
   нерелевантен, резолюция асинхронна). Разбор до корня: носителя таймаут-политики нет →
   Delta-candidate №2 (`ai.vetting_prescreen_hold_timeout_minutes`), безопасный дефолт —
   истечение переводит в `in_review` с флагом «пре-скрин не завершён» (fail-closed по духу §5
   контракта для несовершеннолетних-поверхностей, применённый по аналогии к safety-критичной
   роли взрослого с доступом к детям), не в `approved` автоматически.
3. **Многократный `changes_requested`** — лимит попыток не вводится (anti-YAGNI, эталон FSM-03
   edge-case 8); проверяющий вправе исполнить `vetting.reject` на любом витке review, не
   обязан исчерпывать попытки.
4. **Увольнение/уход учителя вне этой FSM** — административное закрытие `idt_school_staff`
   (`is_active=false` HR-действием школы, не через `vetting`-рёбра) — вне scope этой FSM;
   `idt_staff_verifications` остаётся историческим фактом, не архивируется и не удаляется
   (паттерн DP-12 §2.3 по аналогии — судьба данных, на которую процесс явно не ссылается,
   не затрагивается).
5. **`reject` в одной школе не блокирует заявку в другую** — `rejected`-запись школы A не
   создаёт кросс-школьного запрета по умолчанию (школьная автономия, нет глобального «чёрного
   списка» в этой волне — RAG:✅ P1.4: публичные реестры регуляторов вне scope Edufy); Guard
   `vetting.fast_track_from_existing` не находит `approved`-записи — обычный полный цикл
   `submit → …` для школы B.
6. **Возврат материалов на пересборку внутри одной школы** — `changes_requested → submitted →
   prescreen` повторяет пре-скрин заново (новые/поправленные материалы — не переиспользуются
   старые данные вслепую).

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Заявка/цикл проверки | `idt_staff_verifications` (Delta-candidate №1) | §7 |
| Школьное членство | `idt_school_staff` (as-is, `unique(user_id, school_id)`) | `02_DATA_MODEL.md` §2 (DP-01 сц.12) |
| Пре-скрин материалов | `sockit.moderation.prescreen` **v1.2.0** (запрос/ответ/резолюция) | `05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts/contract-sockit-moderation-prescreen.md` |
| Санкции (кросс-стык fast-track Guard) | `mod_sanctions` (as-is + Delta-candidate FSM-21) | `FSM-21_teacher-sanctions.md` §6 |
| Уведомления | `ntf_` `category=moderation` | канон §3.9 |

**Маппинг вердиктов контракта (исчерпывающий перечень `sockit-moderation-prescreen.schema.json`):**

| Вердикт контракта | Источник поля | Ребро FSM-20 |
|:--|:--|:--|
| `PrescreenResponse.verdict=allow` | синхронный ответ | `vetting.prescreen_allow` |
| `PrescreenResponse.verdict=hold` | синхронный ответ | `vetting.prescreen_hold` |
| `PrescreenResponse.verdict=reject` | синхронный ответ | `vetting.prescreen_reject` |
| `ModerationResolution.verdict=allow` | асинхронное закрытие hold | `vetting.prescreen_resolved_allow` |
| `ModerationResolution.verdict=reject` | асинхронное закрытие hold | `vetting.prescreen_resolved_reject` |

Дыр в контракте `sockit.moderation.prescreen` **v1.2.0** НЕ найдено (согласуется с
`findings/P1-child-ugc-moderation.md` §«Карта покрытия ModKit vs процесс Edufy»: «явных дыр
именно в замороженном контракте research НЕ нашёл») — все 5 значений двух enum'ов контракта
имеют маппинг-строку, эскалация не требуется.

> ✅ **Версия ссылки исправлена `P0.15`** (2026-08-13, D122 / D129 H-10). Спека ссылалась на
> **v1.1**, тогда как план пинит **v1.2.0**, и физический артефакт донора на 2026-08-07
> подтверждён именно в этой редакции (`findings/P10-packages-contracts-recon.md` §4).
> **Ложная тревога снята явно:** enum'ы вердиктов в v1.1 и v1.2 **одинаковы**
> (`allow`/`hold`/`reject` синхронно, `allow`/`reject` асинхронно) — «пять вердиктов» выше
> суть пять строк МАППИНГА контракт→ребро, а не пять значений enum'а, поэтому таблица
> маппинга правки не потребовала. Дельта v1.2 относительно v1.1: floor поверхности,
> закрытие HELD без кейса, обязательность `reasons[]` при `reject` — ни одно из трёх не
> меняет топологию FSM-20. Дыра в чужом контракте по-прежнему чинится **на стороне донора**
> новым D# SOCKIT, не самоправкой Edufy.

## 7. Delta-candidates (для P6)

| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | `idt_staff_verifications` (`school_staff_id → idt_school_staff · status str(20)=submitted (submitted/prescreen/prescreen_hold/in_review/changes_requested/approved/rejected/withdrawn) · request_id? str · case_id? str · reviewed_by? → users · review_notes text? · resolved_at ts? · reused_from_verification_id? → idt_staff_verifications (self) · documents jsonb? (состав — юр-пакет) · ts`, частичный unique `(school_staff_id) WHERE status NOT IN ('approved','rejected','withdrawn')`) | Носитель машины `verification`; таблицы в схеме сегодня нет | новая таблица |
| 2 | `set_definitions` (seed) — `ai.vetting_prescreen_hold_timeout_minutes` int, дефолт-политика по аналогии §5 контракта | Edge-case №2: таймаут-политика асинхронной резолюции `hold` не определена контрактом (только синхронный вызов) | seed-данные |

## 8. AC (Given / When / Then)

- **AC-1 (happy-path).** Given заявка учителя в школу A с полными материалами; When исполнены
  `vetting.submit` → `vetting.start_prescreen` → `vetting.prescreen_allow` → `vetting.approve`;
  Then верификация `approved`, `idt_school_staff.is_active=true`, школе и заявителю ушло `ntf_`
  `category=moderation`.
- **AC-2 (отказ Guard — дубль заявки).** Given у школы A уже есть нетерминальная
  `idt_staff_verifications(school_staff_id=X)` в статусе `in_review`; When заявитель повторно
  исполняет `vetting.submit`; Then Guard отклоняет (частичный unique §7 №1), новая заявка не
  создаётся.
- **AC-3 (отказ Policy — самоодобрение).** Given заявка `in_review`; When сам заявитель
  пытается исполнить `vetting.approve`; Then Policy отклоняет (актор не входит в роли
  школьного/платформенного проверяющего), состояние не меняется.
- **AC-4 (безопасный дефолт пре-скрина — не авто-финал).** Given заявка `prescreen`; When
  провайдер возвращает `verdict=reject`; Then заявка переходит в `changes_requested` (НЕ
  `rejected`) — итоговое решение остаётся за человеком (§1 развилка, эталон FSM-03).
- **AC-5 (fast-track второй школы).** Given заявитель имеет `approved`-верификацию в школе A;
  When подаёт заявку в школу B через `vetting.fast_track_from_existing`; Then заявка сразу
  `in_review` (пре-скрин не повторяется), но `vetting.approve`/`vetting.reject` школы B —
  самостоятельное решение (Policy не смягчена fast-track-веткой).

## 9. Открытые вопросы

— (нет. Состав документов анкеты (`documents jsonb`) — решением делегирован юр-пакету волны
(паттерн DP-13 §5) и топологию не меняет; развилка «платформенная vs пошкольная» решена явно
в §1 против identity-модели P2, D5 не затронута.)

## 10. Отметки чек-листа самопроверки (`00_FSM_PATTERN.md` §7)

| # | Проверка | Отметка |
|:-:|:--|:--|
| 1 | 10 канонических секций в порядке | ✅ |
| 2 | Уникальные имена рёбер `<process>.<verb>`, единый slug `vetting` | ✅ |
| 3 | Guard не упоминает акторов | ✅ |
| 4 | Policy не дублирует топологию/Guard | ✅ |
| 5 | Каждое состояние — носитель `таблица.поле=значение` либо Delta-candidate | ✅ (машина verification — Delta-candidate №1 целиком, зафиксировано явно) |
| 6 | Каждое ребро с эффектом перечисляет Action (вкл. `ntf_`) | ✅ |
| 7 | Mermaid синхронен таблицам | ✅ |
| 8 | Терминалы помечены; из каждого состояния достижим терминал | ✅ |
| 9 | Multi-school прогон в Edge-cases | ✅ (Edge-case №1) |
| 10 | Комбинации — ссылки по именам рёбер, вложенных FSM нет | ✅ (ссылка на `sanctions.issue`/`mod_sanctions`, Edge-case №5/Guard fast-track) |
| 11 | ≥3 AC, покрыты happy-path/отказ Guard/отказ Policy | ✅ (5 AC) |
| 12 | Несущие внешние факты — RAG:✅/[UNVERIFIED] | ✅ (RAG:✅ `P1-child-ugc-moderation.md` — Сферум/K-12 паттерн) |
| 13 | 0 маркеров-заглушек; «Открытые вопросы» решены/делегированы | ✅ |
| 14 | Судьбы данных сверены с DP-12 §2.3; канон схемы не правился | ✅ (Edge-case №4; только Delta-candidates, DDL не менялся) |
