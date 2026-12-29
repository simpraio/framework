<?php

declare(strict_types=1);

namespace extensions\http_client\curl;

use InvalidArgumentException;

final class RequestOptions
{
    public string $method;
    /** @var string|array<array-key, mixed>|null */
    public string|array|null $data;
    /** @var array<string, scalar>|null */
    public ?array $headers;
    public ?string $cookies;
    public bool $raw;
    public ?int $timeout;
    public ?int $connectTimeout;
    public bool $followRedirects;

    /** @param array<array-key, mixed> $options */
    public function __construct(array $options)
    {
        Options::refuseUnknown($options);
        $this->raw = self::switch($options['raw'] ?? null, 'raw', false);
        $this->data = Body::normalize($options['data'] ?? null, $this->raw);
        $this->method = Method::normalize($options['method'] ?? null, Body::hasData($this->data));
        $this->headers = Headers::normalize($options['headers'] ?? null);
        $this->cookies = self::cookies($options['cookies'] ?? null);
        $this->timeout = Options::seconds($options['timeout'] ?? null, 'timeout');
        $this->connectTimeout = Options::seconds($options['connect_timeout'] ?? null, 'connect_timeout');
        $this->followRedirects = self::switch($options['follow_redirects'] ?? null, 'follow_redirects', true);
    }

    /** Only a boolean, or null for the default: converted to one, 'no' would switch the option on. */
    private static function switch(mixed $value, string $option, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        if (!is_bool($value)) {
            throw new InvalidArgumentException("HTTP client {$option} rejected");
        }

        return $value;
    }

    /** Whether anything goes out as a body, however the verb is spelled. */
    public function hasBody(): bool
    {
        return Body::hasData($this->data);
    }

    public function forRedirect(int $status, bool $sameOrigin = true): self
    {
        // A body bound for another origin is dropped whatever the status: it was written for the first one.
        $dropBody = $status === 303
            || ($this->method === 'POST' && ($status === 301 || $status === 302))
            || (!$sameOrigin && Body::hasData($this->data));

        return new self([
            // A HEAD asks for no body back, so dropping its data leaves it a HEAD.
            'method' => $dropBody && $this->method !== 'HEAD' ? 'GET' : $this->method,
            'data' => $dropBody ? null : $this->data,
            'headers' => $sameOrigin ? $this->headers : Headers::forOtherOrigin($this->headers),
            'cookies' => $sameOrigin ? $this->cookies : null,
            'raw' => $dropBody ? false : $this->raw,
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
            'follow_redirects' => $this->followRedirects,
        ]);
    }

    private static function cookies(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Refused, not dropped: the request would go out without its jar.
        if (!is_string($value)) {
            throw new InvalidArgumentException('HTTP client cookies rejected');
        }

        // Before trim(), which strips a NUL at either end. Path checks report false for one, and cURL throws a ValueError.
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException('HTTP client cookies rejected');
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
