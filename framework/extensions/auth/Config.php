<?php

declare(strict_types=1);

namespace extensions\auth;

use core\config\Cast;
use core\config\Config as CoreConfig;
use core\http\Url;
use core\Session;
use InvalidArgumentException;
use RuntimeException;

final readonly class Config
{
    public const string NAME = 'auth';
    public const string DISABLED = 'AUTH_DISABLED';

    public function __construct(
        public bool $enabled,
        public string $sessionKey,
        public string $guestGroup,
        public string $logoutRedirect,
        public int $rateLimitAttempts,
        public int $rateLimitWindow,
        public int $revalidateInterval,
        public string $defaultPolicy,
        public string $guestRoute,
        public string $deniedRedirect,
        public string $returnParam,
    ) {
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $sessionKey = Cast::string($raw['session_key'] ?? null, 'extensions.auth.session_key', 'user.data');
        if ($sessionKey === '') {
            throw new RuntimeException("Config: 'extensions.auth.session_key' must not be empty");
        }
        // The identity would overwrite the CSRF token or the flash messages, or be overwritten by them;
        // flash keeps its keys private, so they are spelled out here as oidc-login does.
        if (in_array($sessionKey, [Session::CSRF_KEY, '__flash_errors', '__flash_input'], strict: true)) {
            throw new RuntimeException("Config: 'extensions.auth.session_key' must not be the framework's own '{$sessionKey}'");
        }
        return new self(
            enabled: Cast::bool($raw['enabled'] ?? null, 'extensions.auth.enabled', false),
            sessionKey: $sessionKey,
            guestGroup: Cast::string($raw['guest_group'] ?? null, 'extensions.auth.guest_group', 'guest'),
            logoutRedirect: Cast::path($raw['logout_redirect'] ?? null, 'extensions.auth.logout_redirect'),
            // Refused below 1, not raised to it: whoever writes 0 means no limit, or a lockout that never
            // ends - the opposite of one attempt, or one second.
            rateLimitAttempts: Cast::atLeast($raw['login_attempts'] ?? null, 'extensions.auth.login_attempts', minimum: 1, default: 5),
            rateLimitWindow: Cast::atLeast($raw['login_attempts_window'] ?? null, 'extensions.auth.login_attempts_window', minimum: 1, default: 900),
            revalidateInterval: Cast::atLeast($raw['revalidate_interval'] ?? null, 'extensions.auth.revalidate_interval', minimum: 0, default: 60),
            defaultPolicy: Cast::oneOf($raw['default_policy'] ?? null, 'extensions.auth.default_policy', ['allow', 'deny'], 'deny'),
            guestRoute: Cast::path($raw['guest_route'] ?? null, 'extensions.auth.guest_route', 'login'),
            deniedRedirect: Cast::path($raw['denied_redirect'] ?? null, 'extensions.auth.denied_redirect'),
            // Empty disables return targets, which otherwise expose the original query in the sign-in URL.
            returnParam: Cast::string($raw['return_param'] ?? null, 'extensions.auth.return_param', 'return'),
        );
    }

    /**
     * A route passed by code rather than configured, so a bad one is a programming error.
     *
     * @throws InvalidArgumentException
     */
    public static function redirectPath(string $configured): string
    {
        return Url::configuredPath($configured, 'INVALID_AUTH_REDIRECT_PATH');
    }

    public static function enabled(): self
    {
        return CoreConfig::enabledExtension(self::NAME, self::class, self::DISABLED);
    }
}
