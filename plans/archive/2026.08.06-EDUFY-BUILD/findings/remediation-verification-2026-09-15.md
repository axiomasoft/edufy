# Свод 26 находок — измерение P16.16

Дата измерения: 2026-09-23. HEAD `c607147c8937a054f8e063a50eef63dfbe9c70df`.
Новые ID аудита не назначаются. Пакет 1 (C07, D01, B10, B11) и пакет 2 (C01–C04)
не переоткрываются: их исход остаётся в
`findings/critical-package-1-2026-09-15/verification.json` и
`findings/critical-package-2-2026-09-15/verification.json`.
P0–P6 не переоткрываются. Статус item'а сам по себе не считается закрытием.

Команды, exit и классификация остатка — `artifacts/P16.16/verification.md`.
Этот свод не объявляет проект зелёным: полный suite завершился с 4 failed,
PHPStan остаётся exit 1.

| ID | Owner | Commit в HEAD | Регрессия |
|:--|:--|:--|:--|
| A01 | P16.12 | `5c76fc4e5db15dd75be2eb71cc992a5aeb5b7294` | `tests/Arch/TenantBypassTest.php`, `tests/Arch/NoImplicitSchoolResolutionTest.php` |
| A02 | P16.10 | `67bbb80e83a6c3a931f72aa260a7d179500009aa` | `tests/Unit/Arch` |
| A03 | P16.11 | `8af4a433d8dc184d9deaf2128570882c71b85e85`, регрессия `0807a6cbd6278260b64b448ed17bd668adac596d` | `tests/Feature/Identity/ParentConsentOwnershipTest.php` |
| A04 | P16.14 | `7a64b3fb13f402d8d8fb4d18f295d67488786b17` | `tests/Feature/Platform/Tenancy/TenantSqlGuardMetadataTest.php`, `tests/Arch/TenantSqlGuardMetadataSeamTest.php` |
| A05 | P16.15 | `a92334f7a412e6d9c1d0b155c692e7cf93f37a6b` | `tests/Arch/ExecutionDiscoveryContractTest.php`; шесть Identity methods в общем suite |
| A06 | P16.2 | `1cc987660885c0e31cc28f52a8ba987545ca8f78` | `tests/Feature/Timetable` |
| A07 | P16.15 | `a92334f7a412e6d9c1d0b155c692e7cf93f37a6b` | `docs/05_AI/guidelines/subagents-and-workflows.md`, `docs/03_Dev/Test_Strategy.md`. Design-часть Next/roadmap уже в D245 и здесь не переписывается |
| B01 B02 B03 B07 B08 | P16.1 | Отдельного write-site receipt нет. Verification P16.1 прямо пишет, что commit не создавался. Файлы миграций `2026_09_15_090000_add_final_mark_year_context` и `2026_09_15_090010_add_homework_term_context` впервые появляются в bulk-коммите `358761eaefc81795035e62c9dba7bcd9527ffb80`. Это не восстановленный allow | `tests/Feature/Journal/TermMark`, `tests/Feature/Journal/Marks`, `tests/Feature/Contingent/Transitions/PromotionRegressionTest.php` |
| B04 B05 B06 | P16.2 | `1cc987660885c0e31cc28f52a8ba987545ca8f78` | `tests/Feature/Timetable` |
| B09 | P16.3 | `076a158aa32a894a9269e12731378c8f1a653f40` | `tests/Feature/Journal/Marks/JournalWorkflowTest.php` |
| C05 C06 | P16.4 | `b55a2afbf85038d1934823e736d163a3f31a99fa` | `tests/Feature/Contingent/Transitions`, `tests/Feature/SchoolOrg/ClassGroupMembershipConcurrencyTest.php` |
| C08 | P16.6 | `ad99adb7760191ee271e066195b90447b6f675bd` | `tests/Feature/Contingent/Invariants/TransitionDetectorsTest.php` |
| C09 C10 | P16.5 | `20bc921fc4f8f1d13fc7a586ff323f24c71b0fa4` | `tests/Feature/Contingent/Vetting`, `tests/Feature/Contingent/Documents`, `tests/Feature/Identity` |
| D02 D03 D04 | P16.7 | `c3ac57b2933e49484de46efdce3f2283c555535d` | `tests/Feature/Notifications/DigestConcurrencyTest.php` и consumer-набор из `artifacts/P16.7/verification.md` |
| D05 | P16.8 | `998eaf608e99c3cbdbb7e547fff74d64bebb8d79` | `tests/Feature/Files/AcademicArchiveLifecycleTest.php`, `tests/Feature/Journal/Homework/HomeworkWorkflowTest.php` |
| D06 | P16.9 | `7c77a481e2640725050986ae055d277efef9602d` | detector + `tests/Feature/Files` + `tests/Feature/Contingent/Documents` |

Все перечисленные commit'ы, кроме отсутствующего scoped commit P16.1, являются предками HEAD.
Хеши прежних `artifacts/P16.*/verification.md` этим сводом не переписывались.
