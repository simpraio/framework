<?php

declare(strict_types=1);

namespace extensions\flash;

use core\Request;
use core\Session;
use core\config\Map;
use InvalidArgumentException;

final class Flash
{
    private const string KEY_ERRORS = '__flash_errors';
    private const string KEY_INPUT = '__flash_input';

    private static bool $loaded = false;

    /** @var array<string, string> */
    private static array $errors = [];

    /** @var array<string, mixed> */
    private static array $submitted = [];

    /**
     * Only $keep fields enter the session; callers must exclude passwords and tokens.
     *
     * @param array<array-key, mixed> $errors field name => error message; anything else throws
     * @param list<string> $keep request fields to persist verbatim
     */
    public static function withErrors(array $errors, array $keep = []): void
    {
        Config::enabled();
        // The next request reads back only field => message pairs; anything else would vanish there
        // and show as no errors at all. A numeric field name is an int key by then, so it is refused too.
        /** @var mixed $message */
        foreach ($errors as $field => $message) {
            if (!is_string($field) || !is_string($message)) {
                throw new InvalidArgumentException('Flash::withErrors() takes a field name => message map');
            }
        }

        Session::set(self::KEY_ERRORS, $errors);
        // A read earlier in this request cached the old state: the next read must see these.
        self::$loaded = false;

        if ($keep === []) {
            Session::forget(self::KEY_INPUT);
            return;
        }

        Session::set(self::KEY_INPUT, array_intersect_key(Request::all(), array_flip($keep)));
    }

    /** @return array<string, string> */
    public static function errors(): array
    {
        Config::enabled();

        self::load();
        return self::$errors;
    }

    /** @return array<string, mixed> */
    public static function submitted(): array
    {
        Config::enabled();

        self::load();
        return self::$submitted;
    }

    public static function hasErrors(): bool
    {
        Config::enabled();

        self::load();
        return self::$errors !== [];
    }

    private static function load(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        // Without a cookie only this request's own session can hold errors: one set before this read.
        if (!Session::isStarted() && !Session::hasCookie()) {
            return;
        }

        /** @var mixed $errors */
        $errors = Session::pull(self::KEY_ERRORS, []);
        self::$errors = Map::strings($errors);

        /** @var mixed $submitted */
        $submitted = Session::pull(self::KEY_INPUT, []);
        self::$submitted = is_array($submitted) ? Map::stringKeyed($submitted) : [];
    }
}
