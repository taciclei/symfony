#!/usr/bin/env bash
# Ubuntu runners only. The quality and release jobs use the same PHP ABI.
set -euo pipefail

# Ubuntu 22.04 has no package for version 18.
clang=18
[[ $(. /etc/os-release && echo "$VERSION_ID") != 22.04 ]] || clang=15

# bindgen loads the shared library at runtime. Ubuntu runners usually
# have the versioned library even when the development symlink is absent.
runner_libclang() {
    local library
    library=$(ldconfig -p | awk -v name="^libclang-$clang[.]so([.]|\$)" '$1 ~ name && !found { print $NF; found=1 }')
    [[ -n "$library" ]] || return 1
    python3 -c 'import ctypes, sys; ctypes.CDLL(sys.argv[1]).clang_createIndex' "$library" || return 1
    printf '%s\n' "$library"
}

packages=
if ! libclang=$(runner_libclang); then
    (
        sudo apt-get update
        sudo apt-get install -y --no-install-recommends "libclang-$clang-dev"
    ) &
    packages=$!
fi
rustup toolchain install 1.98.0 --profile minimal "$@"
rustup default 1.98.0
if [[ -n "$packages" ]]; then
    wait "$packages"
    libclang=$(runner_libclang)
fi
echo "Using $libclang"
echo "LIBCLANG_PATH=$libclang" >> "$GITHUB_ENV"

# ext-php-rs generates bindings from the installed headers during compilation.
# Include their contents even if a distribution keeps the same PHP version.
headers=$(php-config --include-dir)
{
    rustc -vV
    /usr/bin/cc --version
    sha256sum "$libclang"
    php-config --version
    php-config --includes
    find "$headers" -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum
} | sha256sum | awk '{ print "fingerprint=" $1 }' >> "$GITHUB_OUTPUT"
