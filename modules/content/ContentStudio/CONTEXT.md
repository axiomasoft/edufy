# ContentStudio — паспорт модуля

**Registry:** `ContentStudio` · `studio` · `ContentStudio\` · `modules/content/ContentStudio/src/`

**Registry dependencies:** `Platform`, `Library`, `AiCore`, `Files`, `Identity`, `Billing`, `Contingent`

## Назначение

Inherited knowledge base and governed batch production of learning/video content.

## Термины

- Knowledge resolution applies inheritance and publication gates to source entries.
- Production manifest records provider, legal, age and credit decisions for an output.

## Данные

Owns `kb_*`, `cnt_*` and `vid_*` tables.

## Публичные порты

`modules/content/ContentStudio/src/Contracts/`; key ports: `KbResolverPort`,
`LegalPublicationGate`, provider descriptors/adapters and `PretrainingGate`.

## Зависимости

Uses declared Contracts; ContentStudio supplies AiCore's consumer-owned topic-resolution port.

## Инварианты

- Legal, age, moderation and entitlement gates precede publication.
- Provider residency/capability is recorded in the production manifest.
- Knowledge overrides preserve tenant and inheritance boundaries.

## Точки входа

`modules/content/ContentStudio/src/ContentStudioServiceProvider.php`, knowledge resolvers,
generation pipelines and publication jobs.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=ContentStudio`; its manifest explicitly
owns the ContentEngine and KnowledgeBase cross-cutting invariant directories.
