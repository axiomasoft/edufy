# Learning materials

Library defines the contract for publishing and reading a reviewed textbook corpus. ContentStudio owns knowledge entries, their publication decisions and the passage operation used by AiCore.

## From book to usable fragment

Library validates a proposed release before calling its storage port. The subject review must be complete and the release must contain approved fragments. An answer key, lost formula or flagged prompt injection prevents publication. A fragment query must declare that educational eligibility was verified before selection.

The default `CorpusReleasePort` implementation rejects publication, resolution and invalidation as unavailable. These validation rules describe the Library contract. Serving a reviewed corpus requires an implementation of that port. [Release validator](https://github.com/axiomasoft/edufy/blob/main/modules/content/Library/src/Application/ResolveCorpusRelease.php) · [Library bindings](https://github.com/axiomasoft/edufy/blob/main/modules/content/Library/src/LibraryServiceProvider.php)

## Publish a knowledge entry

ContentStudio checks the source's legal clearance, age and scope metadata, material revision and moderation decision. A hold requires a human resolution. An edit changes the revision and requires current approval even if the editor restores the previous wording. After acceptance, publication records the exact approved basis.

For course modules, publication also checks quality review, age classification and the applicable entitlement for the school. The entitlement check depends on who holds the material.

## Withdraw a published revision

If Moderation revokes a verdict that previously allowed publication, ContentStudio matches the revocation to the accepted object, revision and scope. The exact match matters when an author has already corrected and republished the entry. Withdrawing revision one preserves an independently accepted revision two. An ambiguous binding or missing acceptance record leaves the delivery unresolved.

For a knowledge entry, withdrawal excludes the affected text from candidate selection, cached reads and active learning-session reads. Rebuilding a cache or replaying an old acceptance cannot republish the withdrawn revision. For a course module, the matching withdrawal archives the published module. Readers check its status again when resolving clips, library segments and course age ratings.

Withdrawal and exposure have separate controls. The consumer can process an accepted revocation while ordinary publication and reading remain closed. Tests exercise the visible results with explicit bindings. [Knowledge withdrawal cases](https://github.com/axiomasoft/edufy/blob/main/modules/content/ContentStudio/tests/Feature/KbRevisionWithdrawalTest.php) · [Course module withdrawal cases](https://github.com/axiomasoft/edufy/blob/main/modules/content/ContentStudio/tests/Feature/ModuleRevisionWithdrawalTest.php)

## Read a passage in a session

ContentStudio handles `content.passages.read` through `KbPassageHandler`. The restricted passage reader authenticates AiCore's request for the current learner. It resolves the student's age, school and class context and effective knowledge scope. It checks the published revision, withdrawal state and current source clearance, then returns a bounded student-safe section with its original locator and provenance. Teacher-only text stays outside the response. The passage route defaults to disabled.

The implementation and cases live under `modules/content/ContentStudio/` and `modules/content/Library/`. The separate Tutoring module contains a commerce entitlement port with an unavailable binding. It currently serves no standalone course or live-lesson operations. The student learning session belongs to AiCore.
