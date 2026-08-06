---
plan: EDUFY-2
item: P1.5
date: 2026-07-11
queries:
  - "Laravel large-scale modular monolith architecture best practices 2025 2026 (search_deep)"
  - "nWidart/laravel-modules Laravel 12 13 support version compatibility packagist 2026"
  - "InterNACHI/modular Laravel package alternative laravel-modules 2025 features"
  - "nwidart laravel-modules Laravel 13 compatibility 2026 packagist composer.json require"
  - "large scale Laravel monolith case study modular architecture production SaaS boundaries testing migrations deployment"
---

## Summary

Research-мандат §F т.16: методологии организации кода мега-портала на Laravel 13.8/PHP 8.3.
Явного противоречия с прецедентом CoreX-модулей (`corex/*` пакетная модульность,
`Ecosystem_Tech_Radar.md`) не найдено — все зрелые методологии 2025–2026 сходятся к
**module-per-bounded-context** как первичному разбиению (совместимо с CoreX-философией
«пакетные границы, явные контракты»), поверх которого — DDD-слои (Domain/Application/
Infrastructure/Presentation) и вертикальные слайсы use-case'ов. Вердикт «что берёт Edufy»
НЕ выносится (это P5 ADR, D4). Item поставляет 4 методологии-кандидата + критерии сравнения.

## Методологии

### 1. nWidart/laravel-modules (package-by-feature scaffolding)

Механика: каждый модуль — мини-приложение Laravel (свои `Controllers/`, `Models/`, `routes/`,
`views/`, `migrations/`) в папке `Modules/<Name>/`, автозагрузка через
`wikimedia/composer-merge-plugin` (`Modules/*/composer.json`), сервис-провайдер
`Nwidart\Modules\LaravelModulesServiceProvider`.

Зрелость/поддержка: активно поддерживается, v13.0.0 (март 2026) явно заявляет
«Laravel 13.x Compatibility», требует PHP ≥8.2. RAG:✅ (newreleases.io/project/github/nWidart/laravel-modules/release/v13.0.0,
github.com/nWidart/laravel-modules/composer.json, обращение 2026-07-11).

Trade-offs: быстрая механическая модуляризация существующего CRUD-кода, привычная команде
структура, готовые artisan-команды. Слабость — поощряет layer-by-type ВНУТРИ модуля
(Controllers/Models россыпью), не навязывает DDD-дисциплину (агрегаты, инварианты) — без
явной дисциплины поверх легко скатиться в big-ball-of-mud внутри каждого модуля.
[RAG:✅ search_deep, 2026-07-11 — источники: medium.com/@PixelKK, medium.com/@mohamadshahkhajeh, addwebsolution.com/blog/from-monolith-to-microservices-laravel-2025]

### 2. InterNACHI/modular (Composer-native, ближе к Laravel-конвенциям)

Механика: модули как почти-пакеты через стандартный Composer autoload + Laravel provider/alias
discovery; `php artisan make:module` + существующие `make:*` команды с флагом `--module`;
конвенционный auto-discovery для policies/Blade-компонентов/listeners/artisan-команд; миграции
модулей подхватываются автоматически без ручной проводки.

Зрелость/поддержка: релизы минимум до начала 2025, признан «альтернативным пакетом» в
материалах курса Laravel Daily по модулям и DDD; сообществные benchmark'и (PHP-FPM + wrk)
показывают лучшую устойчивость под нагрузкой при росте числа модулей по сравнению с
laravel-modules (который деградирует/ошибается при большом числе воркеров/модулей).
RAG:✅ (laravel-news.com/laravel-modular-package, github.com/InterNACHI/modular/releases,
обращение 2026-07-11). Явного заявления совместимости с Laravel 13 не найдено —
[UNVERIFIED — версия конкретно под Laravel 13 не подтверждена источником с датой].

Trade-offs: минимальный неопиньонированный скелет (меньше сгенерированных файлов, чем у
nWidart) — свобода накладывать свою DDD/bounded-context структуру; ближе к «обычному»
Laravel — ниже когнитивная нагрузка на команду; слабость — по состоянию на конец 2025 были
пробелы в интеграции с Vite (сторонние пакеты вроде Mora, 2026, закрывают этот разрыв).
[RAG:✅ search_advanced, 2026-07-11 — источники: laravel-news.com, github.com/InterNACHI/modular/releases, reddit.com/r/laravel/comments/1qmk121]

### 3. DDD-in-Laravel / «Laravel Beyond CRUD» (Spatie-школа)

