# Edufy · Единый Мастер-План Программы (`MASTER-PLAN`)

> **Статус:** `READY FOR EXECUTION (v1.0 · 2026-12-14)` · Перепроверено и синтезировано 3 моделями: **Codex / GPT-6.3 Astra × Gemini 4 Neon (XHigh) × Claude Opus 5.5 (High, 3 последовательных раунда)**.
> **Активация:** [`plans/ACTIVE.md`](../ACTIVE.md) намеренно оставлен в состоянии `idle` до явной команды пользователя на старт выполнения. Все исходные исследования и решения Astra в `plans/EDUFY-AGENTOOLS/`, `plans/EDUFY-BILLIUM-RUST/`, `plans/EDUFY-LOQUM/` и `plans/EDUFY-TUTOR-LAB/` сохранены нетронутыми как база доказательств.

---

## 1. Зачем нужен этот Мастер-План и что в нём изменено относительно редакции 1

1. **Закрыты 10 живых дефектов (`L1–L10`)**, найденных при аудите реального кода 9 репозиториев (см. [`00-ARCHITECTURE-CONSENSUS.md`](00-ARCHITECTURE-CONSENSUS.md)):
   - `L1/L2`: подмена эталона `$goldenBody` через нестрогое `==` в `packages/agentools/php/conformance/adapter.php:65` и отсутствие доменного тега в `CanonicalHasher.php`.
   - `L3/L4/L5`: однопродавцовый `HostConfig` в `billium-server`, взаимоисключение `remote-billium`/`observations` (теперь `corroboration` без двойного списания) и deadlock PHP-FPM в синхронном Host SPI (заменён на Pull Host Tasks + `issueInvoiceForObligation` + `findCommandReceipt`).
   - `L6`: 8 финансовых багов `RunPaymentGuard` и `LoqumVoiceSessionDriver::settleConservatively` (неизвестная цена проходила как бесплатная, консервативный таймаут открывал публикацию, отсутствие `UNIQUE(intent_id)`).
   - `L7`: отсутствие `outputSchema` в `aiFina` F01, устаревший `aifina_get_counterparty_balance` в `FlexCRM` и незакреплённый trust anchor.
   - `L8`: off-by-one `response_version=0` в `DatabaseLiveVoiceContinuity.php`, мёртвые `/open`/`/close`, отсутствие `segments[]`, `audio_evidence: not_retained` и прокси `POST /voice/interactive/ack` при `can_publish_data=False`.
   - `L9/L10`: in-memory `$handoffs = []` в `LearningHumanHandoff.php` и требования `edufy/tools/bin/workspace` (`W1–W11`, офлайн `fetch-private`, `data-ownership.json`).
2. **Максимальная детализация ДО запуска (без Stage -1 Refiner):** все JSON-схемы, golden-векторы, SQL DDL, Rust-трейты/структуры и PHP-интерфейсы уже заморожены в [`specs/`](specs/) и [`examples/`](examples/) и прибиты SHA-256 в [`upstreams.lock.json`](upstreams.lock.json). Каждый исполнитель читает строго свой узкий срез (`<= 4` файла) и не взрывает контекст.
3. **Слоистая кросс-репозиторная разработка в 4 независимых дорожках (`Lane A–D`):** каждая карточка правит **ровно один репозиторий**. Бесплатный текстовый урок Edufy (`Lane A`) не ждёт Billium (`Lane C`), Loqum (`Lane D`) или федерацию `aiFina`/`FlexCRM` (`Lane B`).
4. **Отложенные тяжёлые прогоны (Фаза 05):** в кодирующих Фазах 00–04 работают только быстрые гейты `< 30 с` (компиляция, `php -l`, unit-тесты, микро-страховки `F1–F4`, плюс максимум один `<= 2 мин` фазовый smoke на выходе Фаз 02/03/04). Все тяжёлые и долгие тесты (PG19 Docker, 213 векторов + 51 мутант + 10k фаззер, `S01–S18` multi-service, shadow-diff `39cf0ef4` vs `a3910f44`, `FORCE RLS`, LiveKit 1 и 20 комнат, нагрузка `A8`, рубрика `L4`, `tools/bin/gate --full`) вынесены в Фазу 05 (`P5.1–P5.6`).

---

## 2. Переключатель Подпланов (`Plan Switcher`)

Мастер-План объединяет все 4 подплана репозитория и позволяет выполнять их как **целиком (`full`)**, так и **переключать фокус на конкретную дорожку** командой `python3 plans/MASTER-PLAN/supervisor.py switch-profile <profile>`:

