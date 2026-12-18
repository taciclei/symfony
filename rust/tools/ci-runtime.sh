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

prefer_runner_index=false
if [[ ${1-} == --prefer-runner-index ]]; then
    prefer_runner_index=true
    shift
fi
if (( $# )); then
    echo "Unexpected argument $1" >&2
    exit 1
fi

packages=()
command -v redis-server >/dev/null || packages+=(redis-server)
command -v memcached >/dev/null || packages+=(memcached)
case "$SUITE" in
    http-foundation) ;;
    standard|authoritative)
        if ! matching_fpm; then
            sudo add-apt-repository --yes --no-update ppa:ondrej/php
            prefer_runner_index=false
            packages+=(php8.5-fpm)
        fi
        ;;
    *) echo "Unknown integration suite $SUITE" >&2; exit 1 ;;
esac
if (( ${#packages[@]} )); then
    # Resolve and download every dependency before making any system changes.
    # An outdated index can still list packages that the mirror has removed.
    if [[ "$prefer_runner_index" == true ]] && sudo apt-get install -y --download-only "${packages[@]}"; then
        echo "Using the runner's APT index for ${packages[*]}"
    else
        sudo apt-get update
    fi
    sudo apt-get install -y "${packages[@]}"
fi
