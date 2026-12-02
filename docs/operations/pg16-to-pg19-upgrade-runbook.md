# Обновление Edufy с PostgreSQL 16 до PostgreSQL 19

Для чистой установки используйте сгенерированный `compose.prod.yaml` или `compose.prod.files.yaml` с пустым томом. Для действующей БД `edufy` нужен логический перенос в **новый том `pgsql19_data`**. Том с `PG_VERSION=16` сохраняет формат PG16 при смене образа. Подключать его к PG19 запрещено.

## Производственное окно

1. Запишите текущие имя проекта Compose, точное имя тома PG16, digest образа, версию приложения, используемый production-манифест и параметры подключения. Сохраните прежнюю конфигурацию и доступ к секретам. Подготовьте отдельные хранилища для логического дампа, физического бэкапа PG19 и архива WAL. Дамп ролей содержит хеши паролей. Храните его вместе с закрытыми бэкапами, с правами `0600`, за пределами репозитория и публикуемых логов.
2. Включите maintenance на входе, остановите все `*-http`, `*-worker`, `*-scheduler`, realtime, внешних писателей и запуск миграций. Дождитесь завершения транзакций. Закройте доступ к источнику для всех, кроме оператора, проверьте сессии в `pg_stat_activity` и отсутствие подготовленных транзакций в `pg_prepared_xacts`. На время сверки только оператор выполняет команды. `db matrix` выполняет в том числе реальные DDL/DML под сервисными ролями. Сохраните резервную копию PG16 до этой проверки.
3. Экспортируйте `EDUFY_DB_HOST`, `EDUFY_DB_PORT`, `EDUFY_DB_DATABASE=edufy`, `EDUFY_DB_ADMIN_USER` и действующие секреты администратора и LOGIN-ролей (либо штатный файловый режим). Снимите на **PG16** `db catalog`, `db verify --catalog=…`, `db matrix`, полный снимок ACL и контрольные суммы таблиц командами ниже. Сохраните список расширений и версий. Снимите `pg_dumpall --roles-only` и `pg_dump -Fc` со всеми владельцами и ACL. Остановите PG16, отключите запись в старый том и храните его как read-only снимок. С этого момента исходное состояние зафиксировано.
4. Инициализируйте права томов WAL и физического бэкапа как в фазе B. Поднимите только PG19 на новом пустом томе. Для Compose задайте в операционном override физический том через `volumes.pgsql_data.external: true` и `volumes.pgsql_data.name: pgsql19_data`. Добавьте к сервису тома архива и бэкапа, параметры архивирования из фазы B и сохраните эти настройки для последующих перезапусков. При первой инициализации укажите `POSTGRES_DB=postgres` **только сервису pgsql** и прежнего bootstrap-администратора. Имя прикладной БД в приложениях остаётся `edufy`. Проверьте результат `docker compose config` и фактический `docker inspect` перед восстановлением. Mount target PG19 равен `/var/lib/postgresql`, `PGDATA` наследуется из образа.
5. Восстановите роли с атрибутами, паролями и членством, затем БД через `pg_restore --create -d postgres --exit-on-error`. В фазе B показано, как убрать единственную коллизию с уже созданным bootstrap-администратором. Ветка `--create` восстанавливает владельца и `pg_database.datacl`, включая отзыв у PUBLIC прав CONNECT и TEMPORARY. Выполните `REINDEX DATABASE` и `ANALYZE` двумя вызовами `psql -c`. При ошибке оставьте трафик закрытым, разберите причину и повторите восстановление в свежий том.
6. Переключите **операторское** подключение непосредственно на восстановленную БД PG19. Из фазы C выполните проверку версии и каталога данных, запрос расширений и блок команд от первого `acl "$dst"` до сравнения контрольных сумм. Для этих команд задайте `dst` равным имени production-контейнера, а `db` — имени восстановленной БД. Используйте функции из фазы A и тот же список схем, что при съёме исходного снимка. Требуются PG19, ожидаемый каталог данных, расширения, идентичные ACL **до и после** `db grants all`, успешные `db verify` (V1–V6, в том числе владельцы, K1/K2, FK и триггеры) и `db matrix` для 51 роли. Для всех критичных таблиц должны совпасть число строк и SHA-256. Любое расхождение блокирует открытие трафика. В PG19 владелец отношения получает дополнительное право MAINTAIN. При сравнении ACL функция `acl` опускает только MAINTAIN, выданное владельцем самому себе без grant option. При `NULL` в ACL функция раскрывает стандартные права соответствующего типа объекта через `acldefault`. Права прикладных ролей сверяются полностью. Sentinel-строки и таблица пробы перезапуска ниже предназначены только для учебной БД.
7. До открытия записи снимите и проверьте физический `pg_basebackup` PG19, переключите WAL и убедитесь в поступлении сегмента в независимый архив по процедуре D. Сохраните бэкап и всю цепочку WAL вне домена отказа primary. Переключите endpoint приложений на проверенный PG19, запишите момент открытия writers, возобновите обработку очередей и HTTP. Наблюдайте за ошибками подключений, обработкой outbox и `pg_stat_archiver`.

