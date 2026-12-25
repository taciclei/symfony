# Packages

[build-package.py](tools/build-package.py) builds one archive for the extension and one for the [application server](server/README.md), with `SHA256SUMS`:

```sh
CC=/usr/bin/cc python3 rust/tools/build-package.py --php php8.5 --php-config php-config8.5 --output build/packages
```

Each archive contains the binary, the Symfony license and the licenses of the Rust libraries in that binary. Before it finishes, the script unpacks both archives, loads the extension in PHP and starts the server. It stops if a binary needs a library outside the system or contains the path of your home directory. Two builds in different target directories on the same computer gave identical archives.

## Install

The extension works only with the PHP version, architecture and thread mode in its name:

```sh
sha256sum --check SHA256SUMS
unzip php_symfony_rust-0.1.0_php8.5-x86_64-linux-glibc-nts.zip -d symfony-rust
sudo install -m 0644 symfony-rust/symfony_rust.so "$(php-config --extension-dir)"
```

Add `extension=symfony_rust` to an INI file that the CLI and PHP-FPM both read, then restart PHP-FPM. `php -m` must list `symfony_rust`. To go back, remove that line and restart PHP-FPM: Symfony then uses its PHP code. The application must use the Symfony packages of this repository, because the extension does nothing with the official ones.

FrankenPHP needs the `zts` archive. Its configuration loads the extension [from an INI file](threads/README.md#try-it).

A Linux binary needs the same glibc version as the build computer, or a newer one. Build on the oldest system that you support. The workflow builds on Ubuntu 22.04 (glibc 2.35) and loads its archives on Debian 12 too.

## Status

The macOS arm64 archives ran [Symfony Demo](DEVELOPMENT_PLAN.md#symfony-demo-check) with the same 60 responses as PHP. The [workflow](../.github/workflows/rust-package.yml) builds the Linux archives for x86_64 and arm64, with and without threads (`zts` and `nts`), and runs the project tests with them. Nothing is published: there is no release.

The extension archive has the name and content that [PIE](https://github.com/php/pie) expects for `pre-packaged-binary`. PIE 1.6.4 installed the macOS archive in a private directory, and PHP loaded the extension. That test used a local copy of the GitHub interface, because PIE needs a release and a repository with its own `composer.json` of type `php-ext`, which this one cannot have:

```json
{
    "name": "vendor/symfony-rust",
    "type": "php-ext",
    "license": "MIT",
    "require": {"php": "~8.5.0"},
    "php-ext": {
        "extension-name": "symfony_rust",
        "support-zts": true,
        "download-url-method": ["pre-packaged-binary"]
    }
}
```
