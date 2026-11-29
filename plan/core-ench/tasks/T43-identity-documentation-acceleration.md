---
id: T43
slug: identity-documentation-acceleration
wave: 11
kind: source
depends_on: [T41]
specs: [S00, S10]
audits: [OPS]
evidence: plan/core-ench/evidence/T43.json
log_dir: storage/hybrid/modernization/T43
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T43: Отдача приватной документации Identity `/documentation/` через Nginx `X-Accel-Redirect` (`location ^~ internal` + `private, no-store`)

## 1. Цель и наблюдаемый дефект

Устранить чтение статических ассетов приватной документации VitePress целиком в PHP-память и переключить их выдачу на Nginx `X-Accel-Redirect`, сохранив **живую проверку админ-сессии в PHP** на каждом запросе, защиту от cache-poisoning/утечки в общие кэши (`Cache-Control: private, no-store`) и защиту от перехвата regex-локацией статики в Nginx (`D09`).

Наблюдаемые дефекты в ревизии `6503d7ba675645364dd5475f927e4c42a0a94125`:
1. **`modules/identity/Identity/src/Presentation/Http/PrivateDocumentation.php:40-51`**: `read()` на каждый запрос `.html`/`.js`/`.css`/`.svg` загружает весь файл в PHP-строку через `file_get_contents($target)` (`L40`), считает `hash('sha256', $contents)` в PHP heap (`L41`) и возвращает `response($contents, 200, $headers)` (`L51`) через PHP-FPM, занимая FPM-воркер и память на каждый статический ассет. Кроме того, `PrivateDocumentation::read()` не выставляет заголовок `Cache-Control: private, no-store` самостоятельно (полагаясь только на внешний middleware `IdentityAuthResponse`).
2. **`modules/identity/Identity/src/Presentation/Http/DocumentationController.php:22-33`**: в неаутентифицированной (`L25-27`, `302`) и неавторизованной (`L28-30`, `403`) ветках заголовок `Cache-Control: private, no-store` не выставляется явно на самом ответе контроллера (двойная защита отсутствует).
3. **`docker/nginx/default.conf:42-46`** и **`docker/app.Dockerfile:55-61`**: в образе `identity-with-documentation` нет внутренней Nginx-локации `location ^~ /_internal_docs/ { internal; ... }`. При наивном добавлении `location /_internal_docs/` **без модификатора `^~`** Nginx перенаправит любой `X-Accel-Redirect` на `.js`/`.css`/`.svg`/`.woff2` в regex-блок `location ~* \.(jpg|jpeg|png|gif|ico|css|js|svg|woff|woff2|ttf|eot)$` (`default.conf:42-46`), который либо вернёт `404` (ища файл в `/var/www/html/public/`), либо повесит **`Cache-Control: public, immutable`** на приватную документацию!

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьерная задача `T41` завершена (`plan/core-ench/evidence/T41.json` имеет `"status": "done"`).
- В `T13` (`tools/bin/image`) уже добавлен staging каталога `docker/nginx/` в build context `$ctx`, а в `T34` обновлена стадия `runtime` в `docker/app.Dockerfile`.
- `T42` и `T44` могут выполняться параллельно в волне 11: их `write_scope` не пересекаются с `T43`.

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` (§1, §2, §5 — формат `plan/core-ench/evidence/T43.json`, `canonical_metadata_deltas`, строгие границы `write_scope`).
2. `plan/core-ench/specs/S10-production-lifecycle.md` (Часть IV `§4.1–§4.4` и пункт чеклиста `T43` — конфигурация `documentation-internal.conf`, подключение в `docker/app.Dockerfile`, логика `DocumentationController` и `PrivateDocumentation`, обязательный `^~` и `private, no-store`, тесты).
3. Файлы `read_scope` и целевые исходники:
   - `docker/nginx/default.conf` (строки `18-20` `location ^~ /documentation/` и `42-46` regex-локация статики с `public, immutable`)
   - `docs/.vitepress/config.mts` (строка `26`: `router: { prefetchLinks: process.env.VITEPRESS_PRIVATE_DOCS !== '1' }` — **не трогать**, проверять сохранность!)
   - `modules/identity/Identity/src/Presentation/Http/DocumentationController.php`
   - `modules/identity/Identity/src/Presentation/Http/PrivateDocumentation.php`
   - `modules/identity/Identity/tests/Feature/Boundary/PrivateDocumentationTest.php`
   - `modules/identity/Identity/src/IdentityServiceProvider.php` (read-only: строки `95-96` показывают, что провайдер вызывает `new PrivateDocumentation(base_path('var/private-documentation'))` с 1 аргументом — **не менять `IdentityServiceProvider.php`**, он вне `write_scope`!)
   - `docker/app.Dockerfile` (актуальная версия после `T13`, `T23`, `T34`).

## 3. Строгий `write_scope` и границы

Список файлов скопирован 1-в-1 из `plan/core-ench/write-scopes.json` для `T43` (`uses_gen_set: false`):

### Разрешено модифицировать (`modify`)
- `modules/identity/Identity/src/Presentation/Http/DocumentationController.php`
- `modules/identity/Identity/src/Presentation/Http/PrivateDocumentation.php`
- `modules/identity/Identity/tests/Feature/Boundary/PrivateDocumentationTest.php`
- `docker/app.Dockerfile`

### Разрешено создать (`create`)
- `docker/nginx/documentation-internal.conf`
- `tools/tests/documentation-acceleration.sh`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T43.json`

