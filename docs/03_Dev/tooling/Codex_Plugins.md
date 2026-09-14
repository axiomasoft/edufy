# Swissknifeman в Codex

Codex использует штатные marketplace-плагины. Набор проекта задаёт `plugins` в `.swissknife.json`; обновление и установка:

```bash
python3 scripts/codex-sync-plugins.py
```

`providers.selection.codex.enabled=false` отключает только генератор проектных проекций skiller. Это не выключает установленные native-плагины Codex. Каталоги `.agents/plugins/bundles` и ссылки на Swissknifeman в `.agents/skills` больше не используются; собственные maind-скиллы проекта остаются.

`scripts/plan-lint.sh` предпочитает включённый Task из `codex plugin list --json`. Явный `SWISSKNIFEMAN_HOME` остаётся override; выбор по mtime используется только как совместимый fallback при отсутствии native runtime.

14 сентября 2026 источник marketplace переключён на зарегистрированный локальный репозиторий Swissknifeman, ветку `release/local-0.16.2`, commit `9cc7dd0f`: в GitHub `main` ещё находится 0.16.1 (`0d529765`). Task/Core установлены версии 0.16.2, профильные пакеты — 0.4.0. Их native cache содержит актуальные файлы; SHA-256 Task command/runtime сверены с источником. `marketplace upgrade` не обновляет checkout источника: изменения выбранной ветки сначала должны появиться в этом репозитории, затем запускается команда выше. Обычные установки из GitHub следует вернуть на GitHub marketplace после публикации этой версии.

Старые проектные копии, включая незакоммиченные изменения, сохранены в игнорируемой `.swissknifeman/backups/native-marketplace-20260914/`. Не восстанавливайте их в `.agents`: иначе они снова перекроют native-набор. Список native плагинов проверяется `codex plugin list --json`, источник — `codex plugin marketplace list --json`.

Транспорт текущей сессии не перечитывает первоначальный каталог автоматически. В этой сессии Task-инструкции и Python runtime прочитаны напрямую из нового native cache 0.16.2. Следующие сессии получают обновлённый каталог от Codex.
