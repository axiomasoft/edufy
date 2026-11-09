---
parent: "[[05_AI]]"
type: guideline
tags: [edufy, ai, agents, subagents, workflow, guideline]
created: 2026-06-23
---

# Guideline: субагенты и workflow в edufy

Как edufy использует субагентов и Workflow-оркестрацию. Операционализирует
скилл `php:laravel-subagents` + уроки overnight-прогона под канон проекта.
Контекст и референсы — [[agent-system-references]].

> [!info] Артефакты в репозитории
> - Агенты: `.claude/agents/edufy-{slice-builder,test-writer,reviewer}.md`
> - Workflow: `.claude/workflows/edufy-dev-loop.js`
> - Review-gate хук: `.claude/hooks/review-gate.sh` + `.claude/review-gate.env.ini`

## Когда вообще звать субагентов

Ценность субагента — **изоляция контекста и свежий взгляд**, не параллелизм.
Порог (из `php:laravel-subagents`):

- **Да:** задача ≥3 доменов/слоёв; целая фича (миграции→модели→логика→роуты→тесты);
  широкое исследование десятков файлов; ревью рискованного (авторизация, деньги,
  миграции с данными).
- **Нет (важнее триггеров):** мелкая/средняя правка — один-два слоя, багфикс,
  поле, рефактор одного слоя — делай напрямую. Принудительная декомпозиция мелочи
  = налог: токены растут, контекст теряется, качество не выигрывает.

Архитектурный код (контракты, модели, ключевые Actions) пиши сам в основном
контексте — там сосредоточено знание ТЗ. Не пинь дешёвые модели на фундамент.

## Проектные агенты

Преднагружены архитектурными скиллами через нативное поле `skills:` (Claude Code
≥2.0.43, детерминированный preload). Канон access-layer сохраняется. Команду
запуска задаёт этот guideline, не текст сгенерированной карточки агента.

| Агент | Роль | Когда звать |
|:--|:--|:--|
| `edufy-slice-builder` | реализатор среза (route→Action/Repository→DTO→policy), коммитит в текущую ветку, тесты не пишет | на реализацию вертикального среза |
| `edufy-test-writer` | тесты по готовому коду, итерирует до зелёного через `tools/bin/suite` или `tools/bin/test` | после реализации среза |
| `edufy-reviewer` | read-only ревью с упором на слой доступа + корректность/авторизация | после каждой единицы реализации |

Плагин swissknifeman даёт ещё `Explore` (read-only исследование), `Plan`
(архитектурный план), `system:code-coordinator` (межпроектный анализ),
`php:laravel-reviewer`/`php:laravel-test-writer` (общие, Pest-ориентированные —
для edufy предпочитай проектные `edufy-*`).

## Workflow `edufy-dev-loop`

Исполняет список срезов последовательно на одной ветке: по срезу
**impl → tests-to-green → review-gate**, circuit-breaker, финальный verify.

**Скоуп решает человек** и передаёт через `args` (workflow исполняет, а не
придумывает продуктовый объём):

```js
args = {
  branch: 'feat/<имя-прогона>',   // одна ветка на весь прогон
  base: 'main',                    // база для diff/review
  max_slices: 3,                   // хард-кап (переживает resume)
  slices: [
    { id: 'catalog-read-api', title: '...', domain: 'Catalog',
      goal: '...', acceptance_criteria: '...', skills: ['php:...'] },
  ],
}
```

Запуск: оркестратор зовёт Workflow с `{ name: 'edufy-dev-loop' }` и этим `args`,
или скилл `/edufy-dev-loop`. Перед запуском обычно: инлайн собрать список срезов
(можно отдельным проходом по docs), показать пользователю, и только потом гнать.

## Уроки overnight-прогона (зашиты в workflow — соблюдай и вручную)

1. **Один branch на прогон, НЕ ветка-на-срез.** Агенты-реализаторы не делают
   `checkout base` перед новой веткой → срезы складываются стопкой, поздний уходит
   от древнего коммита. Все срезы — последовательно на ОДНОЙ ветке (или
   worktree-изоляция с явной базой). Агенты ветки не создают/не переключают.
2. **Хард-кап числа срезов держи литералом в скрипте.** `args` на resume может не
   долететь → `slice(0, undefined)` = без лимита. В `edufy-dev-loop` дефолт
   `DEFAULT_MAX` зашит константой.
3. **Синтез бэклога — два шага.** Один агент с тяжёлой вложенной schema залипает в
   retry-петле. Решение: free-text синтез (без schema) → крошечный `effort:low`
   пасс структуризации.
4. **Фиддли-setup делай инлайн сам** (Filament install, разовая обвязка). Workflow —
   на повторяемую часть (срезы по доменам).
5. **Circuit-breaker.** 2 не-зелёных среза подряд → стоп, в отчёт. Не закапывайся.
6. **Параллель — только для независимого по файлам.** Срезы на одной ветке делят
   рабочее дерево → строй последовательно. Пересечение по файлам без worktree =
   конфликт.

## Review-gate (SubagentStop)

`.claude/hooks/review-gate.sh` гоняет лёгкую проверку на завершении субагента.
Режим в `.claude/review-gate.env.ini`: `off | warn | strict` (по умолчанию
**warn** — advisory, не блокирует). Дефолтная проверка — `tools/vendor/bin/pint --test --dirty`.
Статический архитектурный контроль выполняется через `php tools/tests/static-arch/run.php`
и `php tools/bin/workspace check`. `strict` блокирует
завершение (exit 2) до починки. Это deterministic-страховка поверх
агента-ревьюера, не замена ему.

## Жёсткие гейты edufy (для агентов и workflow)

- Тесты (apps-per-service монорепо, ADR-006):
  - На хосте — `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]` (или `--batch <tuples.json>`).
  - В контейнере `tools` — `php tools/bin/test module <Module> --suite <unit|application|integration> [--filter=<regex>]` и `php tools/bin/test service <service> --suite <boot|component>`.
  - Прежние команды `scripts/test-artisan.php`, `scripts/run-test-artisan.php`, `make test-preflight` и `make test` выведены из эксплуатации.
- Платформа в `apps/*/composer.json` и `tools/composer.json` — `php: ^8.5`.
- Стек — Pest (`pestphp/pest`) поверх PHPUnit. Каждый модуль тестируется изолированно из `apps/<service>/vendor` с собственной тестовой БД `edufy_<TEST_RUN_ID>_test`.
- Архитектура и контракты: `php tools/bin/workspace check`, `php tools/bin/contracts check`, `php tools/tests/static-arch/run.php`, `tools/vendor/bin/pint --test`. Новая схема — новой миграцией в `modules/<service>/<Module>/database/migrations/`; исторические миграции не переписывать.
- `.env` залочен хуком — не читать/не править.
- Канон access-layer: тонкий контроллер → Action (запись) / Repository (чтение) →
  DTO/Resource; мутации под `DB::transaction()`; авторизация через policy/gate и `AzGuard`.
- НЕ push, НЕ PR-merge, НЕ release без явного поручения пользователя. Каждый прогон — на своей ветке.

## Чеклист

- [ ] Порог субагентов проверен (крупная задача), иначе делал напрямую.
- [ ] Исследование — Explore-агентам; архитектурный код — сам.
- [ ] Прогон на ОДНОЙ ветке; хард-кап задан и переживает resume.
- [ ] Каждая единица прошла `edufy-reviewer`; тесты зелёные через `tools/bin/suite`.
- [ ] Параллель только по независимым файлам (иначе worktree/последовательно).
- [ ] Находки ревью исправлены точечно, без перегенерации с нуля.
