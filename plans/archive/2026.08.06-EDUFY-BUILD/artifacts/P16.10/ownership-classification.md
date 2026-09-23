# P16.10 ownership classification

The previous 131 messages are the ownership rows in `artifacts/P16.7/logs/phpstan-after.json` whose files belong to the 2026-09-15 audit set: 60 foreign and 71 dynamic. The two PromotionFact dynamic rows from package 2 are included. Twelve later dynamic rows use the same false-positive class and are outside the 131.

| Cohort | Class | Count |
|:--|:--|--:|
| audit-131 | false-positive | 119 |
| audit-131 | true-violation | 8 |
| audit-131 | unknown | 4 |
| package-2 | false-positive | 2 |

## True violations

- `Modules/Contingent/database/migrations/2026_09_13_020101_create_idt_parent_links_table.php:13` Table ownership: Contingent must not access idt_parent_links; it belongs to Identity.
- `Modules/Contingent/database/migrations/2026_09_13_020101_create_idt_parent_links_table.php:31` Table ownership: Contingent must not access idt_parent_links; it belongs to Identity.
- `Modules/Contingent/database/migrations/2026_09_13_020102_create_idt_consents_table.php:14` Table ownership: Contingent must not access idt_consents; it belongs to Identity.
- `Modules/Contingent/database/migrations/2026_09_13_020102_create_idt_consents_table.php:39` Table ownership: Contingent must not access idt_consents; it belongs to Identity.
- `Modules/Identity/tests/Feature/Consents/AppendOnlyConsentServiceTest.php:126` Table ownership: Identity must not access org_schools; it belongs to SchoolOrg.
- `Modules/Identity/tests/Feature/Onboarding/SettingsSchoolOnboardingServiceTest.php:80` Table ownership: Identity must not access org_schools; it belongs to SchoolOrg.
- `Modules/Journal/database/migrations/2026_09_13_040109_add_scale_fk_to_idt_class_subjects_table.php:13` Table ownership: Journal must not access idt_class_subjects; it belongs to SchoolOrg.
- `Modules/Journal/database/migrations/2026_09_13_040109_add_scale_fk_to_idt_class_subjects_table.php:20` Table ownership: Journal must not access idt_class_subjects; it belongs to SchoolOrg.

## Unknown

- `Modules/Identity/database/migrations/2026_09_13_020090_create_users_table.php:31` framework table has no registry owner. Table ownership: Identity must not access password_reset_tokens; it has no owner in the module registry.
- `Modules/Identity/database/migrations/2026_09_13_020090_create_users_table.php:36` framework table has no registry owner. Table ownership: Identity must not access sessions; it has no owner in the module registry.
- `Modules/Identity/database/migrations/2026_09_13_020090_create_users_table.php:48` framework table has no registry owner. Table ownership: Identity must not access sessions; it has no owner in the module registry.
- `Modules/Identity/database/migrations/2026_09_13_020090_create_users_table.php:49` framework table has no registry owner. Table ownership: Identity must not access password_reset_tokens; it has no owner in the module registry.

## Package 2

- `Modules/Contingent/database/migrations/2026_09_15_080000_create_idt_promotion_facts_table.php:16` false-positive: PromotionFact Model::getTable() reported as dynamic
- `Modules/Contingent/database/migrations/2026_09_15_080000_create_idt_promotion_facts_table.php:37` false-positive: PromotionFact Model::getTable() reported as dynamic

The other audit rows are false positives: an alias or system catalog was treated as a table name, an exact or prefix owner was ignored, or a constant migration helper was reported as dynamic. The 133-row set is `ownership-classification.json`.