| Профиль (`ACTIVE_PROFILE`) | Подплан(ы) | Дорожки / Карточки | Репозитории | Что даёт на выходе |
|---|---|---|---|---|
| **`full`** *(по умолчанию)* | Все 4 подплана | Все 28 карточек (`P0.1–P5.6`) | Все 9 репозиториев | Полная сдача программы + `tools/bin/gate --full` |
| **`lane-a-free-tutor`** | [`EDUFY-AGENTOOLS`](../EDUFY-AGENTOOLS/README.md) + [`EDUFY-TUTOR-LAB`](../EDUFY-TUTOR-LAB/README.md) (бесплатный контур) | `P0.1 → P0.2, P0.3 → P1.1, P1.2 → P2.1 → P2.2 → P2.3 → P2.4` | `packages/agentools`, `packages/chatom`, `edufy` | Ядро AgenTools (Rust+PHP), стартовый бот, прямой Chatom-мост, бесплатный текстовый урок Edufy + PG Handoff + Crisis |
| **`lane-b-f01`** | [`EDUFY-AGENTOOLS`](../EDUFY-AGENTOOLS/README.md) (федерация `F01`) | `P0.7 → P0.8` | `aifina`, `flexcrm` | `outputSchema` + `structuredContent` в `aiFina`, доверенный `aifina.lock.json` и 8-шаговая проверка в `FlexCRM` |
| **`lane-c-billium`** | [`EDUFY-BILLIUM-RUST`](../EDUFY-BILLIUM-RUST/README.md) | `P0.5 → P0.6 → P3.1 → P3.2 → P3.3 → P3.4` *(требует `P2.2` для `P3.3`)* | `packages/billium-rust`, `edufy` | Многопродавцовый `billium-rust` + Pull Host Tasks + `billium/laravel` v2 + закрытие 8 багов `RunPaymentGuard` + прямой импорт `39cf0ef4` |
| **`lane-d-voice`** | [`EDUFY-LOQUM`](../EDUFY-LOQUM/README.md) + KnowKit (`EDUFY-TUTOR-LAB`) | `P0.4 → P1.3 → P4.1 → P4.2` (+ `P4.3` после `P2.2`) | `packages/loqum`, `packages/agentools`, `edufy` | Универсальный OCI-плагин `Loqum (voice/1)`, playout/отмена 730 мс, `interactive/ack`, опциональный KnowKit + HMAC-кэш |
| **`phase-05-qual`** | Финальная квалификация всех 4 подпланов | `P5.1, P5.2, P5.3, P5.4, P5.5 → P5.6` | `packages/{agentools,billium-rust,loqum}`, `edufy` | Все тяжёлые прогоны (213 векторов, PG19, LiveKit 20 комнат, A8, L4, `gate --full`) |

Текущий активный профиль и статус всех 28 карточек хранятся в [`PROGRESS.md`](PROGRESS.md).

---

## 3. Граф зависимостей (4 независимые дорожки → Фаза 05)

```mermaid
flowchart LR
  subgraph LaneA["Lane A · AgenTools + Chatom + Бесплатный урок Edufy"]
    P01["P0.1 agentools-core + JCS"] --> P02["P0.2 sqlite-4 + ports"]
    P02 --> P03["P0.3 chatom bridge"]
    P02 --> P11["P1.1 Rust bot CLI"]
    P02 --> P12["P1.2 PHP bot starter"]
    P03 --> P21["P2.1 Edufy pins + Chatom"]
    P12 --> P21
    P21 --> P22["P2.2 AiCore text + GuardPort"]
    P22 --> P23["P2.3 PG Handoff + Crisis"]
    P23 --> P24["P2.4 Tutor Lab L0-L2"]
  end

  subgraph LaneB["Lane B · Федерация MCP F01"]
    P07["P0.7 aiFina F01 outputSchema"] --> P08["P0.8 FlexCRM F01 lock"]
  end

  subgraph LaneC["Lane C · Billium-Rust + Платный AI"]
    P05["P0.5 billium multi-seller + RLS"] --> P06["P0.6 billium laravel v2 + import"]
    P06 --> P31["P3.1 Commerce facade + Pull SPI"]
    P31 --> P32["P3.2 Projections + overage relay"]
    P32 --> P33["P3.3 AiCore paid guard (8 bugs)"]
    P22 --> P33
    P32 --> P34["P3.4 Direct import 39cf runbook"]
    P33 --> P34
  end

  subgraph LaneD["Lane D · Loqum voice/1 + KnowKit"]
    P04["P0.4 Loqum voice/1 + OCI"] --> P13["P1.3 Neutral bot voice smoke"]
    P11 --> P13
    P12 --> P13
    P13 --> P41["P4.1 AiCore voice/1 adapter"]
    P22 --> P41
    P41 --> P42["P4.2 Messenger playout + ack"]
    P22 --> P43["P4.3 KnowKit opt-in + HMAC cache"]
  end

  subgraph Phase05["Phase 05 · Тяжёлая квалификация и Release Gate"]
    P11 --> P51["P5.1 213 vec + 51 mut + 10k fuzz"]
    P12 --> P51
    P13 --> P51
    P24 --> P52["P5.2 Edufy S01-S18 PG19"]
    P33 --> P52
    P42 --> P52
    P43 --> P52
    P06 --> P53["P5.3 Billium shadow + RLS + B01-B08"]
    P34 --> P53
    P04 --> P54["P5.4 Loqum LiveKit 1 & 20 rooms"]
    P13 --> P54
    P42 --> P54
    P52 --> P55["P5.5 Load A8 + Rubric L4"]
    P08 --> P56["P5.6 Manifests + gate --full"]
    P51 --> P56
    P52 --> P56
    P53 --> P56
    P54 --> P56
    P55 --> P56
  end
```

