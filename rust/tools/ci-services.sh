#!/usr/bin/env bash
# All artefacts stay within one workflow run on Ubuntu 24.04 x86-64.
set -euo pipefail

root="$RUNNER_TEMP/symfony-services"
archive="$root.tar"

check_tools() {
    "$root/bin/redis-server" --version
    "$root/bin/redis-cli" --version
    "$root/bin/memcached" -V
}

case "$1" in
    pack)
        mkdir -p "$root/bin" "$RUNNER_TEMP/server-packages"
        cd "$RUNNER_TEMP/server-packages"
        sudo apt-get update
        # The runner has the other shared libraries. APT verifies these
        # downloads against its freshly signed Ubuntu package lists.
        # The packaging runner has no PHP setup step to supply libevent.
        apt-get download redis-server redis-tools memcached libjemalloc2 liblzf1 libevent-2.1-7t64
        for package in *.deb; do
            dpkg-deb --extract "$package" "$root"
        done

        for name in redis-server redis-cli memcached; do
            # Only these processes should see the extra shared libraries.
            cat > "$root/bin/$name" <<'SH'
#!/bin/sh
root=${0%/*}/..
export LD_LIBRARY_PATH="$root/usr/lib/x86_64-linux-gnu:$root/lib/x86_64-linux-gnu"
exec "$root/usr/bin/${0##*/}" "$@"
SH
            chmod +x "$root/bin/$name"
        done
        check_tools
        tar -cf "$archive" -C "$root" .
        hash=$(sha256sum "$archive")
        echo "sha256=${hash%% *}" >> "$GITHUB_OUTPUT"
        echo "attempt=$GITHUB_RUN_ATTEMPT" >> "$GITHUB_OUTPUT"
        ;;
    use)
        [[ "$SHA256" =~ ^[0-9a-f]{64}$ ]]
        hash=$(sha256sum "$archive")
        [[ "${hash%% *}" == "$SHA256" ]] || { echo "Invalid service archive digest" >&2; exit 1; }
        mkdir "$root"
        tar -xf "$archive" -C "$root" --no-same-owner
        check_tools
        echo "$root/bin" >> "$GITHUB_PATH"
        ;;
    *) exit 1 ;;
esac
