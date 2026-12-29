<?php

declare(strict_types=1);

namespace core\tools;

use core\config\Config;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class Format
{
    private static ?DateTimeZone $timezone = null;

    /** The name as configured: DateTimeZone::getName() canonicalises it ('utc' reads 'UTC'), so it cannot be the key. */
    private static ?string $timezoneName = null;

    public static function datetime(?float $timestamp = null, string $format = 'Y-m-d H:i:s.u'): string
    {
        // '@' and not 'U.u': that one adds the fraction to the whole seconds, so -1.5 would read as -0.5.
        try {
            $datetime = new DateTimeImmutable(sprintf('@%.6F', $timestamp ?? microtime(true)));
        } catch (DateMalformedStringException $e) {
            throw new InvalidArgumentException('INVALID_TIMESTAMP', previous: $e);
        }

        $timezone = Config::project()->timezone;
        if (self::$timezone === null || self::$timezoneName !== $timezone) {
            self::$timezone = new DateTimeZone($timezone);
            self::$timezoneName = $timezone;
        }

        return $datetime->setTimezone(self::$timezone)->format($format);
    }

    public static function slug(string $text): string
    {
        $text = self::lowercase(self::ascii(strip_tags(trim($text))));
        $text = str_replace(['\'', '`', "\xc2\xb4", '^', '~'], replace: '', subject: $text);

        return trim(
            string: preg_replace(pattern: '/[^a-z0-9]+/', replacement: '-', subject: $text) ?? '',
            characters: '-'
        );
    }

    public static function ascii(string $text): string
    {
        if (function_exists('iconv')) {
            // Invalid UTF-8 becomes mbstring's substitute character: iconv would give up on the whole text over it. Silently still
            // guards the notice iconv raises for anything it cannot read, which the error handler would throw.
            $normalized = Silently::call(static fn(): string|false => iconv(
                from_encoding: 'UTF-8',
                to_encoding: 'ASCII//TRANSLIT//IGNORE',
                string: mb_scrub($text, encoding: 'UTF-8'),
            ));

            if ($normalized !== false && $normalized !== '') {
                return $normalized;
            }
        }

        return $text;
    }

    public static function uppercase(string $text): string
    {
        return mb_strtoupper($text, encoding: 'UTF-8');
    }

    public static function lowercase(string $text): string
    {
        return mb_strtolower($text, encoding: 'UTF-8');
    }

    public static function template(string $text, array $data = []): string
    {
        if ($data === []) {
            return $text;
        }

        $replacements = [];
        foreach (array_keys($data) as $key) {
            /** @var mixed $value */
            $value = $data[$key];
            $replacements['{' . strtoupper((string)$key) . '}'] = (string)$value;
        }

        return strtr($text, $replacements);
    }

    public static function escape(mixed $value, bool $trim = true): string
    {
        $string = (string)$value;

        // Braces too: escaped text reaches a page through rawTokens() as well, and a page is searched
        // for {TOKEN} and block markers again after it is filled.
        return str_replace(
            search: ['{', '}'],
            replace: ['&#123;', '&#125;'],
            subject: htmlspecialchars(
                string: $trim ? trim($string) : $string,
                flags: ENT_QUOTES | ENT_SUBSTITUTE,
                encoding: 'UTF-8',
            ),
        );
    }
}
