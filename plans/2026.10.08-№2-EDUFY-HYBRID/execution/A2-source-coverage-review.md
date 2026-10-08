# A2 source floor — независимый bounded review

2026-10-08. Reviewer: root; автор: source_coverage (`gpt-6.1-sol`).
Прочитаны scanner/verifier, отчет автора и тесты. Независимо выполнено
`python3 scripts/hybrid/test-source-coverage.py`: 11 PASS (host PHP 8.4.1),
результат и хэши сохранены в checkpoint integration-checks.json.
Target 11 PASS — отчет исполнителя; отдельно root их не повторял.

Принимается ограниченный механический floor: AST/NameResolver без product
autoload, все PHP bytes включая zero-reference files, точное повторное
сравнение файлов/сайтов/classifications/edges, запрет неизвестных targets и
declaration→inert подмены. Все inert_body отвергаются даже с proof_executor;
нет acceptance через выдуманное JSON evidence.

Это не полный runtime call graph и не acceptance source closure. 169 unresolved
kernel sites остаются pending. Dynamic/self/parent/static и function fallback
нуждаются в дальнейшем разрешении; консервативные string markers могут дать
дополнительную атрибуцию. Проверка предполагает авторитетный target classmap
и target internal symbols; она не доказывает class declarations из одного
пользовательского map. Artifact verifier ещё не вызывает этот floor.

До owner acceptance обязательны shared integration, реальный registered
entrypoint harness с независимо выведенными cases, проверки effects/autoload,
полные owner classifications и независимое review. Это работа следующего
source-gate prompt. Whole-A2 acceptance не меняется.
