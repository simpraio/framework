<?php

declare(strict_types=1);

namespace core\http;

use core\Log;
use core\tools\Silently;
use InvalidArgumentException;
use Throwable;

final class Response
{
    /**
     * Include targeted CDN/proxy policies: they can override an otherwise private Cache-Control.
     */
    public const array SHARED_CACHE_HEADERS = [
        'cache-control',
        'cdn-cache-control',
        'cloudflare-cdn-cache-control',
        'surrogate-control',
        'edge-control',
        'x-accel-expires',
        'expires',
    ];

    /** @var array<string, string> */
    private array $headers = [];

    /** @var list<array{name: string, value: string, options: array<string, mixed>}> */
    public private(set) array $cookies = [];

    public function __construct(
        private(set) string $body = '',
        private(set) int $status = 200,
        string $contentType = 'text/html; charset=UTF-8',
    ) {
        self::checkStatus($status);
        $this->headers['Content-Type'] = self::sanitizeHeaderValue($contentType);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($body, $status, 'text/plain; charset=UTF-8');
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, 'text/html; charset=UTF-8');
    }

    /** @throws \JsonException for data JSON cannot carry, such as invalid UTF-8 or a non-finite float */
    public static function json(mixed $data, int $status = 200): self
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return new self($encoded, $status, 'application/json; charset=UTF-8');
    }

    public static function redirect(string $location, int $status = 302): self
    {
        if (!Url::isLocal($location)) {
            throw new InvalidArgumentException('Unsafe redirect target: ' . $location);
        }
        $r = new self('', $status);
        $r->headers['Location'] = self::sanitizeHeaderValue($location);
        return $r;
    }

    public static function noContent(): self
    {
        return new self('', 204);
    }

    /**
     * Do not share request-specific refusals or transient errors. Only 404/410 may use page cache policy;
     * visitor-bound responses are excluded separately, regardless of status.
     */
    public static function isUncacheableError(int $status): bool
    {
        return $status >= 400 && $status !== 404 && $status !== 410;
    }

    /**
     * Include sessions already closed or destroyed, and cookies emitted outside Response.
     */
    public static function isVisitorBound(): bool
    {
        return ($_SESSION ?? null) !== null
            // Servers may populate empty auth fields without credentials; an empty Basic user can still have a password.
            || array_any(
                ['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST',
                    'REMOTE_USER', 'REDIRECT_REMOTE_USER'],
                static fn(string $key): bool => ($_SERVER[$key] ?? '') !== '',
            )
            || array_any(headers_list(), static fn(string $line): bool => stripos($line, needle: 'set-cookie:') === 0);
    }

    public function removeHeader(string $name): self
    {
        unset($this->headers[$this->normalizeHeader($name)]);
        return $this;
    }

    public function status(int $status): self
    {
        self::checkStatus($status);
        $this->status = $status;
        return $this;
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$this->normalizeHeader(self::sanitizeHeaderName($name))] = self::sanitizeHeaderValue($value);
        return $this;
    }

    private static function sanitizeHeaderName(string $name): string
    {
        if (!HeaderField::isName($name)) {
            throw new InvalidArgumentException('Header name is invalid');
        }

        return $name;
    }

    /** PHP sends 0 as 200, drops the body of a four-digit status and sends nothing for one below 100. */
    private static function checkStatus(int $status): void
    {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException("Response status must be 100-599, got {$status}");
        }
    }

    private static function sanitizeHeaderValue(string $value): string
    {
        if (!HeaderField::isValue($value)) {
            throw new InvalidArgumentException('Header value contains CR, LF, or NUL');
        }
        return $value;
    }

    public function getHeader(string $name): ?string
    {
        return $this->headers[$this->normalizeHeader($name)] ?? null;
    }

    public function body(string $body): self
    {
        $this->body = $body;
        return $this;
    }

    /** @param array<string, mixed> $options */
    public function cookie(string $name, string $value, array $options = []): self
    {
        CookieRules::check($name, $options);
        $this->cookies[] = ['name' => $name, 'value' => $value, 'options' => $options];
        return $this;
    }

    public function clearCookie(string $name, string $path = '/', string $domain = ''): self
    {
        $options = ['expires' => time() - 42_000, 'path' => $path, 'domain' => $domain];
        // Browsers ignore a prefixed cookie set without Secure, the expired one that would clear it included.
        $lower = strtolower($name);
        if (str_starts_with($lower, '__host-') || str_starts_with($lower, '__secure-')) {
            $options['secure'] = true;
        }

        CookieRules::check($name, $options);
        $this->cookies[] = ['name' => $name, 'value' => '', 'options' => $options];
        return $this;
    }

    public function send(): void
    {
        $file = '';
        $line = 0;
        if (headers_sent($file, $line)) {
            // The body can still go out; the status, the headers (CSP, no-store) and the cookies cannot.
            try {
                Log::warning('Response: headers already sent, so the status, headers and cookies were dropped', [
                    'output_started' => "{$file}:{$line}",
                ]);
            } catch (Throwable) {
                error_log('Response: headers already sent, so the status, headers and cookies were dropped');
            }
            echo $this->body;
            return;
        }

        // PHP 8.5 warns here once the application sent a status line through header(). Which of the two
        // the client sees depends on the web server, so a controller sets its status on the Response.
        Silently::call(fn(): int|bool => http_response_code($this->status));

        foreach ($this->headers as $name => $value) {
            // Replacing a Set-Cookie would drop every cookie sent before it, the session's among them.
            header("{$name}: {$value}", replace: $name !== 'Set-Cookie');
        }

        foreach ($this->cookies as $cookie) {
            setcookie($cookie['name'], $cookie['value'], $cookie['options']);
        }

        echo in_array($this->status, [204, 205, 304], strict: true) ? '' : $this->body;
    }

    private function normalizeHeader(string $name): string
    {
        $parts = explode('-', strtolower($name));
        foreach ($parts as $i => $p) {
            $parts[$i] = ucfirst($p);
        }
        return implode('-', $parts);
    }
}
