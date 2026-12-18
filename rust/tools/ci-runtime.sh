#!/usr/bin/env bash
# setup-php can already provide the matching FPM and its shared modules.
set -euo pipefail

matching_fpm() {
    local cli version modules required
    command -v php-fpm8.5 >/dev/null || return 1
    cli=$(php -r 'echo PHP_VERSION;') || return 1
    version=$(php-fpm8.5 -v) || return 1
    [[ "$cli" == 8.5.* && "$version" == "PHP $cli (fpm-fcgi)"* ]] || return 1
    modules=$(php-fpm8.5 -m) || return 1
    for required in 'Zend OPcache' session pdo_sqlite memcached mongodb; do
        grep -Fxq "$required" <<<"$modules" || return 1
    done
    echo "Using PHP-FPM $cli from setup-php"
}

packages=()
command -v redis-server >/dev/null || packages+=(redis-server)
command -v memcached >/dev/null || packages+=(memcached)
case "$SUITE" in
    http-foundation) ;;
    standard|authoritative)
        if ! matching_fpm; then
            sudo add-apt-repository --yes --no-update ppa:ondrej/php
            packages+=(php8.5-fpm)
        fi
        ;;
    *) echo "Unknown integration suite $SUITE" >&2; exit 1 ;;
esac
if (( ${#packages[@]} )); then
    sudo apt-get update
    sudo apt-get install -y "${packages[@]}"
fi
