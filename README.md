<p align="center"><a href="https://symfony.com" target="_blank">
    <img src="https://symfony.com/logos/symfony_dynamic_01.svg" alt="Symfony Logo">
</a></p>

[Symfony][1] is a **PHP framework** for web and console applications and a set
of reusable **PHP components**. Symfony is used by thousands of web
applications and most of the [popular PHP projects][2].

Rust extension
--------------

This fork adds an optional PHP extension, written mostly in Rust, that runs parts of Symfony faster. Applications keep the same PHP API. Without the extension, Symfony runs its PHP code. The project is experimental and is not part of the official Symfony releases.

It targets JSON APIs and other server work. Twig and Doctrine stay in PHP.

### Whole requests

A small JSON API with FrameworkBundle, SecurityBundle, Serializer and Validator, in a process that stays in memory. Times are in µs, and the responses are identical.

| Request | Original Symfony | This fork, no extension | This fork, with the extension | Time saved |
| --- | ---: | ---: | ---: | ---: |
| List of 30 products | 595.9 | 601.5 | **65.7** | 89% |
| New order | 186.9 | 188.5 | **63.0** | 66% |
| One product, from the cache | 143.2 | 145.2 | **80.0** | 44% |
| Invalid order (422) | 221.5 | 224.1 | **130.5** | 41% |
| Missing token (401) | 44.1 | 45.1 | **28.6** | 35% |
| Unknown product (404) | 109.5 | 112.5 | **80.8** | 26% |

The same API over HTTP, in requests per second with four PHP processes behind Caddy. All setups use an authoritative class map and `opcache.validate_timestamps=0`, as in production:

| Setup | List of 30 | One product | New order |
| --- | ---: | ---: | ---: |
| PHP-FPM, original Symfony | 1,913 | 3,398 | 2,833 |
| PHP-FPM, this fork, no extension | 1,904 | 3,476 | 2,833 |
| PHP-FPM, this fork, with the extension | 2,424 | 3,577 | 2,761 |
| [Application server](rust/server/README.md), original Symfony | 5,377 | 13,789 | 11,864 |
| Application server, this fork, with the extension | **16,562** | **17,262** | **18,638** |

**The extension needs a process that keeps the application in memory**, such as the application server of this repository or FrankenPHP in worker mode. PHP-FPM starts the application again for each request: in this table the list gains 27%, one product 5%, and a new order is 3% slower than with the original Symfony. The extension has since stopped slowing down the start of the kernel. A later run, on a busier computer, gave 23% more requests per second for the list, 2% for one product and 1% for a new order. The differences of a few percent are close to the variation between rounds.

### Two real applications

Requests of two applications that we did not write or change, in a process that stays in memory. The figures are millions of processor instructions, which vary less than times on a busy computer. The responses are identical.

