# C4.2 — native crisis contour через реальные owner apps, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

Исходный CrisisContour перенесён на реальные отдельные Identity/School/Notifications runtime apps. AI local outbox -> actual relay -> Notifications durable intent -> current Identity/School HTTP facts -> committed inbox всех двух legal parents -> actual Notifications outbox/relay -> AI first receipt. Никакого TransportPublicationFixture или прямого listener call. Доказаны missing-consent/failed optional task independence, disabled external preferences, bounded transcript, duplicate/revoke/recovery, current object permission и durable read audit. Root INV27 теперь проверяет настоящий receipt вместо устаревшего enqueue-as-delivery. Read-audit unit 1d534ef7 ранее запушена, remote SHA проверен.

Gate g1143303540957 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 352 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 352 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- identity/Identity/unit: 0 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- identity/Identity/application: 83 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- identity/Identity/integration: 83 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- notifications/Notifications/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- notifications/Notifications/application: 39 passed, 0 failed, 0 errors, 0 skipped, 9 deferred.
- notifications/Notifications/integration: 39 passed, 0 failed, 0 errors, 0 skipped, 9 deferred.
- school/Timetable/unit: 0 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Timetable/application: 15 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Timetable/integration: 52 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Journal/unit: 10 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Journal/application: 144 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.
- school/Journal/integration: 144 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.
- school/Analytics/unit: 6 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Analytics/application: 34 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Analytics/integration: 34 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/unit: 7 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/application: 31 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/integration: 31 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/unit: 11 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/application: 141 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/integration: 212 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Native own session scope and asynchronous CloseSession repair in separate units; remaining21pending, then authorized wave C to C6.2 review package. D не начинать.
Предел: Live proof относится к одноразовой PostgreSQL, actual runtime LOGINs и локальным HTTP testing credentials; не production deployment или нагрузочный SLA. Moderation->AI user/deferred principal остаётся owner-deferred; original root prescreen/fork obligations не объявлены выполненными. Real LLM/voice/Commerce sandbox и SocKit по-прежнему отсутствуют. Closing full и exact-head green CI не подтверждены.
Results: grok/results/C4.2-native-crisis-contour.json.


Failures and resolutions:

- Unneeded partition maintenance fixture preflight flagged pg_class as foreign; removed that maintenance call because these fixtures create no payload partitions. No dependent test ran under that report.
- RecordCrisisInbox::handle was not an indexed method (0); corrected preflight to actual ::intent before tests.
- Initial probe349passed/3errors: Notifications fixture tried disabling mandatory inapp and PostgreSQL rightly refused. Kept mandatory floor enabled and disabled only original push/email/SMS preferences; never weakened a guard.
- Method-text-only focused filter selected no owner-boundary manifest; OwnerRuntimeFixture refused. Repeated with exact CrisisContourTest class, not an unproven runtime shortcut.
- First four-owner gate g1139463515647 failed AI application349passed/3errors while integration352passed. Symfony Process re-inherited the omitted parent narrowed provider-list. Set an explicit empty override so every fixture process loads only its own full app bootstrap; repeated the affected gate.
