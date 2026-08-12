---
id: D99
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**LLM-провайдер и метеринг — за портами, драйверов в фазе нет.** `AiCore\Contracts\LlmPort` с фейковым драйвером для тестов и конфигурационным deny в проде; `MeteringPort` с единственной реализацией «факты прогона пишутся полями `ai_tasks` (`model`/`tokens_in`/`tokens_out`/`latency_ms`)» — второй носитель метеринга не заводится. Ни один домен-модуль не вызывает LLM напрямую (arch-тест: импорты SDK провайдера только внутри `Modules/AiCore/src/Infrastructure/Llm`). **Прод-выкат контура без сконфигурированного LLM-драйвера запрещён — релизный гейт. Consequences:** до вердикта владельца по клиенту (OQ-18) AI-функции в проде недоступны — осознанная цена за то, что смена клиента остаётся точечной заменой драйвера, а не переписыванием контура; пакет ControLLM не существует, поэтому метеринг остаётся своим до его появления (приём D21)

## Почему

Радар экосистемы называет Prism «обязательным нижним слоем и точкой метеринга ControLLM», но факт разошёлся: `prism-php/prism` — последний тег v0.100.1 (2026-03-20), сообщество фиксирует отсутствие сопровождения с марта 2026; `laravel/ai` — first-party SDK Laravel 13 (релиз 2026-03-17, PHP 8.3+), покрывающий генерацию, tool-calling, эмбеддинги и отдающий `Usage(promptTokens, completionTokens, …)`. Каталогов `controllm`/`tariffler` в `~/projects/packages` нет — оба числятся build-new. RAG:✅ 2026-08-07, perplexity «Prism PHP latest version 2026 Laravel 13 vs laravel/ai» (packagist.org/packages/prism-php/prism · laravel.com/docs/13.x/ai-sdk · reddit r/laravel «Prism PHP unmaintained») + context7 `/laravel/ai` (поверхность `Usage`/`TextResponse`); RAG:— (repo-grounded: `Ecosystem_Tech_Radar.md`:116/117/143; fs-скан `~/projects/packages/` 2026-08-07)
