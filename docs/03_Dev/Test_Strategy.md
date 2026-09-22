---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - testing
  - quality
created: 2026-06-10
---

# ✅ Test Strategy — Edufy

> [!info] Связанные документы
> ← [[Архитектура и стек]] | ← [[Agent_Design]] | ← [[Eval_Design]] | ← [[Security_Design]]

> [!note] Граница с evals
> Недетерминированное качество AI (HTR, педагогика, кризис) измеряет [[Eval_Design]]. Этот документ — про детерминированный код: harness, API, consent-логика, биллинг. Harness тестируется **без** модели (fake LLM/VLM/STT).

---

## 1. Пирамида (целевые пропорции)

| Уровень | Доля | Инструменты | Что покрывает |
|:---|:---:|:---|:---|
| Unit | ~70% | Pest (PHP), Vitest (TS) | Consent-gate, FSM сессии, дифф-фильтр, бюджеты агента, расчёт отчётов |
| Integration | ~20% | Pest + testcontainers (PG, Redis, ClickHouse), MSW/wiremock для провайдеров | Репозитории, очереди, circuit breaker, WS-протокол |
| E2E | ~10% | Playwright | Онбординг, старт сессии, дашборд родителя |

## 2. Coverage policy

| Слой | Минимум | Примечание |
|:---|:---:|:---|
| Domain (consent, FSM, бюджеты, биллинг-расчёты) | ≥ 90% | Самые дорогие баги — юридические |
| Application / use-cases | ≥ 80% | |
| Adapters (провайдеры AI, платежи, нотификации) | ≥ 60% | + contract-тесты на моки |
| UI React | ≥ 40% | Логика хуков — обязательно; вёрстка — нет |
| Generated/boilerplate | 0% | Исключить из отчёта |

Mutation testing (Infection) — только для consent-gate и кризис-роутинга (модули, где «зелёные тесты» обязаны что-то значить).

## 3. Mock vs Real

| Зависимость | Решение |
|:---|:---|
| PostgreSQL, Redis, ClickHouse | **Real** (testcontainers) |
| Yandex SpeechKit / SaluteSpeech / Anthropic / YandexGPT | **Mock** (записанные фикстуры ответов + fault-injection: timeout, 5xx, пустая транскрипция) |
| LLM в harness-тестах | **Fake LLM** — детерминированные сценарные ответы (включая tool calls) для тестов FSM и output-фильтров |
| WebRTC-сигналинг | Mock в unit; real-браузер в Playwright (fake media stream: `--use-fake-device-for-media-stream`) |
| Edge AI (MediaPipe) | Real в браузерных тестах на записанном видео-фрагменте (синтетический манекен, не реальный ребёнок) |
| Платёжный шлюз (Фаза 2) | Sandbox ЮKassa, никогда production |

Запрет: мокать собственный код в integration-тестах.

## 4. Критичные сценарии → уровни

| Сценарий | Unit | Integration | E2E |
|:---|:---:|:---:|:---:|
| Consent-gate (все ветки: нет/отозвано/частичное) | ✅ | ✅ | ✅ smoke |
| **Privacy-инвариант: видеокадры лица не уходят на сервер** | — | ✅ (network-assert в браузерном тесте: 0 кадров в трафике) | ✅ |
| IDOR: чужой student_id → 403 (на каждый эндпоинт) | — | ✅ автогенерируемый набор | — |
| Barge-in: отмена LLM+TTS | ✅ FSM | ✅ WS | ✅ smoke |
| Circuit breaker провайдеров (fault injection) | ✅ | ✅ | — |
| Кризис-роутинг: classifier→lock→notify (fake classifier) | ✅ | ✅ | ✅ |
| Дифф-фильтр: бюджет 40/час, серверный дубль-лимит | ✅ | ✅ | — |
| Right to Erasure: каскад + что осталось (consents, audit) | ✅ | ✅ | — |
| Reconnect ≤ 30 c с сохранением контекста | — | ✅ | ✅ |
| Отчёт родителю (degraded: без Edge AI) | ✅ | ✅ | — |

## 5. Test Data Strategy

**Factories (Laravel model factories)** — основной подход. Фикстуры — только для VLM/STT-ответов (записанные JSON). Production-реплики — запрещены (детские ПД; анонимизированный сэмпл допустим только для eval-набора по правилам [[Security_Design]]).

Изоляция: каждый тест — транзакция/чистая БД; shared mutable state запрещён.

## 6. CI Pipeline (GitLab CI)

```yaml
stages:
  - lint        # pint, eslint, ~10 c
  - unit        # параллельно PHP/TS, ~1 мин
  - integration # testcontainers, ~3 мин
  - evals_l1    # smoke-evals из Eval_Design, < 2 мин
  - e2e         # Playwright, post-merge / nightly
  - coverage    # gate по §2 → fail PR
```

Unit + integration + evals_l1 — обязательны до merge. E2E — post-merge smoke + nightly полный.

## 7. Flaky policy

«3 strikes → quarantine»: тест, мигнувший 3 раза, уходит в карантин с тикетом; flakiness rate — метрика в CI-дашборде. Карантин > 2 недель = удалить или переписать.

## 8. Test budget

30–40% времени фичи — на тесты; для consent/crisis/биллинга — 50%+. PR без тестов на domain-логику не ревьюится.

## 9. Запуск PHP-тестов

Используйте только контейнер `app` и базу `edufy_test`.

1. `make test-preflight` — контейнеры подняты, база отвечает.
2. `make test` — `docker compose exec -T app php scripts/test-artisan.php`.
3. DDL и `migrate:status` — `make test-artisan`, то есть `docker compose exec -T app php scripts/run-test-artisan.php`.

Suite `Feature` в `phpunit.xml` включает `tests/Feature` и каждый каталог `Modules/*/tests` один раз. `Modules/Identity/tests/Feature` входит этим путём один раз. Стек — Pest поверх PHPUnit. PHPStan — `vendor/bin/phpstan` в том же контейнере. Версию PHP подтверждать `docker compose exec -T app php -v` и `composer check-platform-reqs`. CI этим разделом не задаётся.

- Нагрузочный тест WS (100 одновременных сессий) — инструмент (k6 ws?) и стенд — спланировать до B2B-пилота
- Браузерная матрица Edge AI (Chrome/Firefox/Edge/Safari 15+) — ручной прогон перед релизом или BrowserStack-бюджет

## 10. Open questions
