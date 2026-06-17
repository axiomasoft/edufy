#!/bin/sh
set -eu

# Готовим директории под загрузки/медиа и выставляем права, когда контейнер стартует под root.
STORAGE_PUBLIC="/var/www/html/storage/app/public"
MEDIA_DIR="/var/www/html/public/media"

mkdir -p "$STORAGE_PUBLIC" "$MEDIA_DIR"

if [ "$(id -u)" -eq 0 ]; then
    chown -R www-data:www-data "$STORAGE_PUBLIC" "$MEDIA_DIR"
    chmod -R ug+rwX "$STORAGE_PUBLIC" "$MEDIA_DIR"
fi
