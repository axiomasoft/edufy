---
tags: [edufy, research, plan-artifact]
created: 2026-07-07
---

# R-05 — Монетизация: бенчмарки цен, metered-AI паттерны, черновик осей тарифов

> Дополняет `docs/01_Business/Монетизация.md` (as-is, писалась под B2C AI-репетитора) и
> фундамент D14/D16 (оси A/B/C приняты, не пересматриваются). Задача — наполнить оси
> рыночными цифрами-ориентирами и ловушками. 11 поисков perplexity-web (search).

## Summary

Школьный EdTech в РФ и мире расходится на два непересекающихся ценовых слоя:
(1) **платформа** — почти всегда per-seat/per-student subscription или гос-контракт
без публичного прайса (РФ); (2) **AI-мощности** — отдельный метр поверх платформы,
почти нигде не смешивается с ней в одну строку счёта. Практика за пределами EdTech
(Intercom, Zendesk, GitHub, Salesforce) единообразно тарифицирует AI по **исходу
действия агента** (resolution/conversation/premium request), не по сырым токенам, и
почти везде — **hybrid: месячный грант + overage**. Главная системная ловушка рынка
2025–2026 — bill shock от auto-billed overage без потолка (Zendesk с января 2026)
и «раздутые» определения resolution, инфлирующие счёт на 15–30%. Фундамент Edufy
(оси A/B/C) архитектурно на верном треке относительно индустрии — ключевой пробел
это отсутствие явного дизайна bill-shock guardrails (caps/alerts/circuit breaker)
на уровне ТЗ.

## Бенчмарк-таблица цен

| Платформа | Модель | Цена | Что входит | AI отдельно? | Источник / дата |
|:---|:---|:---|:---|:---|:---|
| Дневник.ру (B2C моб. прил.) | подписка/мес | рост тарифа 149→499 руб/мес; ~1 599 руб/год за ребёнка | доп. функции моб. приложения (браузерный базовый функционал бесплатен) | нет отдельного AI-метра | новостные упоминания без единого первоисточника — **[UNVERIFIED]**, снято 2026-07-07 |
| Дневник.ру / Учи.ру / Сферум (B2B школы, РФ) | госзакупка 44-ФЗ/223-ФЗ, контракт | не публикуется; определяется региональным контрактом | журнал/сервисы по ТЗ контракта | AI не выделяется отдельной строкой публично | нет единого публичного прайса, ЕИС zakupki.gov.ru; проверено 2026-07-07 |
| MagicSchool AI — Teacher Plus | per-teacher subscription | $12.99/мес; $8.33/мес при годовой оплате (~$100/год) | безлимит генераций + история | нет — включено в тариф | curriki.org/magic-school/, обзор 2025, снято 2026-07-07 |
| MagicSchool AI — District Enterprise | per-student/year, quote-based | ориентир ~$3–4/студент/год | SSO, SIS/LMS интеграции, district dashboard | нет — включено в per-student цену | curriki.org/magic-school/, 2025 |
| Khanmigo (Khan Academy) — District add-on | per-student/year add-on к бесплатной платформе | ~$15/студент/год (база); Oklahoma pilot 2025–2026: $1.50–$3.00/студент (субсидия) | AI-репетитор для учеников + отчётность | да — явный add-on поверх бесплатного контента | khanacademy.org/schools/pricing; blog.khanacademy.org, снято 2026-07-07 |
| Khan Academy Districts — Enterprise Starter | per-student/year (без AI) | $10/студент/год (≤1000 лицензий) | базовая платформа без Khanmigo | AI отдельно (+$15/студент/год) | khanacademy.org/schools/pricing, 2026-07-07 |
| ClassDojo | школа бесплатна навсегда; family add-on платный | школа: $0; ClassDojo Plus (семьи): $7.99/мес, $39.99/6мес, $59.99/год (US) | базовый функционал школы бесплатен; Plus — отчёты, AI homework help, контент-библиотека (семьям) | AI homework help — только в платном Plus у семей, не у школы | help.classdojo.com, classdojo.com/plus, apps.apple.com, снято 2026-07-07 |
| Google Gemini for Education | per-user add-on к Workspace | Google AI Pro for Education ~$30/user/мес (годовой контракт, с 1.09.2025); Gemini AI Pro add-on ~$20/user/мес; Workspace Plus $6/user/год (с окт.2025/фев.2026) | AI-функции (Gemini 2.5 Pro, deep research, NotebookLM) поверх базового Workspace | да — явный платный add-on | edu.google.com, knowledge.workspace.google.com, pricetimeline.com, снято 2026-07-07 |
| ChatGPT Edu (OpenAI) | институциональная лицензия, per-seat | не публикуется, contact sales; ориентир Team/Enterprise $20–40/user/мес с edu-скидкой | продвинутые модели, tools, admin controls | цена уже AI-инклюзив, отдельного метра в паблике нет | университетские кейсы 2025–2026, точные цифры — **[UNVERIFIED]** |

