<?php

declare(strict_types=1);

namespace core\http;

use InvalidArgumentException;
use Stringable;

final class CookieRules
{
    /**
     * What setcookie() refuses, refused here instead: inside send() it would come
     * after the status, the headers and earlier cookies are out, and the error page would keep them.
     *
     * @param array<array-key, mixed> $options
     */
    public static function check(string $name, array $options): void
    {
        if ($name === '' || strpbrk($name, characters: "=,; \t\r\n\013\014\0") !== false) {
            throw new InvalidArgumentException('Cookie name is invalid');
        }
        // PHP reads option names case-insensitively; the last spelling wins.
        /** @var array<string, mixed> $normalized */
        $normalized = [];
        /** @var mixed $value */
        foreach ($options as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Cookie option name must be a string');
            }
            $key = strtolower($key);
            if (in_array($key, ['path', 'domain', 'samesite'], strict: true)) {
                $value = self::stringOption($value, $key);
            }
            if ($key === 'expires' && (is_object($value) || is_resource($value))) {
                throw new InvalidArgumentException('Cookie expires is invalid');
            }
            $normalized[$key] = $value;
        }
        $options = $normalized;
        $allowed = array_fill_keys(['expires', 'path', 'domain', 'secure', 'httponly', 'samesite'], value: true);
        $allowed['partitioned'] = PHP_VERSION_ID >= 80_500;
        $unknown = array_diff_key($options, array_filter($allowed));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Cookie option is unknown: ' . implode(', ', array_keys($unknown)));
        }
        foreach (['path', 'domain', 'samesite'] as $key) {
            /** @var string $value */
            $value = $options[$key] ?? '';
            $forbidden = $key === 'samesite' ? "\r\n\0" : ",; \t\r\n\013\014\0";
            if (strpbrk($value, $forbidden) !== false) {
                throw new InvalidArgumentException("Cookie {$key} is invalid");
            }
        }
        /** @var scalar|array<array-key, mixed> $expires */
        $expires = $options['expires'] ?? 0;
        // PHP_INT_MAX rounds up as a float; PHP_INT_MIN is exactly representable.
        if (is_float($expires) && !($expires >= PHP_INT_MIN && $expires < PHP_INT_MAX)) {
            throw new InvalidArgumentException('Cookie expires is invalid');
        }
        // PHP's cookie date formatter cannot write a five-digit year.
        if (intval($expires) > 253_402_300_799) {
            throw new InvalidArgumentException('Cookie expires is invalid');
        }
        if (boolval($options['partitioned'] ?? false) && !boolval($options['secure'] ?? false)) {
            throw new InvalidArgumentException('Cookie partitioned requires secure');
        }
    }

    private static function stringOption(mixed $value, string $key): string
    {
        if ($value !== null && !is_scalar($value) && !$value instanceof Stringable) {
            throw new InvalidArgumentException("Cookie {$key} is invalid");
        }

        return (string)$value;
    }
}
