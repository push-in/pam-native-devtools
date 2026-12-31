# Changelog

## 0.3.4 - 2026-12-31

### Security

- Redact more than the seven exact key names: a key now matches when its
  normalized form (lower case, letters and digits only) contains a fragment of
  Sentry's default denylist, so `access_token`, `refresh_token`, `client_secret`,
  `X-Api-Key`, `Proxy-Authorization` and `PHPSESSID` no longer reach exports.
- Redact the user information and sensitive query and fragment parameters of
  URLs, including the network request URL.
- Record error traces without call arguments.
- Redact `bearer` keys, and the URLs inside any string, such as an exception
  or `fail()` message: `timeout for https://api.test/feed?access_token=[redacted]`.
- Redact the fields of a network body passed as a string: a JSON
  (`application/json`, `+json`) or `application/x-www-form-urlencoded` body
  is decoded by its `Content-Type`, so the password of a login form and the
  tokens of its JSON response no longer reach the export.

### Fixed

- A network transaction that finished after other records were made broke
  `exportJson()`, `recording()` and `replay()` with "Timeline recording
  contains an invalid row.": the timeline now keeps records in id order.

### Changed

- `new Redactor($keys)` adds `$keys` to the defaults instead of replacing them.
  Keys match as normalized substrings; `Redactor::DEFAULT_KEYS`,
  `isSensitive()`, `url()`, `text()` and `body()` are public. Pass
  `replaceDefaults: true` to match only your own keys.
- Record names refuse a final line feed and DEL (U+007F), like the other
  control characters: `"x\n"` and `"x\x7f"` passed the check, so a name could
  add a line to a log. `fromJson()` refuses them in an imported recording too.

## 0.3.3 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 0.3.1 - 2026-08-24

- Document the canonical Composer installation and removal workflow.

## 0.3.0 - 2026-08-24

- Add versioned, byte-stable temporal recordings and deterministic replay.
- Add state mutations, frame telemetry, cursor seeking, and snapshot time travel.
- Enforce bounded artifacts, recursive secret redaction, strict PHP 8.5 types,
  PHPStan level 9, and exhaustive behavioral tests.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.