*(9 строк, все с URL/датой снятия или явной пометкой [UNVERIFIED].)*

## Metered-AI паттерны (вне EdTech)

1. **Intercom Fin AI Agent** — единица: resolved conversation (successful resolution/handoff).
   $0.99/resolution; минимальный пол 50 resolutions/мес (~$49 база). Поверх seat-тарифов
   helpdesk (Essential/Advanced/Expert). Защита от bill shock: минимальный пол, но явного
   потолка/алертов в паблике не описано — риск роста счёта пропорционально росту
   AI-resolution rate. Источники: minami.ai/blog/intercom-fin-ai-agent-pricing,
   saaspricepulse.com/blog/intercom-pricing-2025-complete-guide (2025–2026).

2. **Zendesk AI agents** — единица: Automated Resolution (AR), засчитывается, если тикет
   неактивен 72ч после AI-обработки. Committed-тариф $1.00–1.50/AR по объёму, PAYG
   $2.00/AR. Free-пул 5/10/15 AR на seat в зависимости от плана Suite. **С января 2026
   overage auto-billing без потолка** (раньше требовал ручной активации) — прямой
   прецедент bill shock «by design». Независимые разборы: 72ч-авто-резолюция завышает
   счёт на 15–30% против «строгого» определения resolution. Источники: richpanel.com/learn/zendesk-pricing,
   getmacha.com/blog/zendesk-ai-pricing-complete-breakdown-by-plan-2025.

3. **GitHub Copilot Business** — seat $19/мес включает пул «premium requests»
   (модели с множителем 5×/20× съедают пул быстрее). Overage управляется явной
   admin-политикой: budget threshold-алерты (75/90/100%), опция «disabled» = жёсткий
   стоп при исчерпании — **лучший найденный пример explicit bill-shock guardrail**
   в проанализированных паттернах. Источник: docs.github.com/.../github-copilot-premium-requests, 2025–2026.

4. **Salesforce Agentforce** — два несмешиваемых SKU: (а) $2/conversation, предоплата
   пакетами; (б) Flex Credits $500/100 000 кредитов, метеринг по действию агента.
   Явная политика вендора — не комбинировать модели в одном org. Источники:
   salesforce.com/agentforce/pricing/, salesforce.com/news/press-releases/2025/05/15/agentforce-flexible-pricing-news/.

5. **MagicSchool / Khanmigo (EdTech-контраст)** — AI **не выставляется отдельным
   метром пользователю**: per-student/year грант включает неограниченное использование
   внутри тарифа (Plus — «unlimited generations»). Метеринг спрятан на стороне вендора,
   потребитель видит только seat/student-цену. Контраст с паттернами 1–4 (support/dev
   домены), где метр виден клиенту напрямую.

6. **Общий паттерн рынка 2025–2026 (fluxrate.co, синтез)** — большинство серьёзных
   B2B SaaS перешли от «AI included в flat-плане» к hybrid (seat/plan + included
   quota + overage), потому что топ 5–15% пользователей потребляют 10–50× токенов
   медианного — под flat-ценой это убыточно. Маржа: pass-through с наценкой —
   35–55% gross margin; AI внутри подписки — 60–75%, но с риском для маржи на
   тяжёлых юзерах. Архитектурные safeguards, называемые системными (не опциональными):
   hard/soft caps, threshold-алерты, circuit breaker на аномальные всплески, usage
   dashboard с burn rate, нормализованные единицы (не сырые токены) в счёте.

## Ловушки

- **Bill shock при переходе flat→usage** — задокументированы случаи роста счёта с
  ~$120/мес до $800–900/мес без caps/алертов (fluxrate.co). Для Edufy: `feature_usages`
  должен обязательно поддерживать soft/hard cap + threshold-notification ДО первого
  B2B-контракта, не как доработка после инцидента.