**Pre-write rollback.** Пока прикладная запись закрыта и на PG19 нет новых бизнес-транзакций, остановите PG19, верните прежние compose, образ PG16 и endpoint. Снимите защиту от записи со старого тома только для запуска прежнего PG16. На нём повторите `php tools/bin/db catalog --out="$LOG_DIR/rollback-catalog.json"` и `php tools/bin/db verify --catalog="$LOG_DIR/rollback-catalog.json" --out="$LOG_DIR/rollback-verify.json"`. После успешной проверки откройте writers. При соблюдении границы все исходные записи сохранены.

**Post-write forward recovery.** После первой прикладной транзакции на PG19 возврат на замороженный PG16 запрещён. Если факт записи неизвестен, применяйте процедуру post-write. Изолируйте отказавший primary, сохраните доступный хвост WAL, восстановите PG19 из его физического бэкапа и непрерывного архива до последней подтверждённой записи. При разрыве цепочки зафиксируйте достижимую позицию и возможную потерю данных, держите writers закрытыми. Проверьте бизнес-записи, каталог, матрицу и возобновление архивации на новой timeline до открытия записи. Допустимы также исправление на действующем PG19 или заранее настроенная и проверенная обратная логическая репликация с подтверждённым применением всех транзакций на подписчике.

## Учебный прогон на хосте

Выполните Bash-блоки A–D последовательно в одном отдельном shell из корня Edufy. Нужны Docker, PHP 8.6 с `pdo_pgsql`, установленные зависимости приложений из текущего checkout, `openssl`, `jq`, `sha256sum` и два свободных loopback-порта. Имена контейнеров уникальны для прогона, Docker выделяет свежие тома. Отчёты сохраняются в `storage/hybrid/packs-int/P0.2`. Дамп и роли лежат отдельно. Команды удаления в фазе D относятся исключительно к учебным ресурсам.

### A. PG16, 12 owner-схем и исходное состояние

