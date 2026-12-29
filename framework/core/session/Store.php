<?php

declare(strict_types=1);

namespace core\session;

use core\config\dto\Session as SessionConfig;
use core\tools\Directory;
use RuntimeException;

final class Store
{
    private bool $started = false;

    public function __construct(
        private readonly SessionConfig $config,
    ) {
    }

    public function configure(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        ini_set(option: 'session.use_strict_mode', value: '1');
        ini_set(option: 'session.use_only_cookies', value: '1');
        // A cookie kept longer than the data behind it signs its visitor out at random: garbage
        // collection deletes session data idle for gc_maxlifetime, 24 minutes by default.
        if ($this->config->lifetime > (int)ini_get('session.gc_maxlifetime')) {
            ini_set(option: 'session.gc_maxlifetime', value: (string)$this->config->lifetime);
        }

        // Must be set before the session starts: PHP stamps these headers at start time.
        session_cache_limiter($this->config->cacheLimiter);

        if ($this->config->savePath !== '') {
            $path = $this->config->savePath;
            Directory::ensure($path, 0o700, 'Session: cannot create save path');
            if (!is_writable($path)) {
                throw new RuntimeException("Session: save path is not writable: {$path}");
            }
            session_save_path($path);
        }

        session_name($this->config->name);
        session_set_cookie_params([
            'lifetime' => $this->config->lifetime,
            'path' => $this->config->path,
            'domain' => $this->config->domain,
            // Secure-cookie policy is configured, never inferred from untrusted request headers.
            'secure' => $this->config->secure,
            'httponly' => $this->config->httpOnly,
            'samesite' => $this->config->sameSite,
        ]);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->ensureStarted();
        // A stored null is a value; only an absent key gets the default, matching has().
        return array_key_exists($key, $_SESSION) ? $_SESSION[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->ensureStarted();
        $_SESSION[$key] = $value;
    }

    public function has(string $key): bool
    {
        $this->ensureStarted();
        return array_key_exists($key, $_SESSION);
    }

    public function forget(string $key): void
    {
        $this->ensureStarted();
        unset($_SESSION[$key]);
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $this->ensureStarted();

        /** @var mixed $value */
        $value = array_key_exists($key, $_SESSION) ? $_SESSION[$key] : $default;
        unset($_SESSION[$key]);
        return $value;
    }

    public function regenerate(bool $deleteOld = true): void
    {
        $this->ensureStarted();
        // Its warning stops the request only where warnings are reported; a sign-in must never continue
        // under the ID the visitor arrived with.
        if (!session_regenerate_id($deleteOld)) {
            throw new RuntimeException('Session: a new session ID could not be issued');
        }
    }

    public function destroy(): void
    {
        // A session nothing has read yet, or one session_write_close() has closed, is still the visitor's
        // stored record: a logout has to open it to end it.
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->end((bool)ini_get('session.use_cookies'));
            return;
        }
        if ($this->started || $this->hasCookie()) {
            $this->openToEnd();
        }
    }

    /**
     * Under strict mode PHP gives a cookie naming no stored data a fresh ID and sends it: a second
     * Set-Cookie beside the deletion. So PHP sends no cookie of its own here, and is told the ID the
     * cookie names, since without cookies it would not read one; an ID outside PHP's own alphabet is
     * not passed on, and a fresh session is opened and ended instead.
     */
    private function openToEnd(): void
    {
        $this->assertStartable();
        $useCookies = (string)ini_get('session.use_cookies');
        /** @var mixed $cookie */
        $cookie = $_COOKIE[$this->config->name] ?? null;
        if (session_id() === '' && is_string($cookie) && preg_match('/^[A-Za-z0-9,-]{1,256}$/D', $cookie) === 1) {
            session_id($cookie);
        }
        ini_set(option: 'session.use_cookies', value: '0');
        try {
            $this->ensureStarted();
            $this->end((bool)$useCookies);
        } finally {
            // PHP refuses the change back while a session is still open.
            if (session_status() !== PHP_SESSION_ACTIVE) {
                ini_set(option: 'session.use_cookies', value: $useCookies);
            }
        }
    }

    private function end(bool $useCookies): void
    {
        $_SESSION = [];
        if ($useCookies) {
            $p = session_get_cookie_params();
            $name = ($name = session_name()) !== false ? $name : $this->config->name;
            setcookie(name: $name, value: '', expires_or_options: [
                'expires' => time() - 42_000,
                'path' => $p['path'],
                'domain' => $p['domain'],
                'secure' => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => $p['samesite'],
            ]);
        }
        try {
            $destroyed = session_destroy();
        } finally {
            // PHP has closed the session either way, its warning thrown included, so this object must not
            // still report one.
            $this->started = false;
        }
        if (!$destroyed) {
            throw new RuntimeException('Session: the stored session could not be destroyed');
        }
    }

    public function isStarted(): bool
    {
        return $this->started || session_status() === PHP_SESSION_ACTIVE;
    }

    public function hasCookie(): bool
    {
        // The configured name, not session_name(): configure() does not run on CLI, so the
        // runtime name can still be PHP's default while the cookie carries the configured one.
        /** @var mixed $cookie */
        $cookie = $_COOKIE[$this->config->name] ?? null;

        return is_string($cookie) && $cookie !== '';
    }

    /** PHP's status, not $started, decides: after session_write_close() the session is reopened, so writes are kept. */
    private function ensureStarted(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }
        $this->assertStartable();

        if (!session_start()) {
            throw new RuntimeException('Session: the session could not be started');
        }
        $this->started = true;
    }

    private function assertStartable(): void
    {
        if (PHP_SAPI === 'cli') {
            throw new RuntimeException('Session is not available in CLI context.');
        }

        $file = '';
        $line = 0;
        if (headers_sent($file, $line)) {
            throw new RuntimeException("Cannot start session: headers already sent in {$file}:{$line}.");
        }
    }
}
