#!/bin/sh
# Future offline compile helper. DETAIL correction tests definitions only.
set -eu
EVIDENCE=/usr/local/share/edufy-native-authority
BASE=sha256:7004a596b6f59aca4b385ef8b3727964a7275f2482725f292ef47a57ed0c6c82
PHP_ARCHIVE=58910198d19e873048fe87cdfe16bc790025417ede3d1651bfa1c4b533d573f2
REDIS_ARCHIVE=0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5
BUNDLED='bcmath exif gd intl pcntl pdo_mysql pdo_pgsql pgsql sockets zip'

record_source() {
    source_dir=$1
    record_dir=$2
    mkdir -p "$record_dir"
    (cd "$source_dir"; find . -type f -print | LC_ALL=C sort | while IFS= read -r file; do sha256sum "$file"; done) > "$record_dir/source-files.sha256"
    (cd "$source_dir"; find . -type l -print | LC_ALL=C sort | while IFS= read -r file; do printf '%s\t%s\n' "$file" "$(readlink "$file")"; done) > "$record_dir/source-symlinks.tsv"
    (cd "$source_dir"; find . ! -type f ! -type d ! -type l -print) > "$record_dir/source-special-files"
    test ! -s "$record_dir/source-special-files"
}

run_recorded() {
    label=$1
    shift
    printf '%s\n' "$@" > "$RECORD/$label.argv"
    env | LC_ALL=C sort > "$RECORD/$label.environment"
    pwd > "$RECORD/$label.cwd"
    set +e
    "$@" > "$RECORD/$label.stdout-stderr" 2>&1
    command_exit=$?
    set -e
    printf '%s\n' "$command_exit" > "$RECORD/$label.exit"
    cat "$RECORD/$label.stdout-stderr"
    return "$command_exit"
}

retain_module() {
    module=$1
    source_dir=$2
    output=$3
    archive=$4
    archive_prefix=$5
    record_dir=$EVIDENCE/modules/$module
    mkdir -p "$record_dir/generated" "$record_dir/output"
    # Four records must exist for this phpize/configure flow; no silent absence.
    : > "$record_dir/absent-alternatives.tsv"
    for file in config.log config.status config.h Makefile; do
        test -f "$source_dir/$file" && test ! -L "$source_dir/$file"
        cp "$source_dir/$file" "$record_dir/generated/$file"
    done
    # Retain every feature header (including nested generated/config headers).
    (cd "$source_dir"; find . -type f -name '*.h' -print | LC_ALL=C sort) > "$record_dir/feature-header-paths"
    while IFS= read -r file; do
        mkdir -p "$record_dir/generated/headers/$(dirname "$file")"
        cp "$source_dir/$file" "$record_dir/generated/headers/$file"
    done < "$record_dir/feature-header-paths"
    # Optional alternatives are either retained or explicitly marked absent.
    for file in config.nice config.cache; do
        if test -f "$source_dir/$file" && test ! -L "$source_dir/$file"; then
            cp "$source_dir/$file" "$record_dir/generated/$file"
        else
            printf '%s\tabsent in this phpize configure flow\n' "$file" >> "$record_dir/absent-alternatives.tsv"
        fi
    done
    # Keep complete headers; this derived list is a reviewer aid only.
    find "$record_dir/generated/headers" -type f -exec grep -H -E '^#[[:space:]]*(define|undef)' {} + > "$record_dir/features.txt" || test "$?" = 1
    test -f "$output" && test ! -L "$output"
    cp "$output" "$record_dir/output/$module.so"
    printf '%s\n' "$module" > "$record_dir/module-name"
    printf '%s\n' "$archive" > "$record_dir/source-archive.sha256"
    printf '%s\n' "$archive_prefix" > "$record_dir/source-archive-prefix"
    printf '%s\n' "$BASE" > "$record_dir/toolchain-base-digest"
    printf '%s\n' "$output" > "$record_dir/installed-output-path"
    sha256sum "$output" > "$record_dir/installed-output.sha256"
    # Hash every retained command/environment/source/config/header/output record.
    (cd "$record_dir"; find . -type f ! -name records.sha256 -print | LC_ALL=C sort | while IFS= read -r file; do sha256sum "$file"; done) > "$record_dir/records.sha256"
    (cd "$record_dir"; sha256sum -c records.sha256)
}

