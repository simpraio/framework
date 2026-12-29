<?php

declare(strict_types=1);

namespace core\config\dto;

use core\config\Cast;
use RuntimeException;

final readonly class Session
{
    public function __construct(
        public string $name,
        public int $lifetime,
        public string $path,
        public string $domain,
        public bool $secure,
        public bool $httpOnly,
        public string $sameSite,
        public string $savePath,
        public string $cacheLimiter = 'nocache',
    ) {
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $secure = Cast::bool($raw['secure'] ?? null, 'session.secure', true);
        $sameSite = Cast::oneOf($raw['same_site'] ?? null, 'session.same_site', ['Lax', 'Strict', 'None'], 'Lax');
        // Browsers drop a SameSite=None cookie without Secure, so every session would be lost.
        if ($sameSite === 'None' && !$secure) {
            throw new RuntimeException("Config: 'session.same_site' None requires 'session.secure' true.");
        }

        return new self(
            name: self::name($raw['name'] ?? null),
            lifetime: self::lifetime($raw['lifetime'] ?? null),
            path: self::cookieAttribute($raw['path'] ?? null, 'session.path', '/'),
            domain: self::cookieAttribute($raw['domain'] ?? null, 'session.domain', ''),
            secure: $secure,
            httpOnly: Cast::bool($raw['http_only'] ?? null, 'session.http_only', true),
            sameSite: $sameSite,
            savePath: Cast::string($raw['save_path'] ?? null, 'session.save_path'),
            // Reject 'public': session-backed responses must not become shared-cache entries.
            cacheLimiter: Cast::oneOf(
                $raw['cache_limiter'] ?? null,
                'session.cache_limiter',
                ['nocache', 'private', 'private_no_expire', ''],
                'nocache',
            ),
        );
    }

    /**
     * PHP's session cookie takes path and domain unchecked: '/a;Secure' would add an attribute, and the
     * setcookie() that clears the cookie on logout would throw where setcookie() refuses them.
     */
    private static function cookieAttribute(mixed $value, string $field, string $default): string
    {
        $attribute = Cast::string($value, $field, $default);
        if (strpbrk($attribute, characters: ",; \t\r\n\013\014\0") !== false) {
            throw new RuntimeException("Config: '{$field}' must not contain a comma, semicolon, whitespace or NUL.");
        }
        return $attribute;
    }

    /** PHP refuses these with a warning on every web request, whether the page uses a session or not. */
    private static function name(mixed $value): string
    {
        $name = Cast::string($value, 'session.name', 'SID');
        if ($name === '' || is_numeric($name) || strpbrk($name, characters: "=,;.[ \t\r\n\013\014\0") !== false) {
            throw new RuntimeException("Config: 'session.name' must not be numeric, empty or contain any of =,;.[ or whitespace, got '{$name}'.");
        }

        return $name;
    }

    /** PHP refuses a negative cookie lifetime with a warning, which would fail the boot without naming the key. */
    private static function lifetime(mixed $value): int
    {
        $lifetime = Cast::int($value, 'session.lifetime');
        if ($lifetime < 0) {
            throw new RuntimeException("Config: 'session.lifetime' must be 0 for a browser-session cookie or a number of seconds, got a negative number.");
        }

        return $lifetime;
    }
}
