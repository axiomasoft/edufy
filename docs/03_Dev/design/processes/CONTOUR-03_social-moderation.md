---
tags: [edufy, design, contour, social, moderation]
created: 2026-10-28
status: draft
item: P5.3
---

# CONTOUR-03 — социальная модерация (черновик не доходит до драйвера)

Контур хозяина `Social`. Новых имён нет. События, которые код зовёт после допуска, уже зарегистрированы: `social.post.published` и `social.post.promoted` версии 1. Статусы драйвера — `PostPublicationStatus`: `pending`, `published`, `hidden`. Операция `moderation.prescreen.request` (вердикты `allowed`, `held`, `rejected`) в контракте moderation есть; `modules/community/Social` её не вызывает. Системный прогон нескольких сервисов в этот документ не входит.

Сейчас каталог `apps/community/bootstrap/catalog/capabilities.json` держит вход закрытым: `community.application.resolvers.actorresolver.resolve`, `community.application.posts.publishpost.handle`, `community.application.posts.promotepost.handle`, `community.application.posts.promotepost.confirm` и `community.application.socialevents.publish` имеют `available: false`. `community.package.sockit` тоже закрыт: исходника пакета нет. Пока так, черновик, prescreen, публикация, удержание и отказ вердиктом не исполняются: действие падает `CapabilityUnavailable` до драйвера и до outbox.

## Участники

| Участник | Роль в контуре | Контракт |
|---|---|---|
| community Social | Хозяин действий `PublishPost` и `PromotePost`. Сегодня каталог их не допускает | закрытые capability выше; после допуска — события v1 |
| SocKit через `SocialPort` | Носитель поста. Боевой драйвер не зарегистрирован: пустой `social.driver` бросает `LogicException` до записи. В тестах драйвер `fake` | `publish` / `hide` / `restore`. HTTP публикации в `contracts/community` нет; чтение уже опубликованного — `community.public_posts.read` |
| moderation | Контракт prescreen для других хозяев | `moderation.prescreen.request`. Подписчиков у событий Social нет |
| identity, school | Порты аккаунта, возраста, должности и консента. До `actorresolver.resolve` код до них не доходит | локальные порты Social, без нового имени операции |

Официальную новость (`asServiceActor`) код пускает только админу, директору и методисту. Несовершеннолетний не публикует на `school_public` и `platform_announcements`. Эти проверки стоят за закрытым `actorresolver.resolve`.

## Последовательность

1. `PublishPost::handle` и `PromotePost::handle` первым делом резолвят актора. Каталог отвечает `CapabilityUnavailable` на `community.application.resolvers.actorresolver.resolve`. Драйвер не вызывается, строки `soc_post_meta`, `soc_post_promotions` и outbox нет.
2. `PromotePost::confirm` закрыт отдельно: `community.application.posts.promotepost.confirm`. Чужой id продвижения не читается.
3. Прямой `SocialPort::publish` при пустом `social.driver` бросает `LogicException` («Social contour driver is not configured») до поста.
4. Код за допуском, который каталог сегодня не открывает: возраст и должность, консент `media_publication`, затем одна транзакция. `PublishPost` пишет статус `published` и одну строку `social.post.published` (`post_ref`, `surface`, `school_id`). `PromotePost::handle` только создаёт строку с пустым `sockit_post_ref`. `confirm` публикует копию на `school_public` и одну строку `social.post.promoted` со `status=published`; повтор возвращает ту же мету. Тела поста в payload нет.
5. Решение `hide` зовёт `SocialPort::hide` и ставит `hidden`. Имени `social.post.withdrawn` в реестре нет. Подписчиков у обоих событий нет, маршрута `social.post.*` в notifications нет.

Таймаут и потеря ответа `moderation.prescreen.request` на этом пути не возникают: вызова нет.

## Инварианты

- Закрытый `actorresolver.resolve` не создаёт пост и не пишет `social.post.published` или `social.post.promoted`.
- Закрытый `promotepost.confirm` не подтверждает продвижение и не зовёт драйвер.
- Пустой `social.driver` не создаёт пост, даже если вызвать порт мимо действия.
- После допуска, которого сейчас нет: одна успешная `PublishPost` — одна строка `social.post.published` версии 1; продвижение до `confirm` не пишет `social.post.promoted`; повторный `confirm` не добавляет событие и не пишет вторую `social.post.published`.

## Отказы

| Отказ | Где доказано |
|---|---|
| `PublishPost` и `PromotePost::handle` падают на `actorresolver.resolve`; `confirm` — на `promotepost.confirm`; драйвер и оба события пусты | `modules/community/Social/tests/Feature/Contours/SocialModerationContourTest.php` |
| Пустой `social.driver`: `SocialPort::publish` не пишет пост | тот же файл |
| Ученик, родитель, UUID агента, консент, чужая школа, повтор `confirm` на живых моделях identity/school | `modules/community/Social/tests/Feature/CommunicationActorBoundaryTest.php`, `modules/community/Social/tests/Feature/PostMetaGatesTest.php` — ledger `pending:community.communication-acceptance`, этот suite их не исполняет |
| Решение `hide` → `hidden`; повтор того же решения; конфликт не прячет удержанный пост | `modules/community/Social/tests/Feature/ConsentRevocationReviewTest.php` — тот же pending |
| `SocialPort::hide` на фейковом драйвере переводит `published` в `hidden` | `tests/Feature/Invariants/Communications/Inv38_InheritedHidePortTest.php` |

Вызов `moderation.prescreen.request`, вердикты `allowed` / `held` / `rejected`, таймаут и потеря ответа провайдера — не путь `modules/community/Social`. Сквозной compose Social → Moderation в этот контур не входит.

## Наблюдаемость

- Отказ входа — `CapabilityUnavailable`: операция `community.application.resolvers.actorresolver.resolve` или `community.application.posts.promotepost.confirm`, причина каталога `Owner integration pending; business protocols are unavailable.` Счётчик `publish` драйвера остаётся 0.
- Отказ драйвера — `LogicException` с текстом `Social contour driver is not configured`.
- После допуска outbox публикации был бы `name=social.post.published`, `schema_version=1`, `actor_type=user`, payload без тела. Продвижение — `social.post.promoted` и `status=published`. Сегодня этих строк нет, потому что вход закрыт.
- Реестр: `subscribers` пуст. Отдельного журнала prescreen у Social нет.

## Безопасность

- Каталог не даёт дойти до публикации, продвижения и события, пока owner-интеграция не открыта. Обход — прямой порт; без драйвера он тоже не пишет пост.
- За допуском публикация только от существующего пользователя. Агент не становится автором. Сервис-актор — админ, директор или методист этой школы. Несовершеннолетний не попадает на `school_public` и `platform_announcements`.
- Публичные метаданные ребёнка требуют текущий `media_publication` до драйвера. В outbox нет текста поста.
- Social не запрашивает вердикт prescreen и не подставляет его в статус. `community.package.sockit` закрыт, пока нет исходника пакета.