build_all() {
    mkdir -p "$EVIDENCE/modules" "$EVIDENCE/toolchain"
    cp /inputs/sha256sums "$EVIDENCE/input-sha256sums"
    env | LC_ALL=C sort > "$EVIDENCE/toolchain/environment"
    cc --version > "$EVIDENCE/toolchain/compiler-version"
    ld --version > "$EVIDENCE/toolchain/linker-version"
    php-config --configure-options > "$EVIDENCE/toolchain/php-configure-options"
    php-config --includes > "$EVIDENCE/toolchain/php-includes"
    # Full inherited PHP generated headers/features are tied to the pinned base.
    cp -R /usr/local/include/php "$EVIDENCE/toolchain/php-headers"
    cmp /inputs/php-8.5.8.tar.xz /usr/src/php.tar.xz
    docker-php-source extract
    for module in $BUNDLED; do
        RECORD=$EVIDENCE/modules/$module
        source_dir=/usr/src/php/ext/$module
        record_source "$source_dir" "$RECORD"
        cd "$source_dir"
        # Direct argv capture follows the pinned helper phpize/configure flow.
        # No docker-php-ext-install internal make clean can erase records.
        run_recorded phpize phpize
        case "$module" in
            gd) run_recorded configure ./configure --enable-option-checking=fatal --with-freetype --with-jpeg --with-webp --with-avif --with-xpm ;;
            pdo_mysql) run_recorded configure ./configure --enable-option-checking=fatal --with-pdo-mysql=mysqlnd ;;
            pdo_pgsql) run_recorded configure ./configure --enable-option-checking=fatal --with-pdo-pgsql=/usr ;;
            pgsql) run_recorded configure ./configure --enable-option-checking=fatal --with-pgsql=/usr ;;
            *) run_recorded configure ./configure --enable-option-checking=fatal ;;
        esac
        run_recorded make make -j1 V=1
        run_recorded install make install V=1
        run_recorded enable docker-php-ext-enable "$module"
        extension_dir=$(php-config --extension-dir)
        retain_module "$module" "$source_dir" "$extension_dir/$module.so" "$PHP_ARCHIVE" "php-8.5.8/ext/$module/"
    done
    mkdir -p /usr/src/redis
    tar -xzf /inputs/redis-6.3.0.tgz -C /usr/src/redis --strip-components=1
    RECORD=$EVIDENCE/modules/redis
    record_source /usr/src/redis "$RECORD"
    cd /usr/src/redis
    run_recorded phpize phpize
    run_recorded configure ./configure --enable-redis --enable-redis-session --enable-redis-json --disable-redis-igbinary --disable-redis-msgpack --enable-redis-lzf --with-liblzf=/usr --enable-redis-zstd --with-libzstd=/usr --enable-redis-lz4 --with-liblz4=/usr
    run_recorded make make -j1 V=1
    run_recorded install make install V=1
    run_recorded enable docker-php-ext-enable redis
    extension_dir=$(php-config --extension-dir)
    retain_module redis /usr/src/redis "$extension_dir/redis.so" "$REDIS_ARCHIVE" 'redis-6.3.0/'
    install -m 755 /inputs/composer.phar /usr/bin/composer
    dpkg-query -W -f='${Package}\t${Version}\t${Architecture}\n' > "$EVIDENCE/dpkg-packages"
    cd "$EVIDENCE"
    # Top-level closure hashes all records, helper, inherited headers and package
    # evidence, excluding only the manifest itself.
    find . -type f ! -path ./build-evidence.sha256 -print | LC_ALL=C sort | while IFS= read -r file; do sha256sum "$file"; done > build-evidence.sha256
    sha256sum -c build-evidence.sha256
    # Only now can configuration/source trees be deleted.
    docker-php-source delete
    rm -rf /usr/src/redis /inputs
}

case "${1:-}" in
    run) build_all ;;
    --definitions-only) : ;;
    *) printf '%s\n' 'expected run or --definitions-only' >&2; exit 2 ;;
esac