- **Auto-billed overage без потолка** (Zendesk, с 2026) — расходится с осью B фундамента
  («лимиты/алерты против bill shock», «авто-докупка» — в фундаменте предполагается
  явный consent на докупку, не автоматический безлимитный overage). Помечаю как
  анти-паттерн для копирования, не как референс.
- **Раздутое определение единицы списания** — Zendesk 72ч-авто-резолюция инфлирует
  счёт на 15–30% против строгого критерия. Для `ai_tasks` как единицы списания
  (принято фундаментом) — нужна чёткая, объяснимая клиенту дефиниция «что считается
  завершённым запуском агента», иначе повторение той же жалобы рынка.
- **Token resale margin** — прямой pass-through токенов с наценкой даёт лишь
  35–55% GM; включение AI в подписку без метра даёт 60–75% GM, но подвергает
  вендора risk на power-law юзерах. Hybrid (грант + overage) — синтез рынка,
  совпадает с осью B фундамента (месячный грант + overage) — подтверждение, не
  новая информация.
- **Закупочная специфика школ РФ (44-ФЗ/223-ФЗ), 1 абзац.** С 2025–2026 усилен
  нацрежим и приоритет реестрового ПО (ПП №1875, №1236, №1937 от 28.11.2025) —
  для гос-школ архитектура должна допускать on-prem/частное облако и регистрацию
  в реестре отечественного ПО; коммерческий контур (частные школы, B2C) вне этого
  требования и остаётся в фокусе D11. Публичного прайса для B2B-школ РФ (Дневник.ру/
  Учи.ру/Сферум) нет — цены только в конкретных региональных контрактах ЕИС.

## Кандидаты-оси тарифной сетки Edufy (черновик — вход P6)

