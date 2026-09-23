# Независимая проверка scoped design P7.2

Read-only Explore/reviewer `/root/vetting_contracts`, согласно проектному workflow;
продуктовые файлы/тесты им не менялись. Проверены FSM-22/canon, P16.5 donor,
owner Contracts/defaults, notify route, Files и D84.

Три замечания и конечные исправления:

- Статус rejected не различал reject и revoke: audience projection принимает
  optional resolutionKind, Notifications forwards и валидирует пару status/kind.
- P7.5 смешивал детектор и capability-тест: ровно восемь violation-query
  детекторов; WrongVerificationPointerDetector проверяет чужой pointer;
  active unverified — informational count; bypass approved доказывает тест.
- P10.4 не принимал новые драйверы: Scope/Inputs/Files/Reads/Validation/Deliverables
  назначают TeachingSanctionReader и PlatformModerationReader ему; новый
  Moderation→Contingent Contracts DAG разрешён без цикла.

Других материальных противоречий reviewer не обнаружил. Это проверка design,
не product own-item review/phase audit и не evidence готовности P10 drivers.