### Дополнительное чтение (`read_scope`)
- `docker/nginx/default.conf`
- `docs/.vitepress/config.mts`

### Не трогать / Out-of-Scope
- `docker/nginx/default.conf` (общий шаблон для всех сервисов; инъекция `documentation-internal.conf` выполняется строго в стадии `identity-with-documentation` файла `docker/app.Dockerfile`!).
- `docs/.vitepress/config.mts` (`prefetchLinks: process.env.VITEPRESS_PRIVATE_DOCS !== '1'` уже реализовано на `L26` и должно остаться без изменений).
- `modules/identity/Identity/src/IdentityServiceProvider.php` и `modules/identity/Identity/routes.php` (не входят в `write_scope`; `PrivateDocumentation` обязан оставаться совместимым с 1-аргументным вызовом `new PrivateDocumentation($root)`!).
- `tools/bin/compose-prod`, `compose.prod.yaml`, `compose.prod.files.yaml` и все файлы из `plan/core-ench/inventory/generated-files.json`.
- Стадии `build`, `runtime` и `service` файла `docker/app.Dockerfile` (менять ТОЛЬКО стадию `identity-with-documentation`!).

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `docker/nginx/documentation-internal.conf`
Создать файл точно по `S10` §4.2:
```nginx
# Private Identity documentation served ONLY after live admin auth via X-Accel-Redirect.
# ^~ is MANDATORY to prevent regex static location (~* \.(js|css|...)) from hijacking
# internal redirects and attaching Cache-Control: public, immutable.
location ^~ /_internal_docs/ {
    internal;
    alias /var/www/html/var/private-documentation/site/;
    default_type application/octet-stream;

    # Never cache private documentation in shared proxies or browser disk cache.
    add_header Cache-Control "private, no-store" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Cross-Origin-Resource-Policy "same-origin" always;
    add_header Referrer-Policy "no-referrer" always;

    # Never follow symlinks escaping the built documentation tree.
    disable_symlinks on from=/var/www/html/var/private-documentation/site;
}
```
Убедиться, что:
- Присутствует модификатор **`^~`** в `location ^~ /_internal_docs/`.
- Присутствует директива **`internal;`**.
- Завершающий `/` есть и в `/_internal_docs/`, и в `alias /var/www/html/var/private-documentation/site/;` (иначе Nginx склеит пути неверно!).
- Заголовок `Cache-Control "private, no-store" always;` выставлен явно.

