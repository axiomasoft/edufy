# Фаза 8 — Модернизация `Chatom`, `laravel/reverb`, интеграция `SocKit` и тарифно-безопасный симбиоз (`apps/community`)

**Цель фазы:** обновить `Chatom` на `Packman` (`ExtensionPlugin + ChatomExtension`, версия манифеста `'1.0.0'`, без преждевременной регистрации `ValidateTariffEntitlementStage`, с config-cache safe `spaces` и выделенным owner-контрактом стирания субъекта **`platform.subject_erasure.authorize`** [ровно 3 enum-значения `scope`: `['default', 'forum', 'all_spaces']`, решение `held` → оркестратор с двусторонней проверкой точного равенства множеств `erasure_required_spaces_missing` и `erasure_out_of_scope_spaces` ДО первого `purgeSubjectInSpace()`, итерацией строго по `$expectedSpaces` и долговечной квитанцией `ErasureReceiptStore` ДО возврата `ErasurePortResult(success: true)`]), разблокировать `community-realtime` установкой `laravel/reverb`, `config/broadcasting.php`, авторизацией каналов `community.realtime.authorize_channel` по каноническому `DefaultChannelNamer` (`chatom.tenant.{t}.chatom.{channel|space|user}.*` + `private-edufy.alerts.*`, формат Pusher `app_key:signature`), сканером pending-интентов с leases/retries в `Notifications` и pre-ACK `msg_realtime_publish_intents` (`UNIQUE(source_event_id, recipient_id)`) в `Community`, внедрить `SocKit` (`sockit:make-panel EdufySocial --id=edufy.social --host=school --modules=sockit.posts,sockit.groups --prefix=soc_ --connection=community --schema=community` + `sockit:panel:migrations edufy.social`, реальный fail-closed `EdufySocKitRoleAuthorizer` с `EdufySurfaceKindMap::TO_PRIVACY_FLOOR` [7 валидных dotted `SurfaceKindId` → 7 ключей `social.php`], реальными upstream `SocKit` action names [`posts.publish`, `reactions.{add,remove}`, `groups.*`, `posts.{hold,reject,hide,restore}`, `sockit.surfaces.*` — ZERO phantom `reactions.toggle`!], явным допуском `'sockit.events.deliver'` строго для воркера релея [`ContextProvenance::Worker` + `ActorKind::Service|System`], 12 SPI включая `files.references.visibility` со школьным UUID scope и audience-bound `actorCredential`, чтение реальных полей `EventEnvelope` [`$event->eventType`, `$event->payload['post']`] и единый `Messenger\Contracts\Bridge\BridgeEventIngestor::ingest(BridgeEventEnvelope): BridgeIngestResult`, расширение `msg_bridge_events.event_id` до `VARCHAR(36)`), и в финальной подзадаче `P8.4` подключить тарифное гейтирование `Tariffler` (`TariffGatedActionAuthorizer`, инжектирующий concrete `EdufySocKitRoleAuthorizer` без DI-цикла и использующий `EdufySurfaceKindMap`!), комментарии `chatom-forum` и сквозной WebSocket-контур Reverb при **нулевом ослаблении `PrivacyFloor` несовершеннолетних и кризисной доставки**.

**Опорные материалы:**
- [specs/09-chatom-sockit-realtime-symbiosis.md](../../specs/09-chatom-sockit-realtime-symbiosis.md)
- [examples/config/chatom.edufy.php](../../examples/config/chatom.edufy.php)
- [examples/config/sockit.edufy.php](../../examples/config/sockit.edufy.php)
- [examples/php/community_chatom_plugin_and_sockit_driver.php](../../examples/php/community_chatom_plugin_and_sockit_driver.php)
- [examples/migrations/edufy_msg_bridge_events_widen_event_id.php](../../examples/migrations/edufy_msg_bridge_events_widen_event_id.php)
- [examples/manifests/community-service.target.json](../../examples/manifests/community-service.target.json)
- [examples/manifests/batch-phase-08.json](../../examples/manifests/batch-phase-08.json)

---

## Состав и порядок подзадач фазы 8

> **Ограничение параллельности:** все подзадачи фазы 8 изменяют репозиторий `edufy` (`apps/community`, `apps/notifications`, `modules/community/*`, `architecture/manifests/*`) и выполняются в `edufy` **строго последовательно (`parallel=1`)** с чистым ацикличным DAG: `P8.1` → (`P8.2`, `P8.3`) → `P8.4`. Объединённый тест SocKit + Reverb живёт строго в `P8.4` (после обеих веток `P8.2` и `P8.3`), а `ValidateTariffEntitlementStage` регистрируется строго в `P8.4`!

| Подзадача | Файл | Репозиторий | Исполнитель (`codex`) | Effort | Независимый ревьюер (`исполнитель != ревьюер`) | Зависимости |
|---|---|---|---|---|---|---|
| **P8.1** | [P8.1-chatom-upgrade-and-packman-migration.md](P8.1-chatom-upgrade-and-packman-migration.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P0.4`, `P1.1`, `P3.4` |
| **P8.2** | [P8.2-reverb-realtime-and-cross-service-notifications.md](P8.2-reverb-realtime-and-cross-service-notifications.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P8.1`, `P6.4`, `P7.3` |
| **P8.3** | [P8.3-sockit-panel-surfaces-and-driver.md](P8.3-sockit-panel-surfaces-and-driver.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P4.5`, `P8.1` |
| **P8.4** | [P8.4-tariff-gated-community-and-forum-comments.md](P8.4-tariff-gated-community-and-forum-comments.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P8.1`, `P8.2`, `P8.3`, `P6.1` |

---

## Гейт выхода Фазы 8

```bash
set -euo pipefail
mkdir -p storage/hybrid/packs-int/P8/{db,isolation,contracts-base}
php tools/bin/fetch-private --check
php tools/bin/workspace check
php tools/bin/contracts check
php tools/bin/contracts export --check
: "${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must be set to the committed plan baseline SHA recorded in preflight}"
BASE_SHA="${EDUFY_BASE_SHA}"
rm -rf storage/hybrid/packs-int/P8/contracts-base && mkdir -p storage/hybrid/packs-int/P8/contracts-base
git archive "$BASE_SHA" contracts | tar -x --strip-components=1 -C storage/hybrid/packs-int/P8/contracts-base
php tools/bin/contracts compat --base-dir="storage/hybrid/packs-int/P8/contracts-base" --out="storage/hybrid/packs-int/P8/contracts-compat.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' storage/hybrid/packs-int/P8/contracts-compat.json
php tools/bin/contracts doubles --owner=community
php tools/bin/contracts doubles --owner=platform
tools/bin/suite --batch plan/packs-int/examples/manifests/batch-phase-08.json
TEST_RUN_ID=p8_community DB_TEST_OUT=storage/hybrid/packs-int/P8/db bash tools/tests/db-clean-install.sh
bash tools/tests/compose-prod-hardening.sh
cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress && cd ../..
for s in community notifications platform; do
  php tools/bin/isolation "$s" --out="storage/hybrid/packs-int/P8/isolation"
  php tools/tests/isolation-gate.php "storage/hybrid/packs-int/P8/isolation/$s.json"
done
```
