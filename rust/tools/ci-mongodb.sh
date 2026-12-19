#!/usr/bin/env bash
# The integration runners use Ubuntu 24.04 amd64. Pin the server package
# against SHA256 in MongoDB's signed noble/mongodb-org/8.0 package index.
set -euo pipefail

version=8.0.40
sha256=8a4520b77d85150f7cd9ef6142ff953a33720300c6104735760994813a16a057
repository=https://repo.mongodb.org/apt/ubuntu/dists/noble/mongodb-org/8.0/multiverse/binary-amd64
directory=$(mktemp -d "$RUNNER_TEMP/mongodb.XXXXXXXX")
package="$directory/server.deb"
server="$directory/usr/bin/mongod"

echo "Fetching MongoDB $version for the private test runner"
curl --fail --silent --show-error --proto '=https' --connect-timeout 10 --max-time 45 \
    --retry 2 --retry-max-time 60 --output "$package" "$repository/mongodb-org-server_${version}_amd64.deb"
actual=$(sha256sum "$package")
[[ "${actual%% *}" == "$sha256" ]] || { echo "Invalid MongoDB server package digest" >&2; exit 1; }

# Extract without root, maintainer scripts or a system-wide service.
dpkg-deb --extract "$package" "$directory"
rm -f -- "$package"
"$server" --version
echo "MONGODB_SERVER=$server" >> "$GITHUB_ENV"