### Шаг 2. Подключить `documentation-internal.conf` и env в стадии `identity-with-documentation` файла `docker/app.Dockerfile`
Обновить **только** стадию `FROM runtime AS identity-with-documentation` в `docker/app.Dockerfile` (по `S10` §4.2):
```dockerfile
FROM runtime AS identity-with-documentation
USER root
RUN --mount=type=bind,source=private-documentation,target=/tmp/private-documentation \
    mkdir -p /var/www/html/var \
    && cp -R /tmp/private-documentation /var/www/html/var/private-documentation \
    && chmod -R a=rX /var/www/html/var/private-documentation
COPY --chmod=644 docker/nginx/documentation-internal.conf /etc/nginx/edufy-snippets/documentation-internal.conf
RUN mkdir -p /etc/nginx/server-opts.d \
    && cp /etc/nginx/edufy-snippets/documentation-internal.conf /etc/nginx/server-opts.d/90-documentation-internal.conf \
    && if [ -f /etc/nginx/conf.d/default.conf ]; then \
         sed -i '/location \^~ \/documentation\//i\    include /etc/nginx/edufy-snippets/documentation-internal.conf;' /etc/nginx/conf.d/default.conf; \
       fi \
    && nginx -t
ENV IDENTITY_DOCS_X_ACCEL_REDIRECT=1
USER www-data
```
**Пояснение по `serversideup/php:8.5-fpm-nginx`:**
- В базовом образе `serversideup` server-level конфиги подхватываются из `/etc/nginx/server-opts.d/*.conf` (которая включается внутрь `server { ... }` через `10-init-webserver-config.sh`), а при наличии `/etc/nginx/conf.d/default.conf` с `location ^~ /documentation/` также срабатывает `include`.
- Проверить при сборке (`nginx -t`), что не возникает дублирования `location ^~ /_internal_docs/` (если `/etc/nginx/site-opts.d/http.conf` уже включает `/etc/nginx/server-opts.d/*.conf` И `/etc/nginx/conf.d/default.conf` одновременно, оставить **ровно один** активный путь подключения, чтобы `nginx -t` гарантированно проходил без ошибки `duplicate location "/_internal_docs/"`!).
- Переменная `ENV IDENTITY_DOCS_X_ACCEL_REDIRECT=1` задаётся прямо в стадии `identity-with-documentation`, поэтому в продакшн-контейнере `identity-http` ускорение активно без правки `IdentityServiceProvider.php` и `compose-prod`, а в локальных PHPUnit-тестах по умолчанию выключено (если не включено явно через config/env/конструктор).

### Шаг 3. Обновить `modules/identity/Identity/src/Presentation/Http/DocumentationController.php`
В `DocumentationController::show()` (`L22-33`):
1. Сохранить порядок проверок **строго до** `$site->read($path)`:
   - `$session = $this->sessions->current($request);`
   - Если `$session === null`: вернуть `new RedirectResponse('/documentation/login?next='.rawurlencode($this->destination($request->getPathInfo())), 302, ['Cache-Control' => 'private, no-store'])` (никогда не выставлять `X-Accel-Redirect`!).
   - Если `! $accounts->isPlatformAdministrator($session->account_id)`: вернуть `response('Access requires a platform administrator account.', 403, ['Cache-Control' => 'private, no-store'])` (никогда не выставлять `X-Accel-Redirect`!).
2. При успешной авторизации вызвать `return $site->read($path);`.
3. В `form()`, `login()`, `logoutForm()`, `logout()` поведение и CSRF-защиту не менять (при желании добавить `'Cache-Control' => 'private, no-store'` в `FORM_HEADERS`).

### Шаг 4. Обновить `modules/identity/Identity/src/Presentation/Http/PrivateDocumentation.php`
В `PrivateDocumentation`:
1. **Конструктор (100% обратно-совместим с `IdentityServiceProvider.php:96`):**
   ```php
   public function __construct(
       private string $root,
       private ?bool $accelRedirect = null,
   ) {}
   ```
   Добавить приватный метод `private function useAccelRedirect(): bool`:
   - Если `$this->accelRedirect !== null`, вернуть `$this->accelRedirect`.
   - Иначе проверить `config('identity.documentation.accel_redirect')` (если не `null`, привести к `bool`).
   - Иначе проверить `getenv('IDENTITY_DOCS_X_ACCEL_REDIRECT')`: вернуть `in_array(strtolower(trim((string) $env)), ['1', 'true', 'yes', 'on'], true)`.