```bash
set -euo pipefail
umask 077
mkdir -p storage/hybrid/packs-int/P0.2
LOG_DIR=$(mktemp -d storage/hybrid/packs-int/P0.2/drill-XXXXXXXX)
DUMP_DIR=$(mktemp -d)
run_id=${LOG_DIR##*/}
src=p02-${run_id}-16
dst=p02-${run_id}-19
rec=p02-${run_id}-recovered
pg16=${EDUFY_PG16_DRILL_IMG:-pgvector/pgvector:pg16}
pg19=pgvector/pgvector:pg19@sha256:89879f41d564f67b0c1462a491d16fcbc6de39ac10db17e7a4bba2138a5e0ba5
v16=$(docker volume create)
v19=$(docker volume create)
wal=$(docker volume create)
backup=$(docker volume create)
export EDUFY_DB_HOST=127.0.0.1 EDUFY_DB_PORT=15416 EDUFY_DB_DATABASE=edufy_upgrade_drill
export EDUFY_DB_ADMIN_USER=edufy_drill_admin
EDUFY_DB_ADMIN_PASSWORD=$(openssl rand -hex 20)
export EDUFY_DB_ADMIN_PASSWORD
unset EDUFY_SECRET_MODE
admin=$EDUFY_DB_ADMIN_USER
db=$EDUFY_DB_DATABASE
# Служебная БД postgres должна существовать, прикладную БД создаст db provision / pg_restore.
export POSTGRES_PASSWORD=$EDUFY_DB_ADMIN_PASSWORD
init=(-e POSTGRES_USER="$admin" -e POSTGRES_PASSWORD -e POSTGRES_DB=postgres)
php tools/bin/db roles > "$LOG_DIR/roles.json"
jq -e '.roles | length == 51' "$LOG_DIR/roles.json" >/dev/null
while read -r role; do
  pass=$(openssl rand -hex 20)
  export "EDUFY_DB_PASSWORD_${role^^}=$pass"
done < <(jq -r '.roles[] | select(.login) | .role' "$LOG_DIR/roles.json")
jq -sr 'map(select(.db.schema != null)) | sort_by(.id) | reverse[] | [.id,.db.schema] | @tsv' \
  apps/*/service.json > "$LOG_DIR/owners.tsv"
test "$(wc -l < "$LOG_DIR/owners.tsv")" -eq 12

# TCP проверяет основной сервер после остановки временного initdb-сервера entrypoint.
ready() {
  local i
  for i in {1..60}; do
    if docker exec "$1" pg_isready -h 127.0.0.1 -U "$admin" -d postgres >/dev/null; then return 0; fi
    sleep 1
  done
  return 1
}
sql() {
  local container=$1 database=$2
  shift 2
  docker exec -i -e 'PGOPTIONS=-c timezone=UTC -c datestyle=ISO,YMD' "$container" \
    psql -X -qAt -v ON_ERROR_STOP=1 -U "$admin" -d "$database" "$@"
}
catalog_verify() {
  php tools/bin/db catalog --out="$LOG_DIR/$1-catalog.json"
  php tools/bin/db verify --catalog="$LOG_DIR/$1-catalog.json" --out="$LOG_DIR/$1-verify.json"
}
acl() {
  sql "$1" "$db" <<'SQL' | LC_ALL=C sort
WITH ns AS (
  SELECT * FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'
), objects(kind, name, owner_oid, acl) AS (
  SELECT 'database', datname::text, datdba, coalesce(datacl, acldefault('d', datdba)) FROM pg_database WHERE datname=current_database()
  UNION ALL SELECT 'schema', nspname::text, nspowner, coalesce(nspacl, acldefault('n', nspowner)) FROM ns
  UNION ALL SELECT 'relation', format('%I.%I', n.nspname,c.relname), c.relowner,
    coalesce(c.relacl, acldefault(CASE WHEN c.relkind='S' THEN 's' ELSE 'r' END::"char", c.relowner))
    FROM pg_class c JOIN ns n ON n.oid=c.relnamespace WHERE c.relkind IN ('r','p','v','m','f','S')
)
SELECT json_build_array(kind, name, pg_get_userbyid(owner_oid),
  ARRAY(
    SELECT entry FROM (
      SELECT jsonb_build_array(pg_get_userbyid(grantor),
        CASE WHEN grantee <> 0 THEN pg_get_userbyid(grantee) END,
        privilege_type, is_grantable) AS entry
      FROM aclexplode(acl)
      WHERE NOT (kind = 'relation' AND privilege_type = 'MAINTAIN'
        AND grantee = owner_oid AND grantor = owner_oid AND NOT is_grantable)
    ) AS privileges ORDER BY entry::text COLLATE "C"
  ))::text FROM objects;
SQL
}
# Хешируем поток строк в порядке UUID. Пустые таблицы тоже имеют имя, счётчик и хеш.
checksums() {
  local table count hash schema
  local tables=(school.org_school_types school.org_schools commerce.bil_credit_accounts files.att_files)
  while read -r _ schema; do tables+=("$schema.carrier_outbox"); done < "$LOG_DIR/owners.tsv"
  for table in "${tables[@]}"; do
    count=$(sql "$1" "$db" -c "SELECT count(*) FROM $table")
    hash=$(sql "$1" "$db" -c "SELECT to_jsonb(t)::text FROM $table t ORDER BY id" | sha256sum)
    printf '%s\t%s\t%s\n' "$table" "$count" "${hash%% *}"
  done
}
sentinel() {
  sql "$1" "$db" -c "INSERT INTO school.org_school_types (id,code,name,description,is_active,created_at,updated_at)
    VALUES ('00000000-0000-4000-8000-0000000000$2','p02_sentinel_$2','P0.2 drill','$2',true,now(),now())"
}
count_sentinel() {
  sql "$1" "$db" -c "SELECT count(*) FROM school.org_school_types WHERE code='p02_sentinel_$2' AND description='$2'"
}

docker run -d --name "$src" -p 127.0.0.1:15416:5432 "${init[@]}" \
  -v "$v16:/var/lib/postgresql/data" "$pg16" -c max_connections=150
ready "$src"
test "$(sql "$src" postgres -c "SELECT current_setting('server_version_num')::int / 10000")" = 16
php tools/bin/db provision > "$LOG_DIR/pg16-provision.log"
while read -r svc schema; do
  php tools/bin/db migrate "$svc" > "$LOG_DIR/pg16-migrate-$svc.log"
done < "$LOG_DIR/owners.tsv"
sentinel "$src" 42
sql "$src" "$db" -c "SELECT extname,extversion FROM pg_extension ORDER BY 1" > "$LOG_DIR/pg16-extensions.txt"
catalog_verify pg16
php tools/bin/db matrix --out="$LOG_DIR/pg16-matrix.json"
acl "$src" > "$LOG_DIR/acl-pg16.txt"
checksums "$src" > "$LOG_DIR/data-pg16.txt"
```