---

## 4. Навигация по структуре Мастер-Плана

| Раздел | Файлы | Назначение |
|---|---|---|
| **Консенсус и пины** | [`00-ARCHITECTURE-CONSENSUS.md`](00-ARCHITECTURE-CONSENSUS.md) · [`upstreams.lock.json`](upstreams.lock.json) | Итог консилиума 3 моделей (`L1–L10`, `D01–D23`, `F1–F4`), точные SHA 9 репозиториев и 10 контрактов |
| **Спецификации (`specs/`)** | [`S01`](specs/S01-agentools-kernel-rust-php-and-compat.md) · [`S02`](specs/S02-bot-starter-chatom-bridge-and-mcp-f01.md) · [`S03`](specs/S03-billium-rust-multiseller-bridge-and-paid-ai.md) · [`S04`](specs/S04-loqum-voice-plugin-and-edufy-tutor-lab.md) | Исчерпывающие контракты до имён полей, таблиц, кодов ошибок и инвариантов |
| **Эталонные артефакты (`examples/`)** | [`schemas/`](examples/schemas/bot-spec.v1.schema.json) · [`golden-vectors/`](examples/golden-vectors/canon-2026-09-vs-v1.vectors.json) · [`migrations/`](examples/migrations/0001_agentools_bot_4tables.sqlite.sql) · [`rust/`](examples/rust/Cargo.agentools.workspace.toml) · [`php/`](examples/php/AgentoolsKernelContracts.php) | Готовые JSON Schema (Draft 2020-12), 4 набора golden-векторов, 5 SQL DDL миграций, Rust/PHP интерфейсы |
| **Фазы (28 карточек)** | [`Phase 00`](phases/phase-00-upstream-foundations/PHASE.md) · [`Phase 01`](phases/phase-01-sdk-assembly-and-neutral-bot/PHASE.md) · [`Phase 02`](phases/phase-02-edufy-free-text-lesson-and-handoff/PHASE.md) · [`Phase 03`](phases/phase-03-edufy-commerce-billium-and-paid-ai/PHASE.md) · [`Phase 04`](phases/phase-04-edufy-loqum-voice-and-knowkit-experiment/PHASE.md) · [`Phase 05`](phases/phase-05-heavy-qualification-and-release-gates/PHASE.md) | Однорепозиторные карточки `P0.1–P5.6` с жёстким Write Set и исполняемыми гейтами |
| **Исполнение и Супервизор** | [`PROGRESS.md`](PROGRESS.md) · [`EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`](EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md) · [`supervisor.py`](supervisor.py) · `supervisor-kit/` | Реестр статусов, распределение моделей (`Neon`/`Hydrogen`/`Astra`), скрипты Stage 0/1/2/3 и готовый промпт для Оркестратора |

---

## 5. Быстрый старт (когда пользователь разрешит выполнение)

```bash
# 1. Проверить инструменты, 9 репозиториев и SHA-256 всех 10 замороженных контрактов:
python3 plans/MASTER-PLAN/supervisor.py preflight

# 2. Посмотреть сводку по подпланам и текущему профилю:
python3 plans/MASTER-PLAN/supervisor.py status

# 3. При необходимости сузить фокус (например, сначала только бесплатный урок):
python3 plans/MASTER-PLAN/supervisor.py switch-profile lane-a-free-tutor

# 4. Узнать следующую готовую параллельную волну карточек:
python3 plans/MASTER-PLAN/supervisor.py next
```

Для полностью автономного исполнения по цепочке **Stage 0 (Scout) → Stage 1 (Executor) → Stage 2 (Cross-Family :ro Reviewer) → Stage 3 (Merge & Lock Update)** откройте [`EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`](EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md) и передайте готовый промпт супервизору (`Gemini 4 Neon Low` с `/goal`).
