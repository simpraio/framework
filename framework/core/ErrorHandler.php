<?php

declare(strict_types=1);

namespace core;

use core\error\Causes;
use core\error\Deprecations;
use core\error\Page;
use core\error\SecurityHeaders;
use core\http\HttpException;
use core\http\Url;
use core\log\NativeLog;
use core\log\Secrets;
use core\log\Writer;
use core\tools\Assets;
use ErrorException;
use Throwable;

final class ErrorHandler
{
    private static bool $debug = true;
    private static ?Writer $log = null;
    private static ?View $view = null;
    private static ?Assets $assets = null;
    private static bool $rendering = false;
    /** Set by the first register(): a process that boots again would otherwise run the handler once per boot. */
    private static ?true $shutdownRegistered = null;
    /** Freed at shutdown, so a request that used up its memory limit can still log and show the error. */
    private static string $reservedMemory = '';

    /** @var list<callable(Throwable): void> */
    private static array $sinks = [];

    /** Register an additional error sink. File logging remains the primary path; sinks are best-effort. */
    public static function onLog(callable $sink): void
    {
        self::$sinks[] = $sink;
    }

    /** `$assets` lets error.html version the files project.error_assets names (core\error\Page). */
    public static function register(bool $debug, Writer $log, View $view, ?Assets $assets = null): void
    {
        self::$debug = $debug;
        self::$log = $log;
        self::$view = $view;
        self::$assets = $assets;

        error_reporting(E_ALL);
        ini_set(option: 'display_errors', value: '0');
        // Traces are logged and shown in debug pages, and call arguments carry request data and
        // credentials; #[SensitiveParameter] covers only the parameters someone remembered to mark.
        ini_set(option: 'zend.exception_ignore_args', value: '1');

        // A process that boots again starts over: the sinks belong to the extensions of this boot.
        self::$sinks = [];

        set_error_handler(self::onError(...));
        set_exception_handler(self::onException(...));
        self::$shutdownRegistered ??= self::registerShutdown();
    }

    /** Over twice what the debug page and its log line take. */
    private const int RESERVED_BYTES = 262_144;

    /** Recorded and stepped over; everything else in the mask stops the request. */
    private const int TOLERATED = E_DEPRECATED | E_USER_DEPRECATED;

    /** @throws ErrorException */
    private static function onError(int $severity, string $message, string $file, int $line): bool
    {
        if ((error_reporting() & $severity) === 0) {
            return false;
        }

        if (($severity & self::TOLERATED) !== 0) {
            Deprecations::record(self::$log, $message, $file, $line);
            return true;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    private static function onException(Throwable $e): void
    {
        if (self::$rendering) {
            self::report('ErrorHandler re-entry: ' . self::describe($e));
            return;
        }

        self::$rendering = true;
        try {
            self::respond($e, self::statusOf($e));
        } finally {
            self::$rendering = false;
        }
    }

    private static function registerShutdown(): true
    {
        self::$reservedMemory = str_repeat("\0", times: self::RESERVED_BYTES);
        register_shutdown_function(self::onShutdown(...));
        return true;
    }

    private static function onShutdown(): void
    {
        self::$reservedMemory = '';
        $err = error_get_last();
        if ($err === null || !self::isFatal($err['type'])) {
            return;
        }

        self::onException(
            new ErrorException($err['message'], 0, $err['type'], $err['file'], $err['line'])
        );
    }

    private static function respond(Throwable $e, int $status): void
    {
        // A random source that fails must not lose the error it was asked to label.
        try {
            $reference = strtoupper(bin2hex(random_bytes(4)));
        } catch (Throwable) {
            $reference = 'UNAVAILABLE';
        }
        if ($status >= 500) {
            self::log($e, $reference);
        }
        if ($status === 401 || $status === 403) {
            self::logDenial($status);
        }

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, self::page()->text($e) . PHP_EOL);
            exit(1);
        }

        if (!headers_sent()) {
            // Not http_response_code(): from PHP 8.5 it warns, and sets nothing, once a status line was
            // sent through header(), or by PHP itself for a fatal error. This replaces that line.
            header('Content-Type: text/html; charset=UTF-8', response_code: $status);
            SecurityHeaders::emit(self::$debug, $status);
        }

        echo self::page()->html($e, $status, $reference);
    }

    /**
     * Audit 401/403 without allowing logging failures to alter the response.
     */
    private static function logDenial(int $status): void
    {
        if (self::$log === null) {
            return;
        }

        try {
            /** @var mixed $requestUri */
            $requestUri = $_SERVER['REQUEST_URI'] ?? null;
            $target = is_string($requestUri) ? substr(string: $requestUri, offset: 0, length: 2_048) : '';
            // A target of any other form, such as http://user:secret@host/x, is logged by its
            // parsed path alone, so credentials in it never reach the log.
            $path = Url::isLocal($target) ? Url::path($target) : (Url::parse($target)->path ?? '/');

            self::$log->log(Writer::WARNING, "Access denied ({$status})", [
                'method' => substr(string: self::serverValue('REQUEST_METHOD'), offset: 0, length: 16),
                // Exclude query credentials and bound the untrusted path against log amplification.
                'path' => substr(
                    string: $path,
                    offset: 0,
                    length: 512,
                ),
                'ip' => substr(string: self::serverValue('REMOTE_ADDR'), offset: 0, length: 45),
            ]);
        } catch (Throwable $writeFailure) {
            self::report('ErrorHandler: denial log write failed: ' . $writeFailure->getMessage());
        }
    }

    private static function serverValue(string $key): string
    {
        /** @var mixed $value */
        $value = $_SERVER[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    private static function statusOf(Throwable $e): int
    {
        return $e instanceof HttpException ? $e->status : 500;
    }

    private static function isFatal(int $type): bool
    {
        return ($type & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR)) !== 0;
    }

    public static function describe(Throwable $e): string
    {
        return $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
    }

    private static function log(Throwable $e, string $reference): void
    {
        if (self::$log === null) {
            return;
        }

        $context = [
            'reference' => $reference,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ];
        $context += Causes::context($e, limit: 5);

        try {
            self::$log->log(Writer::ERROR, $e::class . ': ' . $e->getMessage(), $context);
        } catch (Throwable $writeFailure) {
            self::report('ErrorHandler: log write failed: ' . $writeFailure->getMessage());
            self::report(self::describe($e) . " (reference {$reference})");
        }

        foreach (self::$sinks as $sink) {
            try {
                $sink($e);
            } catch (Throwable $sinkFailure) {
                self::report('ErrorHandler: sink failed: ' . $sinkFailure->getMessage());
            }
        }
    }

    private static function report(string $line): void
    {
        error_log(NativeLog::line($line) ?? 'ErrorHandler: ' . Secrets::UNCOLLECTED);
    }

    private static function page(): Page
    {
        return new Page(self::$debug, self::$view, self::$assets);
    }
}