**Ось A — платформа-подписка (as-is + рынок):**
- B2C семейные тарифы (990–4 990 руб/мес) — не трогать, вне скоупа P1.5.
- B2B per-seat as-is (Pilot 800 / School 650 / Enterprise от 500 руб/ученик/мес)
  **уже включает AI-репетиторство в цене** — это отличается от MagicSchool/Khanmigo,
  где platform-tools и AI-add-on разделены. Рыночный ориентир для «платформа
  без AI» существенно ниже as-is (MagicSchool District ~$3–4/студент/**год** ≈
  25–33 руб/мес) — сигнал: если Edufy решит разделить платформенный и AI-слой
  (согласуется с осью B), platform-only цена может быть ниже текущей per-seat,
  а AI выставляться отдельно по грантам/overage. Решение — фаза P6, не здесь.
- White-label as-is (150 000 руб setup + SaaS) — по порядку величины сопоставимо
  с enterprise custom-quote паттерном (MagicSchool/Khanmigo Enterprise — тоже
  quote-based, публичных цифр нет).

**Ось B — AI-кредиты (metered, `bil_credit_entries`, единица — `ai_tasks`):**
- Единица списания «запуск агента» соответствует индустриальному паттерну
  «resolution/conversation/premium request» (Intercom/Zendesk/GitHub/Salesforce) —
  подтверждение выбранной архитектуры.
- Ценовой ориентир **не** копировать 1:1 из support-домена ($0.99–2.00/resolution) —
  себестоимость AI-задачи Edufy уже посчитана в `Монетизация.md` §4.1 (65–75 руб/час
  MVP → 15–20 руб/час Фаза 2); единицу `ai_tasks` нужно ценить от этой себестоимости,
  не от чужого рынка.
- Месячный грант в тарифе (`feature_plan` reset) — рыночно валидный паттерн
  (Zendesk free-AR-пул 5/10/15 на seat; MagicSchool unlimited внутри Plus).
  Для Edufy — грант в ai_tasks/мес, дифференцированный по тарифу (as-is B2C
  Базовый/Стандарт/Премиум уже различаются лимитом минут — прямой аналог).
- Bill-shock guardrails — **обязательны в ТЗ P6**, не опция: soft/hard cap,
  threshold-алерты (аналог GitHub 75/90/100%), явный consent на авто-докупку
  (не Zendesk-style безлимитный auto-overage).

**Ось C — entitlements (`feature_subscribables` as-is):**
- Индустрия 2025–2026 сходится на иерархии override: plan → segment → account →
  user, с data-driven entitlement-слоем отдельно от feature-flags (kaiten.sh,
  getlago.com, truto.one). As-is схема Edufy (`feature_plan` + `feature_subscribables`
  per-клиент override) уже соответствует уровню «account-level override» этой
  иерархии — архитектурно на верном треке.
- Возможное улучшение для P6: audit trail на override (кто/когда/почему включил
  фичу конкретному клиенту вручную) — индустриальная best practice, в текущей
  схеме as-is не описана явно.

**Расхождения с фундаментом (не решать здесь, только пометить):**
1. Рынок (MagicSchool/Khanmigo) в основном на **per-student/year**, Edufy B2B —
   per-seat/**month**. Периодичность оплаты — открытый вопрос P6.
2. Zendesk-style безлимитный auto-overage прямо противоречит духу оси B
   («лимиты/алерты против bill shock») — фундамент уже интуитивно на правильной
   стороне рынка, зафиксировать это явно как принцип ТЗ P6.
3. Google/OpenAI — AI-тариф per-user (все юзеры домена), не per-feature toggle;
   ось C Edufy сложнее (гранулярный toggle по фиче на клиента). Упростить ли
   UX тарифов до per-user AI-тира или оставить гранулярным — вопрос P6, не P1.5.
4. Госзакупки РФ (44-ФЗ/223-ФЗ, реестр ПО) как отдельный сегмент вообще не
   присутствуют в D11 (D11: частные школы → B2C/репетиторство → госшколы-интеграция
   — госшколы уже в roadmap, но архитектурное требование «реестр/on-prem» для них
   не обсуждалось). Расхождение зафиксировать для будущей фазы, если Edufy пойдёт
   в госзаказ.

## Sources

- lp.uchi.ru/prices
- curriki.org/magic-school/ (2025)
- khanacademy.org/schools/pricing
- blog.khanacademy.org/oklahoma-districts-invited-to-join-ai-powered-learning-initiative-backed-by-local-philanthropy/
- minami.ai/blog/intercom-fin-ai-agent-pricing
- saaspricepulse.com/blog/intercom-pricing-2025-complete-guide
- richpanel.com/learn/zendesk-pricing
- getmacha.com/blog/zendesk-ai-pricing-complete-breakdown-by-plan-2025
- docs.github.com/en/billing/concepts/product-billing/github-copilot
- docs.github.com/de/enterprise-cloud@latest/billing/concepts/product-billing/github-copilot-premium-requests
- salesforce.com/agentforce/pricing/
- help.salesforce.com/s/articleView?id=004811240
- salesforce.com/news/press-releases/2025/05/15/agentforce-flexible-pricing-news/
- fluxrate.co/blog/usage-based-billing-for-ai-companies
- zakupki-portal.ru/novosti/main-news/obzor-postanovleniya-pravitel-stva-rf-ot-28-11-2025-1937-zakony-44-fz-i-223-fz-12-02-2026/
- garant.ru/ia/opinion/author/syromaho/1924708/
- finkont.ru/blog/zakupki-u-edpostavshchika-i-informatsionnoe-obespechenie-s-1-iyulya-2025-chto-izmenilos/
- mbschool.ru/seminars/64811/
- help.classdojo.com/hc/en-us/articles/205924206
- classdojo.com/plus/
- apps.apple.com/cr/app/classdojo/id552602056
- app.sensortower.com/overview/552602056
- edu.google.com/intl/ALL_us/ai/gemini-for-education/
- knowledge.workspace.google.com/admin/getting-started/editions/google-workspace-for-education-pricing-and-licensing
- pricetimeline.com/news/102
- ctl.aui.ma/gen-ai-resource-center/dedicated-educational-platforms-resources/
- kaiten.sh/blog/entitlements-vs-feature-flags
- getlago.com/blog/feature-entitlements
- stackbe.io/blog/entitlements-over-feature-flags/
- docs.reflag.com/product-handbook/feature-entitlements
- truto.one/blog/per-customer-api-mappings-3-level-overrides-for-enterprise-saas/
- vladimirsiedykh.com/blog/saas-entitlement-architecture-b2b-products

Все поиски выполнены через `mcp__perplexity-web__search` (WebFetch/WebSearch не потребовались).