Снимок содержит `pg_database.datacl`, `pg_namespace.nspacl` и `pg_class.relacl` по всем пользовательским схемам, включая 12 owner-схем, `integration` и `public`. Сортировка элементов ACL сохраняет имена получателей, грантодателей и grant option. Пустой ACL отличается от NULL. Для сравнения данных операционные подключения должны использовать одинаковые настройки вывода, а writers должны оставаться остановленными.

### B. Логический перенос в новый том с архивированием WAL

```bash
docker exec "$src" pg_dumpall --roles-only -U "$admin" > "$DUMP_DIR/roles.sql"
docker exec "$src" pg_dump -Fc -U "$admin" -d "$db" > "$DUMP_DIR/edufy.dump"
(cd "$DUMP_DIR" && sha256sum roles.sql edufy.dump > SHA256SUMS && sha256sum -c SHA256SUMS)
docker stop "$src"
# Старый том теперь отключён от работающего сервера. В фазе D его читаем только через :ro.
docker run --rm -v "$wal:/wal_archive" -v "$backup:/pg19_backup" "$pg19" sh -eu -c '
  chown -R postgres:postgres /wal_archive /pg19_backup && chmod 0700 /wal_archive /pg19_backup'
archive='if test -f /wal_archive/%f; then cmp -s %p /wal_archive/%f; else cp %p /wal_archive/%f.tmp && sync -f /wal_archive/%f.tmp && mv /wal_archive/%f.tmp /wal_archive/%f && sync -f /wal_archive; fi'
start_primary() {
  docker run -d --name "$dst" -p 127.0.0.1:15419:5432 "${init[@]}" \
    -v "$v19:/var/lib/postgresql" -v "$wal:/wal_archive" -v "$backup:/pg19_backup" "$pg19" \
    -c max_connections=150 -c wal_level=replica -c max_wal_senders=4 \
    -c archive_mode=on -c "archive_command=$archive"
  ready "$dst"
}
start_primary
docker inspect --format '{{.Config.Image}} {{.Image}}' "$dst" | tee "$LOG_DIR/pg19-image.txt"
docker image inspect --format '{{.Id}} {{json .RepoDigests}}' "$pg19" | tee -a "$LOG_DIR/pg19-image.txt"
test "$(docker inspect --format '{{.Image}}' "$dst")" = "$(docker image inspect --format '{{.Id}}' "$pg19")"
test "$(sql "$dst" postgres -c 'SHOW server_version_num')" -ge 190000
sql "$dst" postgres -c 'SHOW data_directory' | tee "$LOG_DIR/data-directory.txt" | grep -Eq '^/var/lib/postgresql/19/'
test "$(sql "$dst" postgres -c 'SHOW archive_mode')" = on

# Bootstrap-роль с тем же именем уже создана initdb. Сохраняем её ALTER ROLE и все GRANT.
awk -v role="$admin" '
  $0 == "CREATE ROLE " role ";" || $0 == "CREATE ROLE \"" role "\";" { skipped++; next }
  { print }
  END { if (skipped != 1) exit 1 }
' "$DUMP_DIR/roles.sql" > "$DUMP_DIR/restore-roles.sql"
sql "$dst" postgres < "$DUMP_DIR/restore-roles.sql"
docker exec -i "$dst" pg_restore --create -d postgres --exit-on-error -U "$admin" < "$DUMP_DIR/edufy.dump"
sql "$dst" "$db" -c "REINDEX DATABASE \"$db\";"
sql "$dst" "$db" -c 'ANALYZE;'
```

