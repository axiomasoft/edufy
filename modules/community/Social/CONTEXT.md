# Social — паспорт модуля

**Registry:** `Social` · `social` · `Social\` · `modules/community/Social/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Moderation`, `AiCore`

## Назначение

School social surfaces, contour resolution, audience floors, post metadata, polls
and controlled promotion to public showcase surfaces.

## Термины

- Social contour combines actor, school and surface policy.
- Promotion is a governed copy/publication transition, not implicit visibility widening.

## Данные

Owns `soc_post_promotions` (human-confirmed promotion staging), `soc_post_meta`, `soc_polls`, `soc_poll_votes` and `soc_class_surfaces`.

## Публичные порты

`modules/community/Social/src/Contracts/`; `SocialPort`, `SocialScope`, `SocialSurface`
and typed post/group references.

## Зависимости

Uses declared Contracts and owns the SocKit adapter.

## Инварианты

- Audience/age floors are evaluated before publication.
- Promotion never bypasses moderation or inherited hide state.
- School/member contour is explicit.

## Точки входа

`modules/community/Social/src/SocialServiceProvider.php`, social facade adapters and promotion handlers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Social`.


Production rejects fake driver selection and every direct fake operation before
any state, reference or counter mutation (`production_fake_forbidden`). Testing
fixtures remain available. The SocKit implementation obligation (F17) remains
open; this refusal does not implement the driver.