Механика: чёткое разделение Domain (агрегаты, entity, value objects, domain services, domain
events — framework-agnostic) / Application (use-case команды+хендлеры, DTO) / Infrastructure
(репозитории, Eloquent-модели как чистые persistence-мапперы, внешние клиенты) /
Presentation (тонкие контроллеры, API resources). Это НЕ модульная упаковка сама по себе, а
слоистая дисциплина, применяемая ВНУТРИ каждого bounded-context модуля.

Зрелость/поддержка: устоявшийся паттерн в Laravel-сообществе 2025–2026, прямая аналогия
.NET/Java DDD-модульных монолитов (Modules/Orders/{Domain,Application,Infrastructure,
Presentation}). RAG:✅ (search_deep, 2026-07-11 — источники: medium.com/@mohamadshahkhajeh,
linkedin.com/posts/laynolldm — DDD/modular-monolith).

Trade-offs: PHP 8.3 (readonly properties, enums, улучшенные типы) хорошо ложится на
неизменяемые value objects и агрегаты — снижает случайную мутабельность. Требует
дисциплины и обучения команды (не «из коробки», как artisan-скаффолд); окупается там, где
бизнес-правила растут нелинейно (регуляторика, переходы, модерация) — что прямо соответствует
профилю Edufy (§B FSM, §C министерский контур).

### 4. Вертикальные слайсы (vertical slices) поверх bounded-context модулей

Механика: одна папка на use-case внутри `Application/` модуля — команда + хендлер +
валидатор + DTO (`Orders/Application/PlaceOrder/{PlaceOrderCommand, PlaceOrderHandler,
PlaceOrderValidator, OrderDto}`), вместо глобальных `Controllers/`, `Services/`, `Requests/`.

Зрелость/поддержка: явно рекомендуется современными гайдами по модульным монолитам как
дополнение (не замена) module-per-bounded-context — снижает cross-module утечки логики.
RAG:✅ (search_deep, 2026-07-11).

Trade-offs: держит код use-case фокусированным и тестируемым в изоляции; комбинируется с
DDD (слайсы живут поверх доменной модели, которая держит инварианты). Минус — при малом
количестве use-case'ов на модуль плодит папки без выгоды (не годится для тривиальных CRUD-
модулей).

### 5 (дополнительно, инфраструктура границ) — enforcement-инструменты

Найдено как критично важный слой поверх любой из методологий 1–4: **Pest architecture tests**
(правило «домен говорит с другим доменом только через Contracts») и **Deptrac** (статический
чекер архитектурных слоёв — кто кому может зависеть) в CI. Публичные примеры (Laracon sample
repo, реальный рефакторинг Mateus Guimarães) используют именно эту пару для
принудительного соблюдения границ модулей — без неё «200 модулей без автоматических проверок
границ дрейфуют обратно в ball of mud». RAG:✅ (search_advanced, 2026-07-11 — источники:
etrexio.com/cases/one-brain-many-experiences-helos-modular-monolith-for-multidomain-scale,
iflair.com/laravel-modular-monolith-the-powerful-architecture-you-need).

## Сравнительная таблица

| Методология | Границы | Тесты | Миграции | Совместимость Laravel 13 | Риски |
|:--|:--|:--|:--|:--|:--|
| nWidart/laravel-modules | Package-by-feature, папка-модуль = мини-приложение; границы механические (namespace), не архитектурные | Свои `tests/` на модуль возможны, но не навязаны | Свои `migrations/` на модуль, автоподхват через сервис-провайдер | v13.0.0 — явная заявленная поддержка Laravel 13.x, PHP ≥8.2 [RAG:✅, дата 2026-07-11] | Layer-by-type внутри модуля без доп. дисциплины → big-ball-of-mud; в community-бенчмарках деградация при росте числа модулей/воркеров [RAG:✅] |
| InterNACHI/modular | Composer-native, модуль ≈ локальный пакет; свобода накладывать свою DDD-структуру | Не навязывает, совместим с Pest/PHPUnit по модулям | Auto-discovery миграций без ручной проводки | Явного заявления под Laravel 13 не найдено [UNVERIFIED] | Пробелы интеграции с Vite (на конец 2025); моложе экосистемно, чем nWidart |
| DDD/Beyond CRUD (Spatie-школа) | Domain/Application/Infrastructure/Presentation слои ВНУТРИ модуля; агрегаты держат инварианты | `Modules/**/tests/{Unit,Feature}` по слоям, юнит-тесты домена framework-agnostic | Persistence — Infrastructure-слой, миграции per-module | Слой дисциплины, не пакет — совместимость определяется базовым Laravel 13 (нейтрально) | Требует обучения команды; без модульной упаковки сверху не даёт межмодульной изоляции сама по себе |
| Вертикальные слайсы (доп. к module-per-context) | Один use-case = одна папка (command+handler+validator+DTO) внутри `Application/` | Тест на слайс — узкая точная зона покрытия | Не затрагивает напрямую (уровень выше — модуль) | Нейтрально (архитектурный паттерн, не пакет) | Оверхед на тривиальных CRUD-модулях; не заменяет границы модуля, только структурирует use-case'ы внутри |
| Enforcement: Pest architecture tests + Deptrac | Формализуют «домен→домен только через Contracts» как CI-гейт | Прямая часть тестовой пирамиды (architecture tests) | Не применимо | Deptrac и Pest — независимы от версии Laravel, работают через статический анализ PHP | Без внедрения с самого начала — принятие постфактум дороже (придётся ретроактивно чистить нарушения границ) |

