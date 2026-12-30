# Changelog

## Unreleased

### Security

- Redact more than the seven exact key names: a key now matches when its
  normalized form (lower case, letters and digits only) contains a fragment of
  Sentry's default denylist, so `access_token`, `refresh_token`, `client_secret`,
  `X-Api-Key`, `Proxy-Authorization` and `PHPSESSID` no longer reach exports.
- Redact the user information and sensitive query and fragment parameters of
  URLs, including the network request URL.
- Record error traces without call arguments.

### Changed

- `new Redactor($keys)` adds `$keys` to the defaults instead of replacing them.
  Keys match as normalized substrings; `Redactor::DEFAULT_KEYS`,
  `isSensitive()` and `url()` are public.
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