### C. Проверка восстановленной БД до открытия записи

```bash
export EDUFY_DB_PORT=15419
test "$(count_sentinel "$dst" 42)" = 1
# В каталоге Edufy обязателен btree_gist. Поддержку обоих расширений и персистентность
# проверяем в служебной БД этого же учебного инстанса.
sql "$dst" postgres -c 'CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public'
sql "$dst" postgres -c 'CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public'
sql "$dst" postgres -c 'CREATE TABLE public.p02_restart_probe(id int)'
sql "$dst" postgres -c 'INSERT INTO public.p02_restart_probe VALUES (42)'
docker stop "$dst"
docker rm "$dst"
start_primary
test "$(sql "$dst" postgres -c 'SELECT id FROM public.p02_restart_probe')" = 42
test "$(sql "$dst" postgres -c "SELECT count(*) FROM pg_extension WHERE extnamespace='public'::regnamespace AND extname IN ('btree_gist','vector')")" = 2
test "$(sql "$dst" "$db" -c "SELECT count(*) FROM pg_extension WHERE extname='btree_gist' AND extnamespace='public'::regnamespace")" = 1
sql "$dst" postgres -c "SELECT extname,extversion FROM pg_extension WHERE extname IN ('btree_gist','vector') ORDER BY 1" > "$LOG_DIR/probe-extensions.txt"
sql "$dst" "$db" -c "SELECT extname,extversion FROM pg_extension WHERE extname IN ('btree_gist','vector') ORDER BY 1" | tee "$LOG_DIR/restored-extensions.txt"
test "$(sql "$dst" "$db" -c "SELECT current_setting('server_version_num')::int >= 190000")" = t
sql "$dst" "$db" -c 'SHOW data_directory' | grep -Eq '^/var/lib/postgresql/19/'
test "$(count_sentinel "$dst" 42)" = 1

acl "$dst" > "$LOG_DIR/acl-pg19-before-grants.txt"
diff -u "$LOG_DIR/acl-pg16.txt" "$LOG_DIR/acl-pg19-before-grants.txt"
catalog_verify restored-pg19
php tools/bin/db grants all > "$LOG_DIR/restored-pg19-grants.log"
acl "$dst" > "$LOG_DIR/acl-pg19-after-grants.txt"
diff -u "$LOG_DIR/acl-pg16.txt" "$LOG_DIR/acl-pg19-after-grants.txt"
php tools/bin/db matrix --out="$LOG_DIR/restored-pg19-matrix.json"
checksums "$dst" > "$LOG_DIR/data-pg19.txt"
diff -u "$LOG_DIR/data-pg16.txt" "$LOG_DIR/data-pg19.txt"
# Только учебный инстанс. Проверяем, что сравнение замечает MAINTAIN у runtime-роли.
sql "$dst" "$db" -c 'GRANT MAINTAIN ON school.org_school_types TO school_runtime'
acl "$dst" > "$LOG_DIR/acl-unexpected-runtime-maintain.txt"
sql "$dst" "$db" -c 'REVOKE MAINTAIN ON school.org_school_types FROM school_runtime'
if cmp -s "$LOG_DIR/acl-pg16.txt" "$LOG_DIR/acl-unexpected-runtime-maintain.txt"; then
  echo 'ACL check missed MAINTAIN granted to school_runtime' >&2
  exit 1
fi
acl "$dst" > "$LOG_DIR/acl-after-negative-control.txt"
diff -u "$LOG_DIR/acl-pg16.txt" "$LOG_DIR/acl-after-negative-control.txt"
```

