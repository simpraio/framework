<?php

declare(strict_types=1);

namespace extensions\mail\transport\smtp;

use core\tools\Silently;
use RuntimeException;
use SensitiveParameter;

final class Connection
{
    /** The floor of both ways into TLS: the ssl:// handshake takes it from the context, STARTTLS as its argument. */
    private const int TLS_CRYPTO_METHOD = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    private const array TLS_CONTEXT = [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'allow_self_signed' => false,
        'crypto_method' => self::TLS_CRYPTO_METHOD,
    ];

    private mixed $socket;

    private function __construct(
        private readonly int $timeout,
        mixed $socket,
    ) {
        $this->socket = $socket;
    }

    public static function open(Config $config): self
    {
        $errno = 0;
        $error = '';
        // STARTTLS starts on plain TCP, so certificate verification needs an explicit peer name.
        $context = stream_context_create(['ssl' => [...self::TLS_CONTEXT, 'peer_name' => $config->host]]);
        $warning = null;
        // Implicit TLS failures may leave $error empty; retain the warning as a diagnostic, not an ErrorException.
        $socket = self::keepingFirstWarning($warning, static function () use ($config, $context, &$errno, &$error): mixed {
            return stream_socket_client(
                address: $config->address(),
                error_code: $errno,
                error_message: $error,
                timeout: $config->timeout,
                context: $context,
            );
        });

        if (!is_resource($socket)) {
            $error = is_string($error) ? trim($error) : '';
            $detail = trim(self::singleLine($error !== '' ? $error : $warning ?? '') ?? '');
            throw new RuntimeException('SMTP_CONNECT_FAILED' . ($detail === '' ? '' : ': ' . $detail));
        }

        stream_set_timeout($socket, $config->timeout);

        return new self($config->timeout, $socket);
    }

    /**
     * Suppress write warnings and trace arguments: SMTP data can contain credentials.
     */
    public function write(#[SensitiveParameter] string $data): void
    {
        $socket = $this->stream();

        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $result = Silently::call(static fn(): int|false => fwrite($socket, substr($data, $written)));

            if ($result === false || $result === 0) {
                throw new RuntimeException('SMTP_WRITE_FAILED');
            }

            $written += $result;
        }
    }

    /** The socket is non-blocking while Reply reads, so the timeout can bound the whole reply. */
    public function read(): string
    {
        $socket = $this->stream();

        if (!stream_set_blocking($socket, enable: false)) {
            throw new RuntimeException('SMTP_READ_FAILED');
        }

        try {
            return Reply::read($socket, $this->timeout);
        } finally {
            stream_set_blocking($socket, enable: true);
        }
    }

    public function enableTls(): void
    {
        $socket = $this->stream();

        // Bytes already buffered arrived in plaintext; read after the handshake, they would pass
        // for the server's protected reply (STARTTLS response injection).
        if (stream_get_meta_data($socket)['unread_bytes'] > 0) {
            throw new RuntimeException('SMTP_TLS_FAILED: unread plaintext after STARTTLS reply');
        }

        $reason = null;
        $upgraded = self::keepingFirstWarning($reason, static fn(): bool|int => stream_socket_enable_crypto(
            $socket,
            enable: true,
            crypto_method: self::TLS_CRYPTO_METHOD,
        ));

        if ($upgraded !== true) {
            $reason ??= (stream_get_meta_data($socket)['timed_out'] ?? false) ? 'TLS handshake timed out' : 'TLS handshake did not complete';
            throw new RuntimeException('SMTP_TLS_FAILED: ' . (self::singleLine($reason) ?? 'TLS handshake failed'));
        }

        stream_set_timeout($socket, $this->timeout);
    }

    /**
     * Only for connecting and the handshake: their warnings carry the TLS diagnostic, never SMTP
     * commands or credentials. The request's handler is restored even when $operation throws.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function keepingFirstWarning(?string &$warning, callable $operation): mixed
    {
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning ??= $message;
            return true;
        });
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /** Bounded and on one line, so a diagnostic cannot flood or forge a log entry. */
    private static function singleLine(string $reason): ?string
    {
        return preg_replace('/[\x00-\x1F\x7F]+/', replacement: ' ', subject: substr($reason, offset: 0, length: 512));
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            $socket = $this->socket;
            $this->socket = null;
            // A close warning must not fail delivery already accepted by the server.
            Silently::call(static fn(): bool => fclose($socket));
        }
    }

    /** @return resource */
    private function stream(): mixed
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('SMTP_NOT_CONNECTED');
        }

        return $this->socket;
    }
}
