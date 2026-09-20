# P12.3 execution verification

**Item:** P12.3 — Provider-абстракция видео/TTS, резидентность, CrossBorderTransferGate (W11-4, D146)  
**Date:** 2026-09-19

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="tests/Feature/ContentStudio/ProviderRegistryTest.php"` | 4 passed |
| `make test ARGS="tests/Feature/ContentStudio/CrossBorderGateTest.php"` | 6 passed |
| `make test ARGS="tests/Arch/ContentStudioProviderBoundaryTest.php"` | 3 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |
| `grep` vendor names Domain/Application ContentStudio | 0 matches |

## Scenarios (a–g)

| ID | Scenario | Test |
|:--|:--|:--|
| (a) | Adapter without `residency` rejected on register | `ProviderRegistryTest` — rejects video adapter registration without declared residency |
| (b) | `allow_cross_border_generation=false` blocks foreign video job | `CrossBorderGateTest` — does not create a job for foreign video provider when cross-border… |
| (c) | `allow_cross_border_generation=true` allows foreign video job | `CrossBorderGateTest` — creates a job for foreign video provider when cross-border generation is enabled |
| (d) | `ru` TTS works with default cross-border off | `CrossBorderGateTest` — creates a job for ru tts provider regardless of cross-border setting |
| (e) | `GenerationRequest` has no `#[PersonalData]` surface | `ContentStudioProviderBoundaryTest` — does not expose PersonalData model fields on GenerationRequest |
| (f) | No adapter with `supports_voice_cloning=true` | `ProviderRegistryTest` — registers default fake adapters without voice cloning |
| (g) | Empty default provider → configuration refusal | `CrossBorderGateTest` — returns configuration refusal when default provider key is empty |

## Boundary / open risks

- **P14:** полный трансграничный контур (оценка получателя, уведомление РКН, DPA, согласия) остаётся вне batch W11; `content.allow_cross_border_generation=true` — решение школы, не юридическое разрешение.
- Прод-драйверы провайдеров не подключены; пустой `content.default_*_provider` даёт типизированный отказ.

## Completion notes

- Контракты `VideoGenAdapter` / `TtsAdapter`, `ProviderRegistry` с обязательным дескриптором резидентности, `CrossBorderTransferGate`, `DispatchVidGenerationJob`, фейковые адаптеры, ключ `content.allow_cross_border_generation` (default `false`).

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P12.4
