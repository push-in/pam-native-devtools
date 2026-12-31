<?php

declare(strict_types=1);

namespace Pam\Native\DevTools;

use JsonException;

final readonly class Redactor
{
    /**
     * Key fragments that mark a value as sensitive, based on the default
     * denylist of Sentry's data scrubber (Relay). A key matches when its
     * normalized form (lower case, letters and digits only) contains one;
     * 'sessid' adds PHP's session cookie (PHPSESSID) and 'bearer' a bearer
     * token kept under its own name.
     */
    public const array DEFAULT_KEYS = [
        'password', 'passwd', 'mysqlpwd', 'secret', 'token', 'apikey', 'auth', 'bearer', 'credential',
        'privatekey', 'session', 'sessid', 'cookie', 'csrf', 'xsrf', 'signature',
    ];

    private const string REDACTED = '[redacted]';

    /** @var list<string> */
    private array $keys;

    /**
     * @param list<string> $keys extra key fragments, matched like the defaults
     * @param bool $replaceDefaults match only $keys, without DEFAULT_KEYS
     */
    public function __construct(array $keys = [], bool $replaceDefaults = false)
    {
        $normalized = [];
        foreach ($replaceDefaults ? $keys : [...self::DEFAULT_KEYS, ...$keys] as $key) {
            $key = self::normalize($key);
            if ($key !== '') {
                $normalized[$key] = true;
            }
        }
        $this->keys = array_keys($normalized);
    }

    public function redact(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 8) {
            return '[max-depth]';
        }
        if (is_array($value)) {
            if (count($value) > 256) {
                $value = array_slice($value, 0, 256, true);
            }
            $output = [];
            foreach ($value as $key => $item) {
                $output[$key] = is_string($key) && $this->isSensitive($key)
                    ? self::REDACTED
                    : $this->redact($item, $depth + 1);
            }
            return $output;
        }
        if (is_object($value)) {
            return ['class' => $value::class, 'properties' => $this->redact(get_object_vars($value), $depth + 1)];
        }
        if (is_resource($value)) {
            return '[resource]';
        }
        if (is_string($value)) {
            return mb_substr($this->text($value), 0, 4096);
        }
        return is_scalar($value) || $value === null ? $value : '[unsupported]';
    }

    public function isSensitive(string $key): bool
    {
        $key = self::normalize($key);
        foreach ($this->keys as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Redacts the user information of an absolute URL and the values of its
     * query and fragment parameters whose names are sensitive. The scheme,
     * host and path stay. Any other string is returned unchanged.
     */
    public function url(string $value): string
    {
        if (preg_match('~^([a-z][a-z0-9+.\-]*://)([^/?#]*)([^?#]*)(?:\?([^#]*))?(?:#(.*))?$~Dis', $value, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return $value;
        }
        [, $scheme, $authority, $path] = $parts;
        $at = strrpos((string) $authority, '@');
        if ($at !== false) {
            $authority = self::REDACTED.substr((string) $authority, $at);
        }
        $url = $scheme.$authority.$path;
        if (isset($parts[4])) {
            $url .= '?'.$this->parameters($parts[4]);
        }
        if (isset($parts[5])) {
            $url .= '#'.$this->parameters($parts[5]);
        }
        return $url;
    }

    /**
     * A string with every absolute URL in it redacted as url() does: a
     * message such as "cURL error 28 for https://api.test/?access_token=…"
     * keeps its text and loses the token. A URL inside text ends at
     * whitespace, a quote or an angle bracket.
     */
    public function text(string $value): string
    {
        if (!str_contains($value, '://')) {
            return $value;
        }
        $redacted = $this->url($value);
        if ($redacted !== $value) {
            return $redacted;
        }
        return (string) preg_replace_callback(
            '~(?<![a-z0-9+.\-])[a-z][a-z0-9+.\-]*://[^\s"\'<>]+~i',
            fn (array $match): string => $this->url($match[0]),
            $value,
        );
    }

    /**
     * A string body in the format its Content-Type header names, JSON
     * (`application/json` or a `+json` type) or a form
     * (`application/x-www-form-urlencoded`), with what redact() hides in the
     * decoded value: `password=[redacted]&username=u`. The body is serialized
     * again only when something was hidden; otherwise it stays byte for byte.
     * Any other body, and a body that does not decode, is returned unchanged
     * (redact() still redacts the URLs in a string).
     *
     * @param array<array-key, mixed> $headers
     */
    public function body(mixed $body, array $headers): mixed
    {
        if (!is_string($body) || $body === '') {
            return $body;
        }
        $type = self::mediaType($headers);
        if ($type === 'application/x-www-form-urlencoded') {
            return $this->parameters($body, values: true);
        }
        if ($type !== 'application/json' && !str_ends_with($type, '+json')) {
            return $body;
        }
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return $body;
        }
        $redacted = $this->redact($decoded);
        if ($redacted === $decoded) {
            return $body;
        }
        return json_encode($redacted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Redacts the value of each `name=value` pair whose decoded name is
     * sensitive; with $values, also the URLs inside the decoded values (a
     * form field such as `redirect_uri=https%3A%2F%2Fapp.test%2F%3Fcode%3D1`).
     */
    private function parameters(string $parameters, bool $values = false): string
    {
        $pairs = explode('&', $parameters);
        foreach ($pairs as $index => $pair) {
            $equals = strpos($pair, '=');
            if ($equals === false) {
                continue;
            }
            if ($this->isSensitive(self::formDecode(substr($pair, 0, $equals)))) {
                $pairs[$index] = substr($pair, 0, $equals + 1).self::REDACTED;
                continue;
            }
            if ($values) {
                $value = self::formDecode(substr($pair, $equals + 1));
                $text = $this->text($value);
                if ($text !== $value) {
                    $pairs[$index] = substr($pair, 0, $equals + 1).str_replace(rawurlencode(self::REDACTED), self::REDACTED, rawurlencode($text));
                }
            }
        }
        return implode('&', $pairs);
    }

    private static function formDecode(string $value): string
    {
        return rawurldecode(str_replace('+', ' ', $value));
    }

    /**
     * The lower-case media type of the Content-Type header, without its
     * parameters (`application/json; charset=utf-8` → `application/json`);
     * '' when there is none. A header given as a list uses its first value.
     *
     * @param array<array-key, mixed> $headers
     */
    private static function mediaType(array $headers): string
    {
        foreach ($headers as $name => $value) {
            if (!is_string($name) || strcasecmp(trim($name), 'content-type') !== 0) {
                continue;
            }
            if (is_array($value)) {
                $value = reset($value);
            }
            if (is_string($value)) {
                return strtolower(trim(explode(';', $value, 2)[0]));
            }
        }
        return '';
    }

    private static function normalize(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtolower($key));
    }
}
