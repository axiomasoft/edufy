# P1.1 — язык, владельцы и полномочия онбординга

**Основа:** D3/D4 этого плана, P0-triage, `03_GLOSSARY.md` §3.2,
`19_MODULE_MAP.md` §1/§1.1, `04_ACCESS_MODEL.md` §1–3, DP-10 §2/§5 и
названные ниже классы. Проверка кода относится к этому checkout; наличие
модели, factory или интерфейса не означает работающий пользовательский путь.

| Термин | Определение | Carrier | Owner | Потребитель | Source | Статус |
|:--|:--|:--|:--|:--|:--|:--|
| Страна | Территориальный контекст административной операции | `org_countries`, `Country` | Government | SchoolOrg onboarding, gov scope | `Country.php`, module map | Модель есть; выбор в production onboarding не доказан |
| Регион | Территория страны, выбранная при создании школы | `org_regions`, `Region` | Government | SchoolOrg, Government | `Region.php`, module map | Модель есть; проверка пары country/region — P5 |
| Министерство | Орган, владеющий периодами юрисдикции | `org_ministries`, `Ministry` | Government | `gov_` витрины | DP-10 §2, module map | Канон определён |
| Юрисдикция | Период подчинения школы министерству | `org_school_ministry_history` | Government | gov aggregation/policy | DP-10 инв. 83–84 | Проверка resolver/resource по периоду — P5 |
| Школа | Организация, а не территориальная роль | `org_schools`, `School` | SchoolOrg | Contingent, Government | module map, `School.php` | Модель есть; actor school-create — D3 |
| Класс | Учебная единица школы/года | `org_classes`, `SchoolClass` | SchoolOrg | Contingent, Journal | glossary §3.2, `SchoolClass.php` | Подтверждено кодом |
| Группа занятий | Подгруппа/поток школы/года, `class_id` nullable | `org_class_groups`, `ClassGroup` | SchoolOrg | FSM-01, SchoolOrg | `ClassGroup.php`, migration | Отлична от класса; запись в JSON map добавлена |
| Школьное зачисление | Эпизод членства ученика в школе | `idt_school_enrollments` | Contingent | transfer, gov, access | DP-12 §2.1, module map | Не эквивалентно классному |
| Зачисление в класс | Эпизод внутри школьного членства | `idt_student_enrollments` | Contingent | Journal, Timetable | DP-12 §2.1, glossary | Не закрывает школу само по себе |
| Актор создания школы | Администратор платформы с выбранной страной/регионом | `PlatformAdminRole` + будущий SchoolOrg use case | Identity (role), SchoolOrg (write) | P2/P5 | принятое D3 | Норма принята; endpoint/grant пока не доказаны |
| Роль чиновника | Активное членство в конкретном министерстве | `idt_ministry_staff`, `MinistryOfficialRole` | Government, Identity resolver | gov read model | DP-10 §2, `GovPermissionCatalog` | Read-only каталог подтверждён; end-to-end scope — P5 |

`SchoolClass` и `ClassGroup` не объединяются: `ClassGroup::saving` сверяет
`academic_year_id` со школой и, если указан `class_id`, сверяет школу класса.
`SchoolClass` самостоятельно несёт `org_classes`. Префикс `org_` не означает
одного owner: страна/регион/министерство у Government, школа/класс/группа у
SchoolOrg, школьное и классное членство у Contingent. Исправлены только
подтверждённые дельты человекочитаемой и JSON карт `19_MODULE_MAP.md`.

## Scoped role contract

Право вычисляется для кортежа **subject, resource, action, panel,
contextType/contextId, source membership, valid period**. Резолвер сверяет
активность/истечение/отзыв членства; policy владельца ресурса сверяет страну,
регион, школу и период юрисдикции. Без контекста или при расхождении любого
компонента результат `deny`. Кеш и смена контекста не могут сохранять старый
effective grant. Права разных панелей и контекстов не складываются в
межтерриториальный union.

