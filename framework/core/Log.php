<?php

declare(strict_types=1);

namespace core;

use core\log\Writer;
use InvalidArgumentException;

final class Log
{
    private static Writer $writer;

    public static function init(Writer $writer): void
    {
        self::$writer = $writer;
    }

    /** Changes the lowest level written, for the rest of the process. */
    public static function setLevel(string $level): void
    {
        $levels = [Writer::DEBUG, Writer::INFO, Writer::WARNING, Writer::ERROR];
        $level = strtolower($level);
        // The writer reads an unknown level as warning, so a typo would hide what was asked for.
        if (!in_array($level, $levels, strict: true)) {
            throw new InvalidArgumentException('Log level must be one of ' . implode(', ', $levels));
        }
        self::$writer->level = $level;
    }

    /** @param array<string, mixed> $context */
    public static function debug(string $message, array $context = []): void
    {
        self::$writer->log(Writer::DEBUG, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function info(string $message, array $context = []): void
    {
        self::$writer->log(Writer::INFO, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        self::$writer->log(Writer::WARNING, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        self::$writer->log(Writer::ERROR, $message, $context);
    }
}