2. **Сигнатура `read(string $path): Response`:** изменить импорт `Response` на `Symfony\Component\HttpFoundation\Response` (чтобы поддерживать и `Illuminate\Http\Response`, и `Symfony\Component\HttpFoundation\BinaryFileResponse` / `StreamedResponse`).
3. **Сохранить 100% существующих проверок безопасности (`L15-39`) ДО выдачи файла:**
   - `realpath($this->root) === $this->root`, наличие `manifest.json` и `site/`.
   - Разрешение `$file` по `match (true)` (`L23-29`).
   - Проверка `self::safePath($file)`, допустимого `$mime` из `resources/documentation-mime.json`, совпадения `$entry['mime'] === $mime`, и формата 64-hex `$entry['sha256']`.
   - Проверка `realpath($target) === $target && is_file($target)` (защита от symlink escape и path traversal).
   - На **всех** `404`-ветках добавлять `'Cache-Control' => 'private, no-store'` и никогда не возвращать `X-Accel-Redirect`.
4. **Потоковая проверка SHA-256 без загрузки файла в PHP heap:**
   Заменить `file_get_contents($target)` + `hash('sha256', $contents)` (`L40-41`) на:
   ```php
   $actualHash = @hash_file('sha256', $target);
   if (! is_string($actualHash) || ! hash_equals($entry['sha256'], $actualHash)) {
       return response('Page not found.', 404, ['Cache-Control' => 'private, no-store']);
   }
   ```
   `hash_file()` работает потоково в C-слое без аллокации всего содержимого файла в памяти PHP.
5. **Формирование заголовков ответа:**
   ```php
   $headers = [
       'Content-Type' => $mime,
       'Cache-Control' => 'private, no-store',
       'X-Content-Type-Options' => 'nosniff',
       'Cross-Origin-Resource-Policy' => 'same-origin',
       'Referrer-Policy' => 'no-referrer',
   ];
   if (str_starts_with($mime, 'text/html;')) {
       $headers['Content-Security-Policy'] = "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'none'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:";
   }
   ```