### D. Подтверждённая запись на PG19, потеря primary и forward recovery

```bash
docker exec -u postgres "$dst" pg_basebackup -U "$admin" -D /pg19_backup/base -Fp -X stream -c fast
docker exec -u postgres "$dst" pg_verifybackup /pg19_backup/base

# Отдельный psql -c возвращается после COMMIT. Эта запись новее basebackup.
sentinel "$dst" 99
test "$(count_sentinel "$dst" 99)" = 1
WAL_FILE=$(sql "$dst" "$db" -c 'SELECT pg_walfile_name(pg_switch_wal());')
[[ "$WAL_FILE" =~ ^[0-9A-F]{24}$ ]]
sql "$dst" "$db" -c 'CHECKPOINT;'
for i in {1..60}; do
  if docker exec "$dst" test -s "/wal_archive/$WAL_FILE"; then break; fi
  sleep 1
done
docker exec "$dst" test -s "/wal_archive/$WAL_FILE"
printf '%s\n' "$WAL_FILE" > "$LOG_DIR/confirmed-wal.txt"

# Только учебный primary этого прогона. Отдельные тома WAL и бэкапа сохраняются.
docker rm -f "$dst"
docker volume rm "$v19"
vrec=$(docker volume create)
docker run --rm -v "$vrec:/var/lib/postgresql" -v "$backup:/pg19_backup:ro" "$pg19" sh -eu -c '
  mkdir -p "$PGDATA"
  cp -a /pg19_backup/base/. "$PGDATA/"
  echo "restore_command = '\''cp /wal_archive/%f %p'\''" >> "$PGDATA/postgresql.auto.conf"
  touch "$PGDATA/recovery.signal"
  chown -R postgres:postgres "$PGDATA"
  chmod 0700 "$PGDATA"'
docker run -d --name "$rec" -p 127.0.0.1:15419:5432 \
  -v "$vrec:/var/lib/postgresql" -v "$wal:/wal_archive:ro" "$pg19" -c max_connections=150
for i in {1..60}; do
  if [[ "$(sql "$rec" "$db" -c 'SELECT NOT pg_is_in_recovery()' 2>/dev/null)" == t ]]; then break; fi
  sleep 1
done
test "$(sql "$rec" "$db" -c 'SELECT NOT pg_is_in_recovery()')" = t
test "$(sql "$rec" "$db" -c 'SHOW server_version_num')" -ge 190000
test "$(count_sentinel "$rec" 42)" = 1
test "$(count_sentinel "$rec" 99)" = 1
catalog_verify recovered-pg19
php tools/bin/db matrix --out="$LOG_DIR/recovered-pg19-matrix.json"

# PostgreSQL пишет служебные файлы даже при читающих запросах. Запускаем копию
# остановленного PG16 для сравнения, сохраняя исходный том read-only.
clone=$(docker volume create)
docker run --rm -v "$v16:/source:ro" -v "$clone:/target" "$pg16" sh -eu -c 'cp -a /source/. /target/'
old=p02-${run_id}-frozen
docker run -d --name "$old" --network none -v "$clone:/var/lib/postgresql/data" "$pg16"
ready "$old"
test "$(count_sentinel "$old" 42)" = 1
test "$(count_sentinel "$old" 99)" = 0
printf '%s\n' 'Recovered PG19: 42=1 99=1; frozen PG16: 42=1 99=0' | tee "$LOG_DIR/sentinels.txt"

docker rm -fv "$rec" "$old" "$src"
docker volume rm "$vrec" "$clone" "$v16" "$wal" "$backup"
rm -r -- "$DUMP_DIR"
```

Критерий приёмки прогона — оба нулевых diff ACL, нулевой diff данных, успешная повторная верификация PG19 после потери тома и подтверждение транзакции `99` только на восстановленном PG19. При остановке блока по ошибке сохраните логи и учебные тома для разбора.
