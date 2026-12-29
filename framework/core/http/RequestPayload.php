<?php

declare(strict_types=1);

namespace core\http;

use core\config\Config;
use JsonException;

final class RequestPayload
{
    /** application/json or a +json type, by the media type alone: parameters are not part of it. */
    public static function isJson(?string $contentType): bool
    {
        $mediaType = HeaderField::mediaType($contentType);

        return $mediaType === 'application/json'
            || (str_starts_with($mediaType, 'application/') && str_ends_with($mediaType, '+json'));
    }

    /** @return array<array-key, mixed> */
    public static function json(string $rawBody): array
    {
        if ($rawBody === '') {
            return [];
        }

        try {
            // Limit JSON nesting depth to avoid cheap decode-time DoS payloads.
            /** @var mixed $decoded */
            $decoded = json_decode($rawBody, associative: true, depth: Config::project()->maxJsonDepth, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'Malformed JSON body');
        }

        return self::array($decoded);
    }

    /** @return array<array-key, mixed> */
    private static function array(mixed $decoded): array
    {
        if (!is_array($decoded)) {
            throw new HttpException(400, 'Malformed JSON body');
        }

        return $decoded;
    }
}
