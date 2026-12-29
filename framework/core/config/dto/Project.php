<?php

declare(strict_types=1);

namespace core\config\dto;

use core\config\Cast;
use core\error\Page;
use core\http\Url;
use RuntimeException;

final readonly class Project
{
    /**
     * @param list<string> $allowedHosts
     * @param array<string, string> $errorAssets error.html token => public asset path (core\error\Page)
     */
    public function __construct(
        public string $name,
        public string $timezone,
        public string $url,
        public array $allowedHosts,
        public bool $debug,
        public int $maxJsonDepth,
        public array $errorAssets = [],
    ) {
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        // Null or malformed input must not silently disable the Host guard as [] would.
        /** @var mixed $hosts */
        $hosts = array_key_exists('allowed_hosts', $raw) ? $raw['allowed_hosts'] : [];
        if (!is_array($hosts)) {
            throw new RuntimeException(
                "Config: 'project.allowed_hosts' must be a list of host names, or [] to switch the check off; got " . get_debug_type($hosts),
            );
        }

        return new self(
            name: Cast::string($raw['name'] ?? null, 'project.name'),
            timezone: Cast::string($raw['timezone'] ?? null, 'project.timezone', 'UTC'),
            url: Cast::string($raw['url'] ?? null, 'project.url', ''),
            allowedHosts: array_map(self::allowedHost(...), array_values($hosts)),
            debug: Cast::bool($raw['debug'] ?? null, 'project.debug'),
            maxJsonDepth: self::jsonDepth($raw['max_json_depth'] ?? null),
            errorAssets: self::errorAssets($raw['error_assets'] ?? []),
        );
    }

    /**
     * Token names error.html prints ({CSS_VERSION}) mapped to files under public/ whose version they
     * carry. A name must be upper-case and not one of the page's own tokens; a path must stay inside
     * public/, since it reaches filemtime().
     *
     * @return array<string, string>
     */
    private static function errorAssets(mixed $value): array
    {
        $example = "e.g. ['CSS_VERSION' => '/assets/css/app.css']";
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new RuntimeException("Config: 'project.error_assets' must map token names to asset paths, {$example}; got " . get_debug_type($value));
        }
        $assets = [];
        /** @var mixed $path */
        foreach ($value as $token => $path) {
            $token = (string) $token;
            if (preg_match('/^[A-Z][A-Z0-9_]*$/D', $token) !== 1 || in_array($token, Page::TOKENS, strict: true)) {
                throw new RuntimeException("Config: 'project.error_assets' token '{$token}' must be an upper-case name the error page does not set itself, {$example}");
            }
            if (!is_string($path) || preg_match('#^/[A-Za-z0-9._/-]+$#D', $path) !== 1 || preg_match('#(^|/)\.\.(/|$)#D', $path) === 1) {
                throw new RuntimeException("Config: 'project.error_assets.{$token}' must be a path under public/ starting with '/', of letters, digits, '.', '_', '-' and '/' only and with no '..' segment, {$example}");
            }
            $assets[$token] = $path;
        }

        return $assets;
    }

    /** An entry is compared with the Host header's host part, so one that cannot equal it is refused. */
    private static function allowedHost(mixed $value): string
    {
        $host = strtolower(Cast::string($value, 'project.allowed_hosts[]'));
        if (Url::host($host) !== $host || str_contains($host, '*') || !mb_check_encoding($host, encoding: 'ASCII')) {
            throw new RuntimeException(
                "Config: 'project.allowed_hosts[]' must be a host name alone - no port, path or wildcard, and an IDN in its xn-- form - got '{$host}'",
            );
        }

        return $host;
    }

    /** json_decode() refuses a depth of PHP_INT_MAX's 32-bit half or more on every call. */
    private static function jsonDepth(mixed $value): int
    {
        $depth = Cast::atLeast($value, 'project.max_json_depth', minimum: 1, default: 64);
        if ($depth > 2_147_483_646) {
            throw new RuntimeException("Config: 'project.max_json_depth' must be at most 2147483646, got {$depth}");
        }
        return $depth;
    }
}
