<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.svg">
  <img src=".github/assets/banner-light.svg" width="880" alt="pam-native-devtools: Record state, network and frames, then replay them deterministically.">
</picture>

**See every state transition, and replay it deterministically.**<br>
A bounded, redacted recorder for events, snapshots, mutations, frames, performance marks, errors and network work. Export one JSON artifact for bug reports or CI.

[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-native-devtools?label=packagist&color=f53003)](https://packagist.org/packages/pushinbr/pam-native-devtools)
[![Latest release](https://img.shields.io/github/v/release/push-in/pam-native-devtools?label=release&color=e3a008)](https://github.com/push-in/pam-native-devtools/releases/latest)
![PHP 8.5](https://img.shields.io/badge/php-8.5-777bb4)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam-native-devtools/ci.yml?branch=main&label=ci)](https://github.com/push-in/pam-native-devtools/actions/workflows/ci.yml)
[![License](https://img.shields.io/github/license/push-in/pam-native-devtools?color=1f6feb)](LICENSE)

[Install](#install) · [Quick example](#quick-example) · [API](#api-guide) · [Checklist](#production-checklist) · [Docs](#docs) · [Issues](https://github.com/push-in/pam-native-devtools/issues)

</div>

<a id="install"></a>
## <picture><img src=".github/assets/icons/terminal.svg" width="22" height="22" alt=""></picture> Install

Inside a PAM Native project:

```sh
pam composer require pushinbr/pam-native-devtools
pam doctor --fix
```

This package is plain PHP (no plugin manifest, no native permissions); `pam doctor --fix` validates the environment and regenerates native integration when required. New to PAM? Create a project with `pam init my-app --template native` and run it with `pam mobile dev` (see the [PAM Native overview](https://pamphp.com/native/overview/)), then come back here. Composer owns the manifest and the lockfile; `pam composer` runs it on PAM's verified PHP runtime. Remove it with `pam composer remove pushinbr/pam-native-devtools`.

<a id="quick-example"></a>
## <picture><img src=".github/assets/icons/code.svg" width="22" height="22" alt=""></picture> Quick example

```php
<?php

use Pam\Native\DevTools\DevTools;
use Pam\Native\DevTools\ReplaySession;
use Pam\Native\DevTools\TimelineRecording;

$tools = new DevTools();

$tools->snapshot('session', $session);
$tools->mutation('session', $previousSession, $session);
$tools->frame('feed', ['refreshRateHz' => 120, 'frameMs' => 7.4, 'missed' => false]);
$tools->mark('feed.start');
$request = $tools->network('GET', $url, $headers);
try { $request->complete(200, $responseHeaders, $body); }
catch (Throwable $e) { $request->fail($e->getMessage()); throw $e; }
$tools->measure('feed.load', 'feed.start');

$artifact = $tools->exportJson();
$recording = TimelineRecording::fromJson($artifact);
$replay = new ReplaySession($recording);
$replay->replay(static function (array $record): void {
    // Feed the exact, ordered diagnostic event into a test or inspector.
});
```

Sensitive keys are redacted recursively, object depth and collection size are bounded, strings are truncated, and the oldest records are discarded under pressure. The package complements PAM's native debug overlay and navigation timeline; it does not ship UI into production applications.

### What is redacted

- **Keys.** A value is replaced with `[redacted]` when its key, lower-cased and stripped of everything but letters and digits, contains one of `Redactor::DEFAULT_KEYS`: `password`, `passwd`, `mysqlpwd`, `secret`, `token`, `apikey`, `auth`, `bearer`, `credential`, `privatekey`, `session`, `sessid`, `cookie`, `csrf`, `xsrf`, `signature`. The list follows the default denylist of [Sentry's data scrubbing](https://docs.sentry.io/security-legal-pii/scrubbing/server-side-scrubbing/), so `access_token`, `X-Api-Key`, `apiKey`, `client_secret`, `Proxy-Authorization` and `PHPSESSID` all match. Values are not inspected, and integer keys never match.
- **URLs.** In every absolute URL of every string, whether the string is the URL (the request URL, a `Location` header, an event field) or contains it (an exception message, a `fail()` message), the user information (`user:pass@`) is always redacted, and so is the value of each query or fragment parameter whose name matches the rule above: `https://api.example.test/token?client_secret=[redacted]&page=2`. Scheme, host, port and path stay.
- **String bodies.** A network body passed as a string is decoded by the `Content-Type` of its request or response: JSON (`application/json` or any `+json` type, with or without a `charset`) and forms (`application/x-www-form-urlencoded`) get the key rule above on their fields, and a form field value also gets the URL rule once decoded. The body is serialized again only when something was redacted, so `grant_type=password&username=u&password=[redacted]` keeps its format, and a body with nothing to hide stays byte for byte. String bodies of other types, and bodies that do not decode, are only scanned for URLs; pass the decoded array to have their keys redacted.
- **Errors.** `error()` records the frames of the trace (file, line, class and function) without their arguments.

Matching by substring over-redacts a few harmless keys, such as `author` (`auth`) or `tokenizer` (`token`); that is the accepted trade-off. Add product keys with the constructor; they extend the defaults and match the same way:

```php
$tools = new DevTools(redactor: new Redactor(['pin', 'X-Tenant']));
```

To match only your own keys, pass `replaceDefaults: true`: `new Redactor(['pin'], replaceDefaults: true)`.

### Timeline order and size

Records are kept in id order. A network transaction takes its id when `network()` starts it and is recorded when it completes, fails or is cancelled, at its start position. `TimelineRecording::fromJson()` accepts at most 8 MiB and 10,000 records; a large timeline with big bodies can export more than that, so keep the capacity and the recorded bodies small when the artifact must be imported again.

<a id="platform-support"></a>
## <picture><img src=".github/assets/icons/grid.svg" width="22" height="22" alt=""></picture> Platform support

| Platform | Support | Notes |
| --- | --- | --- |
| PAM Native | `^0.8 \|\| ^0.9 \|\| ^0.10 \|\| ^1.0` | From `composer.json` |
| PHP | 8.5+ | Requires `ext-json` |
| Android / iOS | Whatever the PAM Native host supports | Pure PHP: no plugin manifest, permissions or native code of its own |

<a id="api-guide"></a>
## <picture><img src=".github/assets/icons/code.svg" width="22" height="22" alt=""></picture> API guide

| API | Responsibility |
| --- | --- |
| `DevTools` | Record events, mutations, snapshots, frames, marks, measures, errors, and network work. |
| `NetworkTransaction` | Complete, fail or cancel a captured request lifecycle. |
| `Redactor` | Bound diagnostic values and redact sensitive keys, URL parameters and JSON or form string bodies recursively. |
| `TimelineRecording` | Validate and serialize the bounded, versioned replay artifact. |
| `ReplaySession` | Step, seek, time travel to state, or replay the timeline deterministically. |
| `RecordKind` / `NetworkState` | Typed diagnostic record states. |

All coded states, kinds, and variants are sequential integer-backed enums. Use enum cases in application code; do not depend on raw wire numbers.

<a id="production-checklist"></a>
## <picture><img src=".github/assets/icons/shield.svg" width="22" height="22" alt=""></picture> Production checklist

- Keep DevTools in development and diagnostic builds.
- Add product-specific sensitive keys to redaction rules.
- Attach exported JSON to reproducible bug reports, never public issue bodies without review.
- Run `pam doctor`, `pam test`, and a signed release build on every supported platform.
- Exercise denial, cancellation, backgrounding, process restart, and offline behavior before release.

<a id="troubleshooting"></a>
## <picture><img src=".github/assets/icons/bug.svg" width="22" height="22" alt=""></picture> Troubleshooting

- **Records disappear:** the buffer intentionally drops oldest entries under pressure.
- **Values are truncated:** increase detail only when the privacy and size trade-off is acceptable.
- **A request remains open:** always call `complete()`, `fail()` or `cancel()`.
- **Native integration is stale:** run `pam doctor --fix`, rebuild the native host, and inspect the first reported diagnostic.

Report security vulnerabilities through the repository security policy or GitHub private vulnerability reporting, not a public issue.

<a id="docs"></a>
## <picture><img src=".github/assets/icons/book.svg" width="22" height="22" alt=""></picture> Docs

- [Package guide on pam-docs](https://pamphp.com/packages/native-devtools/)
- [PAM Native overview](https://pamphp.com/native/overview/)
- [Plugin and native capability model](https://pamphp.com/native/plugins/)
- [Changelog](CHANGELOG.md)
- [Report an issue](https://github.com/push-in/pam-native-devtools/issues)

<a id="pam-ecosystem"></a>
## <picture><img src=".github/assets/icons/plug.svg" width="22" height="22" alt=""></picture> Part of the PAM ecosystem

<p align="center"><picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/pam-wordmark-dark.svg">
  <img src=".github/assets/pam-wordmark-light.svg" height="56" alt="PAM">
</picture></p>

PAM runs PHP natively on servers, desktops and phones. This repository is one piece of it.

| [**PAM**](https://github.com/push-in/pam) | [**PAM Desktop**](https://github.com/push-in/pam-desktop) | [**PAM Native**](https://github.com/push-in/pam-native) | [**Ecosystem**](https://github.com/push-in/pam#ecosystem) |
| --- | --- | --- | --- |
| the runtime and CLI | native desktop apps in PHP | native Android and iOS apps in PHP | every official package and plugin |

<sub>Docs: [pamphp.com](https://pamphp.com/introduction/) · [Issues](https://github.com/push-in/pam-native-devtools/issues)</sub>

<p align="center"><sub><a href="LICENSE">Apache License 2.0</a> · Made in Brazil by Pushin</sub></p>