| Пример | Ожидаемый результат | Проверка/owner |
|:--|:--|:--|
| Администратор платформы выбирает RU/регион RU и создаёт школу | Разрешить после явной проверки территориальной пары и school-create grant; записать actor/context | P2 bootstrap, P5 SchoolOrg use case; пока gap |
| Тот же администратор передаёт регион KZ при стране RU | Deny без частичной записи школы | P5; пока gap |
| Чиновник M-RU запрашивает агрегат школы своей юрисдикции за период её подчинения | Только `gov_` агрегат без PII/B2C | Government P5.5; пока gap |
| Чиновник M-KZ запрашивает RU либо M-RU запрашивает частную школу без министерства | Deny, включая факт существования в gov directory | Government P5.5; пока gap |
| Один пользователь — чиновник M-RU и сотрудник школы KZ; меняет активный контекст | Каждая роль действует только в собственной panel/context/resource; cross-context union запрещён | Identity/Government/SchoolOrg P5; пока gap |
| Членство отозвано или `expires_at` наступил; job не сработал | Следующий запрос deny, audit сохраняет причину | Government/Identity P5; пока gap |

D3 уже выбрал актора. `GovPermissionCatalog` возвращает только `GovPermission`
кейсы и закрывает маску на `gov.*.view` плюс `gov.exports.generate`;
`MinistryOfficialRole` возвращает этот каталог. Export остаётся read-only
выводом авторизованного агрегата, а не grant на школьные данные. В
`PlatformAdminRole` список permissions пока пуст; school-create нельзя выводить
из имени класса или `School::factory()->create()`.

## Свои пакеты и host boundary (D4)

| Пакет и подтверждённая возможность | Owning adapter / extension point Edufy | Allowed / denied и проверка совместимости |
|:--|:--|:--|
| AzGuard context: `AuthorizationContext(panelId, contextType, contextId)`, resolver и стратегии `ContextOnlyStrategy`/`DenyWithoutContextStrategy` (`packages/context/README.md`, `AuthorizationContext.php`) | Identity резолвит членства и контекст; Government/SchoolOrg policy проверяют юрисдикцию ресурса | Allowed: активный M-RU видит свой агрегат. Denied: M-KZ, отозванный M-RU, отсутствие контекста. Value object не реализует иерархию или защиту от union сам; P5 проверяет host+package contract. |
| Chatom: embeddable chat core и сменные drivers (`chatom/README.md`) | `MessengerGate`/`ChatomMessengerDriver` в Messenger; policy проходит до package API | Allowed: школьный участник пишет в разрешённом контексте. Denied: чиновник `gov` не получает канал `msg_`; P5.3 проверяет реальный provider/consumer. |
| Vaulter: file/document manager с `HostRoleDriver`/`AzgardGuard` и storage contracts (`vaulter/README.md`, `docs/reference/contracts.md`) | Кандидат адаптера Files для документов после отдельной проверки миграции и совместимости | Allowed в будущем: авторизованный school document через Files policy. Denied: чиновник читает PII file по `gov` роли. В `composer.json` Edufy Vaulter отсутствует; интеграции нет. |

Общий недостаток package API исправляется в owning checkout с package tests,
затем с consumer test и закреплённой версией. Установленный `vendor/` не
редактируется. Иерархия country→region→ministry→school и resource policies —
домен Edufy.

## Расхождения и адреса

| Расхождение | Факт и решение | Owner/возврат |
|:--|:--|:--|
| Audit считал `SchoolClass` и `ClassGroup` дублями | P0-triage опроверг; модели и таблицы различны; glossary уточнён | P1 закрыто; новые обращения к «группе» сверять с carrier |
| `org_class_groups` отсутствовал в JSON ownership map; таблица §1 не называла `org_countries` | Модель/миграция и Government `Country` подтвердили владельцев; обе формы карты синхронизированы | P4.1 проверяет enforcement карты |
| ACCESS описывал будущий набор платформенного админа как будто назначение готово | `PlatformAdminRole::permissions()` пуст; D3 задаёт только нормативный actor | P2 bootstrap и P5.1 реальный school-create/grant |
| АзGuard context уже принимает произвольный type/id, но host-scope не доказан | Добавлен fail-closed контракт, пакетная иерархия не заявлена | P2.1 изоляция, P5.1/P5.5 отрицательные multi-context тесты |
| DP-10 прежним текстом оставлял актора «от имени России» неуказанным | Добавлен D3 вердикт без нового write чиновнику | P2/P5 реализация; D3 меняется только новым решением |

P0 не проверял end-to-end school creation, многочленство AzGuard, Chatom
delivery или Vaulter. Эти части остаются gap, а не GREEN от наличия типов.
