<?php

declare(strict_types=1);

namespace core\http;

use core\cache\Optional;
use core\config\Config;
use core\config\dto\Route as RouteConfig;
use core\db\Db;

final readonly class Aliases
{
    public function __construct(
        private RouteConfig $config,
    ) {}

    /** The page's alias as a public URI, or null without one the router reads back in the page's language. */
    public static function uri(Route $route): ?string
    {
        $aliases = new self(Config::route());
        $path = $aliases->path($route);
        if ($path === null) {
            return null;
        }
        $segments = explode('/', $path);
        $prefix = CanonicalPath::prefix($route, $segments);
        $languages = Config::language()->available;
        // An unlisted language cannot prefix an alias that the router would read in another language.
        if ($prefix === '' && in_array($segments[0], $languages, strict: true)) {
            $path = $aliases->findPath($route, $languages);
        }

        return $path === null ? null : $prefix . '/' . $path;
    }

    /** The one path a page is published under: its alias, else the shortest path the router maps to it. */
    public static function canonical(Route $route): string
    {
        return self::uri($route) ?? CanonicalPath::of($route);
    }

    /** @param list<string> $segments */
    public function resolve(string $language, array $segments): ?Route
    {
        if (!$this->config->aliasesEnabled || $segments === []) {
            return null;
        }

        $target = $this->map($language)[implode('/', $segments)] ?? null;
        if ($target === null) {
            return null;
        }

        return new Route(
            language: $language,
            module: $target['module'],
            controller: $target['controller'],
        );
    }

    /** The alias path of a route, or null: an alias maps a page without an id, so a route with one has none. */
    public function path(Route $route): ?string
    {
        return $this->findPath($route, []);
    }

    /** @param list<string> $reservedPrefixes */
    private function findPath(Route $route, array $reservedPrefixes): ?string
    {
        if (!$this->config->aliasesEnabled || $route->id !== null) {
            return null;
        }

        $pathId = $route->pathId();
        $path = array_find_key(
            $this->map($route->language),
            static fn($target, $alias): bool => $target['module'] . '/' . $target['controller'] === $pathId
                && !in_array(explode('/', (string)$alias, limit: 2)[0], $reservedPrefixes, strict: true),
        );

        // An all-digit path such as 2024 is an integer key in the map.
        return $path === null ? null : (string)$path;
    }

    /**
     * @return array<array-key, array{module: string, controller: string}>
     */
    private function map(string $language): array
    {
        return Optional::remember(
            'aliases.' . $language,
            fn(): array => $this->fetch($language),
            $this->config->aliasesCacheTtl,
            [],
            'Alias map unavailable; falling back to unaliased routing',
        );
    }

    /**
     * @return array<array-key, array{module: string, controller: string}>
     */
    private function fetch(string $language): array
    {
        $map = [];

        foreach (Db::select(
            '
            SELECT
                `path`, `module`, `controller`
            FROM
                `aliases`
            WHERE
                `language` = :language
            ORDER BY
                `path`',
            ['language' => $language],
        ) as $row) {
            if (!is_string($row['path'] ?? null)
                || !is_string($row['module'] ?? null)
                || !is_string($row['controller'] ?? null)
            ) {
                continue;
            }

            $path = self::normalizePath($row['path']);
            $module = RouteSegment::normalize($row['module']);
            $controller = RouteSegment::normalize($row['controller']);

            if ($path === null || $module === null || $controller === null) {
                continue;
            }

            $map[$path] = [
                'module' => $module,
                'controller' => $controller,
            ];
        }

        return $map;
    }

    private static function normalizePath(string $path): ?string
    {
        $segments = RouteSegment::split($path);
        if ($segments === null || $segments === []) {
            return null;
        }

        return implode(separator: '/', array: $segments);
    }
}
