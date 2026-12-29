<?php

declare(strict_types=1);

namespace core\config;

use core\Bundle;
use core\config\dto\Database;
use core\config\dto\Language;
use core\config\dto\Log;
use core\config\dto\Project;
use core\config\dto\Route;
use core\config\dto\Session;
use core\config\loader\Env;
use core\config\loader\Files;
use core\log\SensitiveKeys;
use core\Paths;
use RuntimeException;

final class Config
{
    private const array ENV_MAP = [
        'SIMPRA_DB_DRIVER' => 'database.driver',
        'SIMPRA_DB_HOST' => 'database.hostname',
        'SIMPRA_DB_PORT' => 'database.port',
        'SIMPRA_DB_NAME' => 'database.database',
        'SIMPRA_DB_USER' => 'database.username',
        'SIMPRA_DB_PASS' => 'database.password',
        'SIMPRA_DB_CHARSET' => 'database.charset',
        'SIMPRA_PROJECT_URL' => 'project.url',
        'SIMPRA_DEBUG' => 'project.debug',
    ];


    /** @var array<string, mixed> */
    private static array $compiled = [];
    private static Project $project;
    private static Route $route;
    private static Language $language;
    private static ?Database $database = null;
    private static Session $session;
    private static Log $log;
    /** @var array<string, object> */
    private static array $extensionConfigs = [];

    public static function init(Paths $paths): void
    {
        $compiler = new Compiler(
            new Files($paths),
            new Env(self::ENV_MAP),
        );

        $bundlePath = $paths->bundleDir . '/' . Bundle::CONFIG_FILE;
        // A bundle another account built is owner-only and unreadable here: rebuild it like a missing one.
        if (is_readable($bundlePath)) {
            /** @var array<string, mixed> $defaults */
            $defaults = require $bundlePath;
            self::hydrate($compiler, $defaults);
            return;
        }

        $defaults = $compiler->loadDefaults();
        Bundle::buildConfig($defaults, $bundlePath);
        self::hydrate($compiler, $defaults);
    }

    /** @param array<string, mixed> $defaults */
    private static function hydrate(Compiler $compiler, array $defaults): void
    {
        // Every section is read before any is stored, so a refused one leaves the previous configuration whole.
        $compiled = $compiler->compile($defaults);
        $project = Project::fromArray(self::section($compiled, 'project'));
        $route = Route::fromArray(self::section($compiled, 'route'));
        $language = Language::fromArray(self::section($compiled, 'language'));
        $session = Session::fromArray(self::section($compiled, 'session'));
        $log = Log::fromArray(self::section($compiled, 'log'));

        self::$compiled = $compiled;
        self::$project = $project;
        self::$route = $route;
        self::$language = $language;
        self::$session = $session;
        self::$log = $log;
        self::$extensionConfigs = [];
        self::$database = null;
    }

    public static function project(): Project
    {
        return self::$project;
    }

    public static function route(): Route
    {
        return self::$route;
    }

    public static function language(): Language
    {
        return self::$language;
    }

    public static function database(): Database
    {
        if (self::$database !== null) {
            return self::$database;
        }

        $missing = array_filter(
            ['database.driver', 'database.hostname', 'database.database', 'database.username', 'database.password'],
            static fn(string $path): bool => !Map::hasPath(self::$compiled, $path),
        );

        if ($missing !== []) {
            throw new RuntimeException('Missing required config paths: ' . implode(', ', $missing));
        }

        return self::$database = Database::fromArray(self::section(self::$compiled, 'database'));
    }

    public static function session(): Session
    {
        return self::$session;
    }

    public static function log(): Log
    {
        return self::$log;
    }

    /**
     * Plaintext values under sensitive keys in the merged configuration, for log redaction only.
     * Never log, render or persist this result itself.
     *
     * @internal
     * @return list<string>
     * @throws RuntimeException when the configured secrets cannot be collected within bounded resources
     */
    public static function secrets(): array
    {
        return SensitiveKeys::values(self::$compiled, SensitiveKeys::index(self::$log->redactKeys));
    }

    /**
     * @return array<string, mixed>
     */
    public static function extension(string $name): array
    {
        $extensions = self::section(self::$compiled, 'extensions');
        // Read as an empty section, `false` would leave an extension that is on by default switched on.
        if (array_key_exists($name, $extensions) && !is_array($extensions[$name])) {
            throw new RuntimeException("Config: 'extensions.{$name}' must be an array of settings, got " . get_debug_type($extensions[$name]));
        }

        return Map::section($extensions, $name);
    }

    /**
     * @template T of object
     * @param class-string<T> $configClass
     * @return T
     */
    public static function extensionConfig(string $name, string $configClass): object
    {
        $key = $name . ':' . $configClass;
        if (!array_key_exists($key, self::$extensionConfigs)) {
            /** @var T $config */
            $config = $configClass::fromArray(self::extension($name));
            self::$extensionConfigs[$key] = $config;
        }

        /** @var T */
        return self::$extensionConfigs[$key];
    }

    /**
     * @template T of object
     * @param class-string<T> $configClass
     * @return T
     */
    public static function enabledExtension(string $name, string $configClass, string $exception): object
    {
        $config = self::extensionConfig($name, $configClass);
        self::ensureEnabled($config, $exception);

        return $config;
    }

    public static function ensureEnabled(object $config, string $exception): void
    {
        if (($config->enabled ?? null) !== true) {
            throw new RuntimeException($exception);
        }
    }

    /**
     * @param array<string, mixed> $compiled
     * @return array<string, mixed>
     */
    private static function section(array $compiled, string $name): array
    {
        /** @var array<string, mixed> */
        return $compiled[$name] ?? [];
    }
}
