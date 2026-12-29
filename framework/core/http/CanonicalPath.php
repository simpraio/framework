<?php

declare(strict_types=1);

namespace core\http;

use core\config\Config;

/** The path a page is published under, which the router must read back as the same page. */
final class CanonicalPath
{
    /** Without an alias: the shortest path the router maps to the route. */
    public static function of(Route $route): string
    {
        $config = Config::route();
        $full = $route->id === null
            ? [$route->module, $route->controller]
            : [$route->module, $route->controller, $route->id];
        $shorter = match (true) {
            $route->id !== null, $route->module !== $config->defaultModule => null,
            $route->controller === $config->defaultController => [],
            default => [$route->controller],
        };
        // The short form names another page when an alias holds it, or when the router takes its first
        // segment for a language this page cannot be prefixed with.
        if ($shorter !== null) {
            $prefix = self::prefix($route, $shorter);
            $readAsLanguage = $prefix === '' && self::startsWithLanguage($shorter);
            if (!$readAsLanguage && new Aliases($config)->resolve($route->language, $shorter) === null) {
                return $prefix . '/' . implode('/', $shorter);
            }
        }

        return self::prefix($route, $full) . '/' . implode('/', $full);
    }

    /**
     * A language is named where the router reads one, unless it is the only one and leaving it out
     * still reads as this page: the default language, and a path that does not start with a language.
     *
     * @param list<string> $segments
     */
    public static function prefix(Route $route, array $segments): string
    {
        $language = Config::language();
        if (!in_array(needle: $route->language, haystack: $language->available, strict: true)) {
            return '';
        }
        $implied = count($language->available) === 1
            && $route->language === $language->default
            && !self::startsWithLanguage($segments);

        return $implied ? '' : '/' . $route->language;
    }

    /** @param list<string> $segments */
    private static function startsWithLanguage(array $segments): bool
    {
        return in_array(needle: $segments[0] ?? null, haystack: Config::language()->available, strict: true);
    }
}
