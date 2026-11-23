<?php

declare(strict_types=1);

namespace extensions\http_client\curl;

use CURLFile;
use CURLStringFile;
use InvalidArgumentException;
use Throwable;

final class Body
{
    /**
     * A form or a string is all the client sends; anything else would be framed as an empty body, or reach cURL.
     * A raw array is handed to cURL as multipart fields, so each value must be a field or a file cURL can send.
     * A form is encoded by http_build_query(), which would send an object's properties - a CURLFile's server
     * path among them - so it holds no object at any depth.
     *
     * @return string|array<array-key, mixed>|null
     */
    public static function normalize(mixed $data, bool $raw): string|array|null
    {
        if ($data !== null && !is_string($data) && !is_array($data)) {
            throw new InvalidArgumentException('HTTP client data rejected');
        }

        if ($raw && is_array($data)) {
            /** @var mixed $field */
            foreach ($data as $field) {
                if ($field !== null && !is_scalar($field) && !$field instanceof CURLFile && !$field instanceof CURLStringFile) {
                    throw new InvalidArgumentException('HTTP client data rejected');
                }
            }
        } elseif (is_array($data)) {
            self::validateForm($data);
        }

        return $data;
    }

    /** @param array<array-key, mixed> $fields */
    private static function validateForm(array $fields): void
    {
        // The walker takes its array by reference; a value parameter leaves the caller's array as given.
        try {
            array_walk_recursive($fields, static function (mixed $field): void {
                if (is_object($field)) {
                    throw new InvalidArgumentException('HTTP client data rejected');
                }
            });
        } catch (Throwable $e) {
            // A cyclic array makes the walker throw before it can validate every field.
            throw new InvalidArgumentException('HTTP client data rejected', previous: $e);
        }
    }

    public static function hasData(mixed $data): bool
    {
        return $data !== null && $data !== [] && $data !== '';
    }

    /** @return array<int, mixed> */
    public static function options(RequestOptions $options): array
    {
        // raw only says how data is sent, so without data a raw request is framed like any other.
        if (!self::hasData($options->data)) {
            // Without it cURL sends a bodiless POST chunked and a PUT or PATCH with no length at all.
            return in_array($options->method, ['POST', 'PUT', 'PATCH'], strict: true) ? [CURLOPT_POSTFIELDS => ''] : [];
        }

        $curl = [
            CURLOPT_POSTFIELDS => $options->raw || !is_array($options->data)
                ? $options->data
                : http_build_query($options->data),
        ];

        // CURLOPT_POSTFIELDS selects POST unless the requested method is set explicitly.
        if ($options->method !== 'POST') {
            $curl[CURLOPT_CUSTOMREQUEST] = $options->method;
        }

        return $curl;
    }
}