## Критерии для ADR P5

1. Совместимость с философией CoreX-модулей (`Ecosystem_Tech_Radar.md`) — пакетные границы,
   явные контракты, «не изобретать ядро дважды» — насколько кандидат ей соответствует.
2. Готовность к multi-tenant/multi-school изоляции данных Edufy (§A, D5) — насколько легко
   методология сочетается с per-tenant/per-context схемой БД (отдельные миграции на модуль —
   плюс всем 4 кандидатам).
3. Стоимость внедрения enforcement-слоя (Pest architecture tests / Deptrac) на старте vs
   постфактум — рекомендация research: внедрять с P0 реализационных планов-потомков, не
   откладывать (риск отложенного enforcement подтверждён кейсом).
4. Заявленная и проверенная совместимость с Laravel 13.8 / PHP 8.3 конкретного пакета
   (nWidart подтверждён; InterNACHI — не подтверждён явно, риск для reuse-вердикта).
5. Соответствие профилю Edufy: высокая доля растущих регуляторных/процессных инвариантов
   (§B FSM, §C министерский контур) — усиливает вес DDD-слоя (Domain/Application/
   Infrastructure) поверх любой пакетной модульности, а не выбор «либо-либо».
6. Возможность прогрессивной миграции (extraction в модуль постепенно, не rewrite) —
   подтверждена практикой (Mateus Guimarães case) как рабочий путь для уже существующей
   кодовой базы Edufy v2 (не greenfield).
7. Операционная простота: один deployable-артефакт, один CI/CD pipeline (не distributed
   systems overhead) — все 4 методологии совместимы с этим требованием axioma-doctrine
   (монолит-first).

## Sources

1. Perplexity `search_deep`, «Laravel large-scale modular monolith architecture best practices
   2025 2026...», обращение 2026-07-11 — синтезированный ответ с источниками:
   - https://medium.com/@PixelKK/taming-laravel-monoliths-with-modular-architecture-980ff1f4cd08
   - https://medium.com/@mohamadshahkhajeh/architecting-laravel-the-right-way-modular-monoliths-done-right-%EF%B8%8F-62d30a8b0efd
   - https://www.addwebsolution.com/blog/from-monolith-to-microservices-laravel-2025
   - https://www.linkedin.com/posts/laynolldm_ddd-domaindrivendesign-modularmonolith-activity-7418948758949797888-lY5u
   - https://github.com/orgs/community/discussions/162375
2. Perplexity `search_advanced` (web), «nWidart/laravel-modules Laravel 12 13 support version
   compatibility packagist 2026», обращение 2026-07-11.
3. Perplexity `search_advanced` (web), «InterNACHI/modular Laravel package alternative
   laravel-modules 2025 features», обращение 2026-07-11 — источники:
   - https://laravel-news.com/laravel-modular-package
   - https://github.com/InterNACHI/modular/releases
   - https://www.reddit.com/r/laravel/comments/1qmk121/package_laravel_modular_a_professional/
4. Perplexity `search_advanced` (web), «nwidart laravel-modules Laravel 13 compatibility 2026
   packagist composer.json require», обращение 2026-07-11 — источники:
   - https://newreleases.io/project/github/nWidart/laravel-modules/release/v13.0.0
   - https://github.com/nWidart/laravel-modules
   - https://github.com/nWidart/laravel-modules/blob/master/composer.json
5. Perplexity `search_advanced` (web), «large scale Laravel monolith case study modular
   architecture production SaaS boundaries testing migrations deployment», обращение
   2026-07-11 — источники:
   - https://etrexio.com/cases/one-brain-many-experiences-helos-modular-monolith-for-multidomain-scale
   - https://www.iflair.com/laravel-modular-monolith-the-powerful-architecture-you-need/
6. Внутренний факт (не переисследовался): `02-Knowledge/00-Strategy/Ecosystem_Tech_Radar.md`
   §«PHP/Laravel (ядро CoreX)» — прецедент пакетной модульности CoreX, использован только как
   контекст «что уже есть у нас», reuse-вердикт против него — предмет P5.