6. **Два режима выдачи:**
   - **Если `$this->useAccelRedirect() === true` (production `identity-http`):**
     ```php
     $headers['X-Accel-Redirect'] = '/_internal_docs/'.implode('/', array_map('rawurlencode', explode('/', $file)));
     $headers['X-Accel-Buffering'] = 'no';

     return response('', 200, $headers);
     ```
     Обратите внимание: для `guide/@search.js` функция `rawurlencode('@search.js')` выдаст `%40search.js`, что корректно декодируется Nginx при внутреннем редиректе `X-Accel-Redirect` (если файл содержит пробелы или `@`).
   - **Если `$this->useAccelRedirect() === false` (локальные PHPUnit-тесты без Nginx):**
     Вернуть потоковый `BinaryFileResponse` (`new BinaryFileResponse($target, 200, $headers, false, null, false, false)` — без ETag/Last-Modified, чтобы не включать кэширование) ИЛИ `response()->stream(...)` с чтением чанками по `65536` байт через `fopen`/`fpassthru`.
     **ВАЖНО для `PrivateDocumentationTest.php`:** существующий тест `L57-61` вызывает `$this->get('/documentation/')->assertOk()->assertContent('private home')` и `$this->head('/documentation/guide/@search.js')->assertOk()->assertContent('')`! Убедитесь, что `TestResponse::assertContent(...)` в Laravel 13 корректно читает тело (для `BinaryFileResponse` Laravel's `getContent()` возвращает `false`, тогда как `streamedContent()` читает буфер; для `StreamedResponse` — проверьте поведение `assertContent`! Если `BinaryFileResponse` ломает `assertContent('private home')`, используйте `BinaryFileResponse` только при наличии стриминга или убедитесь на реальном прогоне `PrivateDocumentationTest`, что `assertContent()` на `L57-61` и `HEAD` на `L63` проходят с `exit 0` без переписывания существующих assertions!).
     Конкретное правило: `response()->stream(static function () use ($target): void { $fh = fopen($target, 'rb'); if (is_resource($fh)) { fpassthru($fh); fclose($fh); } }, 200, $headers)` либо `readfile($target)` внутри `StreamedResponse` — проверить на запуске `PrivateDocumentationTest` совместимость с `assertContent()`; если `TestResponse::assertContent()` в Laravel 13 сравнивает `$this->getContent()` (который пуст для `StreamedResponse`/`BinaryFileResponse`), то использовать потоковый `readfile` или `stream` только там, где тест поддерживает `streamedContent`, либо в fallback-режиме `accelRedirect=false` проверить, как работает `TestResponse::assertContent()` в установленном Laravel `v13.35.0`, и выбрать реализацию, проходящую ВСЕ существующие assertions `PrivateDocumentationTest` на `100%` без ослабления проверок.

### Шаг 5. Расширить `modules/identity/Identity/tests/Feature/Boundary/PrivateDocumentationTest.php`
Сохранить все 4 существующих теста (`L47-117`) без ослабления и добавить новые тестовые методы:
1. `test_accel_redirect_mode_returns_empty_body_and_internal_redirect_headers_only_for_platform_admin`:
   - Зарегистрировать `$this->app->instance(PrivateDocumentation::class, new PrivateDocumentation($this->artifacts, true));` (или включить `config(['identity.documentation.accel_redirect' => true])`).
   - Гость (`GET /documentation/guide/@search.js`) → `302`, `Location: /documentation/login?...`, `Cache-Control` содержит `no-store`, заголовок `X-Accel-Redirect` **ОТСУТСТВУЕТ** (`assertHeaderMissing('X-Accel-Redirect')`).
   - Авторизованный не-админ (`GET /documentation/guide/@search.js`) → `403`, `Cache-Control` содержит `no-store`, `assertHeaderMissing('X-Accel-Redirect')`.
   - Авторизованный платформенный админ:
     - `GET /documentation/` → `200`, пустое тело `assertContent('')`, `X-Accel-Redirect: /_internal_docs/index.html`, `X-Accel-Buffering: no`, `Content-Type: text/html; charset=utf-8`, `Cache-Control` содержит `private` и `no-store`, присутствует `Content-Security-Policy`, `X-Content-Type-Options: nosniff`, `Cross-Origin-Resource-Policy: same-origin`, `Referrer-Policy: no-referrer`.
     - `GET /documentation/guide/@search.js` → `200`, пустое тело `assertContent('')`, `X-Accel-Redirect: /_internal_docs/guide/%40search.js`, `Content-Type: text/javascript; charset=utf-8`, `Cache-Control` содержит `private` и `no-store`, `assertHeaderMissing('Content-Security-Policy')`.
   - После отзыва админских прав (`is_platform_admin => false`) или блокировки (`blocked_at => now()`) следующий запрос немедленно возвращает `403`/`302` и `assertHeaderMissing('X-Accel-Redirect')`.
2. `test_accel_redirect_mode_blocks_traversal_unlisted_tampered_and_symlink_without_emitting_redirect`:
   - При включённом `accelRedirect = true` и авторизованном админе:
     - `GET /documentation/../manifest.json`, `GET /documentation/..%2fmanifest.json`, `GET /documentation/manifest.json`, `GET /documentation/extra.html`, изменённый по SHA-256 `index.html`, symlink `guide/topic.html` → все возвращают `404` и `assertHeaderMissing('X-Accel-Redirect')`!

### Шаг 6. Создать `tools/tests/documentation-acceleration.sh`
Создать исполняемый bash-скрипт (`chmod +x tools/tests/documentation-acceleration.sh`) строго по `S10` §4.4:
1. **Статические проверки конфигурации:**
   - `docker/nginx/documentation-internal.conf` существует и содержит:
     - `location ^~ /_internal_docs/` (обязательно с **`^~`**!)
     - `internal;`
     - `alias /var/www/html/var/private-documentation/site/;`
     - `add_header Cache-Control "private, no-store" always;`
     - `add_header X-Content-Type-Options "nosniff" always;`
     - `disable_symlinks on from=/var/www/html/var/private-documentation/site;`
   - `docker/app.Dockerfile` в стадии `identity-with-documentation` копирует `docker/nginx/documentation-internal.conf`, запускает `nginx -t` и выставляет `IDENTITY_DOCS_X_ACCEL_REDIRECT=1`.
   - `docs/.vitepress/config.mts` по-прежнему содержит `prefetchLinks: process.env.VITEPRESS_PRIVATE_DOCS !== '1'`.
2. **Живая проверка поведения Nginx (`nginx -t` + реальный HTTP-прогон при наличии `docker`):**
   - Поднять временный контейнер на базе `serversideup/php:8.5-fpm-nginx` (digest из `plan/core-ench/inventory/baseline.json`) или локальный Nginx-стенд с подключёнными `docker/nginx/default.conf` + `docker/nginx/documentation-internal.conf`, фиктивным сайтом `/var/www/html/var/private-documentation/site/{index.html,assets/app.js}` и простым PHP-заглушечным `/var/www/html/public/index.php`, имитирующим `DocumentationController` (возвращающим `X-Accel-Redirect: /_internal_docs/assets/app.js` при заголовке `X-Test-Admin: 1`, иначе `302`).
   - Проверить живыми `curl -i` запросами:
     1. Прямой `GET /_internal_docs/index.html` → **`404`** (внешний доступ запрещён директивой `internal;`).
     2. Прямой `GET /_internal_docs/assets/app.js` → **`404`** (НЕ перехвачен regex-локацией `~* \.(js|css)$`!).
     3. Авторизованный `GET /documentation/assets/app.js` (с `X-Test-Admin: 1`) → **`200`**, тело равно содержимому `site/assets/app.js` (отдано самим Nginx!), заголовок `Cache-Control` содержит `private, no-store` и **НЕ содержит** `public` или `immutable`, заголовок `X-Accel-Redirect` скрыт от клиента!
     4. Неавторизованный `GET /documentation/assets/app.js` (без `X-Test-Admin`) → **`302`**, тело не содержит JS-ассет.
   - При недоступности Docker возвращать ненулевой код выхода (или явный fail-closed, не маскируя live Nginx check под `pass`!).

### Шаг 7. Оформить `canonical_metadata_deltas` и квитанцию `plan/core-ench/evidence/T43.json`
В `plan/core-ench/evidence/T43.json` записать `canonical_metadata_deltas` для барьера `T45`:
```json
"canonical_metadata_deltas": [
  {
    "target_barrier": "T45",
    "kind": "identity_image_and_workspace_check",
    "reason": "Updated identity-with-documentation stage in docker/app.Dockerfile and added docker/nginx/documentation-internal.conf",
    "commands": [
      "php tools/bin/workspace check",
      "bash tools/tests/documentation-acceleration.sh"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без ослабления:** все 4 существующих теста в `modules/identity/Identity/tests/Feature/Boundary/PrivateDocumentationTest.php` (`test_guest_login_reopens_the_page_and_signed_in_display_checks_current_authority`, `test_csrf_invalid_login_safe_redirect_and_durable_logout`, `test_authenticated_non_admin_and_an_expired_or_revoked_session_cannot_read_assets`, `test_only_manifested_files_with_their_original_bytes_and_allowed_mime_are_served`).
- **Намеренно дополняются:** в `PrivateDocumentationTest.php` добавляются 2 новых теста, покрывающих режим `X-Accel-Redirect` (успешная выдача админу, отсутствие `X-Accel-Redirect` для гостя/не-админа/отозванной сессии, блокировка traversal/symlink/tamper в accel-режиме).

## 6. Новые проверки и команды верификации

Создать каталог `mkdir -p storage/hybrid/modernization/T43` и запустить:

1. **Интеграционный тест модуля `Identity` (`PrivateDocumentationTest`):**
   ```bash
   tools/bin/suite identity Identity integration --filter=PrivateDocumentationTest \
     | tee storage/hybrid/modernization/T43/private-documentation-test.log
   ```
   Ожидаемый результат: `exit 0`, все 6 тестов (4 существующих + 2 новых) прошли, `0 skipped`.
2. **Контрактная и live-Nginx проверка ускорения документации:**
   ```bash
   bash tools/tests/documentation-acceleration.sh \
     | tee storage/hybrid/modernization/T43/documentation-acceleration.log
   ```
   Ожидаемый результат: `exit 0`; подтверждены `404` на `/_internal_docs/assets/app.js`, `200` + `Cache-Control: private, no-store` (и отсутствие `public, immutable`) на `/documentation/assets/app.js`, `nginx -t` успешен.
3. **Проверка контракта плана:**
   ```bash
   php tools/bin/plan-check --verify-diff T43 | tee storage/hybrid/modernization/T43/plan-check-diff.log
   php tools/bin/plan-check --verify-evidence T43 | tee storage/hybrid/modernization/T43/plan-check-evidence.log
   ```
   Ожидаемый результат: `exit 0` на обеих командах.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - `PrivateDocumentation::__construct(string $root, ?bool $accelRedirect = null)` полностью совместим с текущим вызовом в `IdentityServiceProvider.php:96`.
  - Вне `identity-with-documentation` (включая все тесты и dev-окружения без Nginx) `IDENTITY_DOCS_X_ACCEL_REDIRECT` не задан, и контроллер продолжает отдавать содержимое напрямую через PHP.
  - Прочие 13 сервисов (стадия `service` / `runtime`) не затрагиваются, т.к. `documentation-internal.conf` добавляется исключительно в стадию `identity-with-documentation`.
- **Безопасный откат:**
  - Мгновенный runtime-откат без пересборки образа: выставить `IDENTITY_DOCS_X_ACCEL_REDIRECT=0` в окружении `identity-http` (выдача вернётся на прямой PHP-ответ с сохранением всех проверок и `private, no-store`).
  - Полный откат кода: `git revert` коммита `T43` (миграций БД и изменений контрактов нет).

## 8. Ловушки ревьюера

Чеклист для `reviewer_traps_verified` в `plan/core-ench/evidence/T43.json`:
1. **Модификатор `^~` в `documentation-internal.conf`:** строка строго `location ^~ /_internal_docs/ {`, а НЕ `location /_internal_docs/ {` (иначе `default.conf:42-46` перехватит `.js`/`.css` и навесит `Cache-Control: public, immutable`).
2. **Запрет внешнего доступа (`internal;`):** прямой HTTP-запрос `GET /_internal_docs/index.html` и `GET /_internal_docs/assets/app.js` в реальном Nginx возвращает `404`.
3. **Отсутствие `public, immutable` на приватных JS/CSS ассетах:** авторизованный `GET /documentation/assets/app.js` возвращает `200`, тело отдано Nginx, `Cache-Control` содержит `private, no-store` и НЕ содержит `public` или `immutable`.
4. **Живая проверка auth до `X-Accel-Redirect`:** гость (`302`), не-админ (`403`), отозванная сессия (`302`), путь traversal/symlink/tamper (`404`) **никогда** не получают заголовок `X-Accel-Redirect`.
5. **Отсутствие `file_get_contents()` для тела документации:** целостность SHA-256 проверяется через потоковый `hash_file('sha256', $target)`, а не через загрузку всего файла в PHP-строку.
6. **Сохранность `prefetchLinks: false`:** `docs/.vitepress/config.mts:26` не изменён и проверен тестом `documentation-acceleration.sh`.
7. **Отсутствие дублирования Nginx location в образе:** `nginx -t` в стадии `identity-with-documentation` проходит с `exit 0`.
8. **Строгий `write_scope`:** `IdentityServiceProvider.php`, `docker/nginx/default.conf`, `docs/.vitepress/config.mts` и `GEN`-файлы не модифицированы; `plan-check --verify-diff T43` и `--verify-evidence T43` вернули `exit 0`.