The [API Platform demo](https://github.com/api-platform/demo):

| Request | Original Symfony | This fork, no extension | This fork, with the extension | Instructions saved |
| --- | ---: | ---: | ---: | ---: |
| 30 books, JSON-LD | 42.9 | 42.5 | **38.4** | 10% |
| 30 books, JSON | 59.5 | 59.0 | **53.4** | 10% |
| 30 reviews | 50.8 | 50.3 | **44.0** | 13% |
| Search | 50.4 | 50.1 | **45.8** | 9% |
| One book | 3.55 | 3.55 | **2.74** | 23% |
| New review | 16.8 | 16.7 | **15.1** | 10% |
| Invalid review (422) | 6.65 | 6.62 | **5.57** | 16% |
| Unknown book (404) | 2.54 | 2.53 | **1.70** | 33% |

[Symfony Demo](https://github.com/symfony/demo), whose pages are HTML:

| Request | Original Symfony | This fork, no extension | This fork, with the extension | Instructions saved |
| --- | ---: | ---: | ---: | ---: |
| Home | 4.96 | 4.96 | **4.32** | 13% |
| List of posts | 17.2 | 17.2 | **15.8** | 8% |
| One post | 16.1 | 16.1 | **15.4** | 5% |
| Search | 7.81 | 7.80 | **7.10** | 9% |
| Admin, form | 16.7 | 16.7 | **16.0** | 5% |
| New comment | 15.2 | 15.1 | **15.0** | 1% |
| Unknown page (404) | 5.29 | 5.28 | **4.68** | 12% |

These applications gain less than the small API above, because Doctrine, Twig, API Platform and the code of the application stay in PHP.

### Components

Single calls, in µs. A dash means that this suite does not measure the fork without the extension.

| Component | Call | Original Symfony | Fork, no extension | Fork, with the extension | Time saved |
| --- | --- | ---: | ---: | ---: | ---: |
| Serializer | Serialize a list of 20 objects to JSON | 228 | 230 | 22.4 | 90% |
| Serializer | Create an object from JSON | 24.3 | 24.8 | 4.07 | 83% |
| Serializer | Create 20 objects of two types from an array | 289 | 285 | 29.9 | 90% |
| Serializer | Turn 20 objects with `#[SerializedPath]` into arrays | 163 | 159 | 5.85 | 96% |
| Validator | Validate 20 nested objects | 197 | 193 | 6.26 | 97% |
| Validator | Validate an object with errors | 15.1 | 15.3 | 4.04 | 73% |
| Validator | Validate a basket of 50 lines and its callback | 275 | 262 | 12.7 | 95% |
| Validator | Validate an array with `Collection` | 21.5 | 19.8 | 1.25 | 94% |
| ObjectMapper | Map 100 objects | 1,226 | 1,101 | 165 | 86% |
| PropertyAccess | Read a nested property | 1.00 | 0.95 | 0.16 | 84% |
| Yaml | Parse a file of 20 services | 574 | 571 | 22.7 | 96% |
| JsonPath | Filter 100 items | 434 | 433 | 82.2 | 81% |
| JsonStreamer | Read a list of 1,000 objects | 11,631 | 12,208 | 5,271 | 55% |
| JsonStreamer | Write a list of 1,000 objects | 411 | 413 | 130 | 68% |
| Uid | Convert a UUID to base 58 | 1.72 | 1.68 | 0.15 | 91% |
| Mime | Write mail headers with accents | 34.2 | 34.2 | 14.2 | 58% |
| ErrorHandler | Prepare an exception for the log | 1.98 | 2.00 | 0.74 | 62% |
| HttpFoundation | First request behind two private proxies | 8.49 | 8.20 | 2.73 | 68% |
| EventDispatcher | Dispatch to one listener | 0.14 | 0.19 | 0.12 | 17% |
| DependencyInjection | Get a shared service | 0.06 | 0.06 | 0.04 | 22% |
| HttpKernel | Resolve a boolean controller argument | 0.23 | – | 0.12 | 49% |
| Routing | Match a route in a deep tree | 3.36 | – | 0.30 | 91% |
| Config | Validate a mixed configuration tree | 2.94 | – | 0.55 | 81% |

These calls were chosen as common uses. All 2,696 measured cases, including the slower ones:

| Component | Faster cases | Slower cases | Median time saved |
| --- | ---: | ---: | ---: |
| [EventDispatcher](rust/PERFORMANCE.md#event-dispatcher) | 27 of 29 | 2 | 28% |
| [HttpFoundation](rust/PERFORMANCE.md#http-foundation) | 784 of 787 | 3 | 35% |
| [Routing](rust/PERFORMANCE.md#routing) | 1101 of 1102 | 1 | 43% |
| [HttpKernel](rust/PERFORMANCE.md#kernel-events) | 119 of 121 | 2 | 29% |
| [Config](rust/PERFORMANCE.md#config-resources) | 80 of 81 | 1 | 51% |
| [DependencyInjection](rust/PERFORMANCE.md#compile-finalization) | 495 of 497 | 2 | 39% |
| [Serializer](rust/PERFORMANCE.md#serializer-calls) | 20 of 20 | 0 | 86% |
| [Validator](rust/PERFORMANCE.md#validator-calls) | 10 of 11 | 1 | 94% |
| [PropertyAccess](rust/PERFORMANCE.md#property-calls) | 3 of 4 | 1 | 69% |
| [Yaml](rust/PERFORMANCE.md#yaml-calls) | 3 of 4 | 1 | 48% |
| [JsonPath](rust/PERFORMANCE.md#json-path-calls) | 8 of 8 | 0 | 69% |
| [JsonStreamer](rust/PERFORMANCE.md#json-streamer-calls) | 9 of 9 | 0 | 51% |
| [Mime](rust/PERFORMANCE.md#mime-calls) | 5 of 5 | 0 | 39% |
| [ErrorHandler](rust/PERFORMANCE.md#error-calls) | 3 of 3 | 0 | 38% |
| [ObjectMapper](rust/PERFORMANCE.md#object-mapper-calls) | 7 of 7 | 0 | 86% |
| [Uid](rust/PERFORMANCE.md#uid-calls) | 8 of 8 | 0 | 80% |

The slowest results are a YAML text that the original parser must read (4% more time), a controller without arguments (4%, or 4 ns), an empty list of headers (3%, or 3 ns) and writing the metadata of configuration resources (3%). Starting a kernel takes 1% more time with PHP-FPM and 7% more on the command line.

### Latest changes

| Case | Original Symfony | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| Order with 50 lines and a validation callback | 330 | 327 | **15.5** |
| Array validated with `Collection` | 34.0 | 33.7 | **2.0** |
| 20 objects with `#[SerializedPath]`, to JSON | 636 | 412 | **31** |
| 20 objects of several types, from JSON | 739 | 761 | **83** |
| 20 products written by JsonStreamer | 17.6 | 17.6 | **6.2** |
| URL with a fixed host | 0.75 | 0.78 | **0.20** |
| URL with an explicit `_query` | 1.38 | 1.55 | **0.38** |

Times are in µs, in a process that has already made the same call. These changes are in this branch and not in release 0.2.0.

### Try it

[Packages](rust/PACKAGE.md#install) explains how to install the Linux binaries for PHP 8.5, and [taciclei/symfony-rust](https://github.com/taciclei/symfony-rust) how to install them with PIE. The extension does nothing with the official Symfony packages: the application must use those of this fork.

Measured from 27 to 30 December 2026 with PHP 8.5.6 and OPcache on an Apple M1 Max, while other programs were running. Whole requests of the small API are medians of 9 runs in memory and of 9 rounds over HTTP, where the load generator shared the machine. Those of the two applications are medians of 50 and of twice 40 requests. The HTTP figures predate the latest changes. [Performance by component](rust/PERFORMANCE.md) gives every measurement of the components with its samples, and [Symfony Rust core](rust/README.md) describes the implementation.

Installation
------------

* [Install Symfony][4] with Composer (see [requirements details][3]).
* Symfony follows the [semantic versioning][5] strictly, publishes "Long Term
  Support" (LTS) versions and has a [release process][6] that is predictable and
  business-friendly.

Sponsor
-------

Symfony 8.2 is backed by:

* [TYPO3][27]
* [Mailtrap][28]
* [Shopware][29]

**TYPO3** is an open source enterprise content management system, built with open web standards. It delivers high-performance digital solutions through a robust feature set renowned for its scalable architecture, multisite and multilingual capabilities, and connectivity. TYPO3 has been certified as a digital public good by the Digital Public Goods Alliance, bringing a trusted CMS platform to the broader PHP and Symfony ecosystem.

**Mailtrap** is a platform for testing and delivering emails, designed to support modern development workflows and production-grade sending. It offers secure sandboxes, email APIs, and monitoring tools for reliable email delivery.

**Shopware** is an open headless commerce platform powered by Symfony and Vue.js that is used by thousands of shops and supported by a huge, worldwide community of developers, agencies and merchants.

Help Symfony by [sponsoring][31] its development!

Documentation
-------------

* Read the [Getting Started guide][7] if you are new to Symfony.
* Try the [Symfony Demo application][23] to learn Symfony in practice.
* Discover Symfony ecosystem in detail with [Symfony The Fast Track][26].
* Master Symfony with the [Guides and Tutorials][8], the [Components docs][9]
  and the [Best Practices][10] reference.

Community
---------

* [Join the Symfony Community][11] and meet other members at the [Symfony events][12].
* [Get Symfony support][13] on GitHub Discussions, Slack, etc.
* Follow us on [GitHub][14], [Twitter][15] and [Facebook][16].
* Read our [Code of Conduct][24] and meet the [CARE Team][25].

Contributing
------------

Symfony is an Open Source, community-driven project with thousands of
[contributors][19]. Join them [contributing code][17] or [contributing documentation][18].

Security Issues
---------------

If you discover a security vulnerability within Symfony, please follow our
[disclosure procedure][20].

About Us
--------

Symfony development is led by the [Symfony Core Team][22]
and supported by [Symfony contributors][19].

[1]: https://symfony.com
[2]: https://symfony.com/projects
[3]: https://symfony.com/doc/current/reference/requirements.html
[4]: https://symfony.com/doc/current/setup.html
[5]: https://semver.org
[6]: https://symfony.com/doc/current/contributing/community/releases.html
[7]: https://symfony.com/doc/current/page_creation.html
[8]: https://symfony.com/doc/current/index.html
[9]: https://symfony.com/doc/current/components/index.html
[10]: https://symfony.com/doc/current/best_practices/index.html
[11]: https://symfony.com/community
[12]: https://symfony.com/events/
[13]: https://symfony.com/support
[14]: https://github.com/symfony
[15]: https://twitter.com/symfony
[16]: https://www.facebook.com/SymfonyFramework/
[17]: https://symfony.com/doc/current/contributing/code/index.html
[18]: https://symfony.com/doc/current/contributing/documentation/index.html
[19]: https://symfony.com/contributors
[20]: https://symfony.com/security
[22]: https://symfony.com/doc/current/contributing/code/core_team.html
[23]: https://github.com/symfony/symfony-demo
[24]: https://symfony.com/coc
[25]: https://symfony.com/doc/current/contributing/code_of_conduct/care_team.html
[26]: https://symfony.com/book
[27]: https://typo3.com/
[28]: https://l.rw.rw/symfony8.0_backers
[29]: https://www.shopware.com/
[31]: https://symfony.com/sponsor
