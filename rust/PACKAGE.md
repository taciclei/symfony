# Packages

[build-package.py](tools/build-package.py) builds one archive for the extension and one for the [application server](server/README.md), with `SHA256SUMS`:

```sh
CC=/usr/bin/cc python3 rust/tools/build-package.py --php php8.5 --php-config php-config8.5 --output build/packages
```

Each archive contains the binary, the Symfony license and the licenses of the Rust libraries in that binary. Before it finishes, the script unpacks both archives, loads the extension in PHP and starts the server. It stops if a binary needs a library outside the system or contains the path of your home directory. `--profile-guided` compiles the extension twice. The first build counts what runs during short [benchmarks](benchmarks/), about one second in total, and the second one uses these counts to arrange the code. It needs `rustup component add llvm-tools` and `composer install --working-dir=rust/test-runtime`. The packages built by CI use this option.

These are complete requests to a small JSON API that is not part of the benchmarks, in a process that stays in memory (lowest of four runs, each its 5th percentile of 2,000 requests, µs):

| Request | PHP | Extension | With the option |
| --- | ---: | ---: | ---: |
| List of 30 products | 570.0 | 109.2 | 104.4 |
| One product, from the cache | 135.1 | 80.4 | 79.5 |
| New order | 178.0 | 62.8 | 60.8 |
| Invalid order | 209.1 | 154.8 | 152.0 |
| Missing token | 41.6 | 28.8 | 28.5 |

Without this option, two builds in different target directories on the same computer gave identical archives.

## Install

The [releases](https://github.com/taciclei/symfony/releases) contain the archives for Linux. The extension and the Symfony packages of an application must come from the same tag. PHP only checks that the extension is there, not its version: with an older binary, newer PHP code can fail with an `ArgumentCountError` or an undefined function. Upgrade both together, then restart PHP.

### Requirements

- PHP 8.5, not a debug build. The `nts` archive is for PHP-FPM and the CLI, and the `zts` archive for FrankenPHP: `php -i | grep 'Thread Safety'` tells which one.
- Linux on x86_64 or arm64 with glibc 2.35 or newer, such as Debian 12 or Ubuntu 22.04. There is no archive for Alpine, macOS or Windows.
- The CLI, PHP-FPM or FrankenPHP. Apache's PHP module and other servers are not tested.

### Extension

[PIE](https://github.com/taciclei/symfony-rust#install) can install and enable the extension. To do it by hand:

```sh
sha256sum --check --ignore-missing SHA256SUMS
unzip php_symfony_rust-0.2.0_php8.5-x86_64-linux-glibc-nts.zip -d symfony-rust-extension
sudo install -m 0644 symfony-rust-extension/symfony_rust.so "$(php-config --extension-dir)"
```

Add `extension=symfony_rust` to an INI file that the CLI and PHP-FPM both read, then restart PHP-FPM. `php -m` must list `symfony_rust`. FrankenPHP also needs [an INI file](threads/README.md#try-it).

### Symfony packages

The extension does nothing with the official packages. Take those of this repository, which are a development version of Symfony 8.3. Clone the tag next to the application, because the source archives of GitHub lack some packages. Composer reads the version from the branch name, so create that branch:

```sh
git clone --depth 1 --branch rust-v0.2.0 https://github.com/taciclei/symfony symfony-rust
git -C symfony-rust switch -c 8.3
```

Then, in the directory of an application that uses Symfony 8.2:

```sh
i=0
for directory in Component Component/Security Bundle Bridge; do
    i=$((i+1))
    composer config "repositories.symfony-rust-$i" "{\"type\":\"path\",\"url\":\"../symfony-rust/src/Symfony/$directory/*\",\"options\":{\"symlink\":false}}"
done
composer config minimum-stability dev
composer config prefer-stable true
composer config extra.symfony.require '8.3.*'
sed -i.bak 's/"8\.2\.\*"/"8.3.*"/' composer.json
composer update --with-all-dependencies
```

Do not require `symfony/symfony`: FrameworkBundle refuses it in an application. The clone must be there wherever `composer install` runs. The finished `vendor` directory works without it.

This command must print `bool(true)`. Otherwise the application still uses official packages or PHP does not load the extension:

```sh
php -r 'require "vendor/autoload.php"; var_dump((new ReflectionMethod(Symfony\Component\HttpFoundation\Request::class, "getMethod"))->isInternal());'
```

### Server

```sh
unzip symfony-server-0.2.0_x86_64-linux-glibc.zip -d symfony-server
sudo install -m 0755 symfony-server/symfony-server /usr/local/bin/symfony-server
```

The [server](server/README.md) works with and without the extension. Keep it behind a web server.

### PHP-FPM

PHP-FPM starts the application again for each request, which often takes longer than the work that Rust speeds up. Set `opcache.preload` to the `config/preload.php` file of the application first: Symfony writes the list of classes that it loads. Restart PHP-FPM after each deployment.

These are complete requests to a small JSON API without a database, on an Apple Silicon Mac with one PHP-FPM process (medians of 1,500 requests, ms):

| Request | PHP | Extension | PHP, preloaded | Extension, preloaded |
| --- | ---: | ---: | ---: | ---: |
| List of 30 products | 2.71 | 2.27 | 1.74 | 1.36 |
| One product, from the cache | 1.68 | 1.62 | 0.83 | 0.82 |
| New order | 2.11 | 2.06 | 1.12 | 1.13 |
| Invalid order | 2.22 | 2.19 | 1.24 | 1.25 |
| Missing token | 0.90 | 0.87 | 0.35 | 0.35 |

With preloading, only the list gains from the extension. A process that keeps the application in memory, as with FrankenPHP or [the server](server/README.md), gains on all of them.

### Go back

Remove the `extension` line and restart PHP: Symfony then uses its PHP code. Restore the previous `composer.json` and `composer.lock` to return to the official packages. Packages made by [export-native.py](README.md#native-composer-package) require the extension, so replace them before you remove it.

### Failures

The project is experimental. An error inside a function of the extension becomes a PHP `Error`. An error in one of its callbacks, or a memory error, stops the PHP process. PHP-FPM and the server replace a process that stops. FrankenPHP runs all its threads in one process, so let a supervisor restart it.

## Status

The macOS arm64 archives ran [Symfony Demo](DEVELOPMENT_PLAN.md#symfony-demo-check) with the same 60 responses as PHP. The [workflow](../.github/workflows/rust-package.yml) builds the Linux archives for x86_64 and arm64, with and without threads (`zts` and `nts`), and runs the project tests with them. For thread-safe PHP, it also sends 20,000 concurrent requests to FrankenPHP with the packaged extension and compares the responses with PHP.

The extension archive has the name and content that [PIE](https://github.com/php/pie) expects for `pre-packaged-binary`. PIE needs a repository with its own `composer.json` of type `php-ext`, which this one cannot have, so [taciclei/symfony-rust](https://github.com/taciclei/symfony-rust) describes the extension and publishes the same archives. Its [test](https://github.com/taciclei/symfony-rust/actions/workflows/install.yml) installs, loads and removes the extension with PIE 1.6.4 on Ubuntu 22.04, for x86_64 and arm64, with and without threads.
