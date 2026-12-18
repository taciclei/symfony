#!/usr/bin/env bash
# Ubuntu runners only. The quality and release jobs use the same PHP ABI.
set -euo pipefail

(
    sudo apt-get update
    sudo apt-get install -y --no-install-recommends libclang-dev
) &
packages=$!
rustup toolchain install 1.98.0 --profile minimal "$@"
rustup default 1.98.0
wait "$packages"

# ext-php-rs generates bindings from the installed headers during compilation.
# Include their contents even if a distribution keeps the same PHP version.
headers=$(php-config --include-dir)
{
    rustc -vV
    /usr/bin/cc --version
    dpkg-query -W 'libclang*-dev'
    php-config --version
    php-config --includes
    find "$headers" -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum
} | sha256sum | awk '{ print "fingerprint=" $1 }' >> "$GITHUB_OUTPUT"
