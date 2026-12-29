<?php

declare(strict_types=1);

namespace extensions\http_client\curl;

use core\http\HeaderField;
use InvalidArgumentException;

final class Headers
{
    /** Kept across origins; a denylist of credential names always misses a scheme (x-auth, x-signature). */
    private const array CROSS_ORIGIN = ['accept', 'accept-encoding', 'accept-language', 'user-agent', 'cache-control', 'pragma'];

    /** Framing and connection headers, and any proxy-*, belong to cURL: a caller's value desyncs the body or retargets the request. */
    private const array RESERVED = ['host', 'content-length', 'transfer-encoding', 'connection', 'te', 'upgrade', 'expect'];

    /**
     * @return array<string, scalar>|null
     * @throws InvalidArgumentException naming the first header that cURL sets itself, or the operator's proxy,
     *     for an option that is not an array or has a numbered entry, and for a name that is not a token or
     *     a value that is not a scalar, is blank, or holds CR, LF or NUL
     */
    public static function normalize(mixed $headers): ?array
    {
        if ($headers === null) {
            return null;
        }
        // A numbered key is a whole header line, as cURL lists them, not a name. Skipping it would send the
        // request without that header, an Authorization included.
        if (!is_array($headers) || array_any(array_keys($headers), static fn(int|string $name): bool => is_int($name))) {
            throw new InvalidArgumentException('HTTP client headers rejected');
        }

        /** @var array<string, mixed> $headers */
        $reserved = array_find(array_keys($headers), self::reserved(...));
        if ($reserved !== null) {
            throw new InvalidArgumentException("Request header '{$reserved}' is set by the transport and cannot be supplied.");
        }

        // A token file's trailing newline must refuse the call, not silently drop Authorization.
        // Never repeat the value: it may be a credential.
        $name = array_find_key($headers, static fn(mixed $value, int|string $name): bool => !HeaderField::isName((string)$name));
        if ($name !== null) {
            throw new InvalidArgumentException('HTTP client header name rejected');
        }
        $name = array_find_key($headers, static fn(mixed $value): bool => !is_scalar($value) || trim((string)$value) === '' || !HeaderField::isValue((string)$value));
        if ($name !== null) {
            throw new InvalidArgumentException("HTTP client header '{$name}' value rejected");
        }
        /** @var array<string, scalar> $headers checked above: every name a token, every value a scalar */

        return $headers === [] ? null : $headers;
    }

    /** Only a valid name can be reserved: any other is refused after this check. */
    private static function reserved(string $name): bool
    {
        $lower = strtolower($name);

        return HeaderField::isName($name)
            && (in_array($lower, self::RESERVED, strict: true) || str_starts_with($lower, 'proxy-'));
    }

    /**
     * @param array<string, scalar>|null $headers
     * @return array<string, scalar>|null
     */
    public static function forOtherOrigin(?array $headers): ?array
    {
        if ($headers === null) {
            return null;
        }

        $kept = [];
        foreach ($headers as $name => $value) {
            if (in_array(strtolower($name), self::CROSS_ORIGIN, strict: true)) {
                $kept[$name] = $value;
            }
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * @param array<string, scalar>|null $headers
     * @return list<string>
     */
    public static function request(?array $headers): array
    {
        $prepared = [];

        foreach ($headers ?? [] as $key => $value) {
            $prepared[] = $key . ': ' . (string)$value;
        }

        return $prepared;
    }

    /** @param array<string, string|list<string>> $responseHeaders */
    public static function response(array &$responseHeaders): callable
    {
        return static function ($curl, string $header) use (&$responseHeaders): int {
            $length = strlen($header);
            $header = trim($header);

            if (str_starts_with($header, 'HTTP/')) {
                $responseHeaders = [];
                return $length;
            }

            if ($header === '' || !str_contains($header, ':')) {
                return $length;
            }

            [$name, $value] = explode(separator: ':', string: $header, limit: 2);
            $name = strtolower(trim($name));
            $value = trim($value);

            if (!array_key_exists($name, $responseHeaders)) {
                $responseHeaders[$name] = $value;
                return $length;
            }

            $responseHeaders[$name] = is_array($responseHeaders[$name])
                ? [...$responseHeaders[$name], $value]
                : [$responseHeaders[$name], $value];

            return $length;
        };
    }
}
