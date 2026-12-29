<?php

declare(strict_types=1);

namespace core\db;

use core\config\dto\Database;
use PDO;
use PDOException;
use Pdo\Mysql;
use RuntimeException;
use Throwable;

final class Connector
{
    /**
     * Repeated rather than retried for connect_timeout seconds: with the database down, every optional
     * reader of one request (translation, seo, registry, the error log) would otherwise wait
     * connect_timeout in turn. After that the next call tries again, so a long-running CLI job recovers.
     */
    private ?Throwable $failure = null;
    private float $retryAt = 0.0;

    public function __construct(
        private readonly Database $config,
    ) {
    }

    public function open(): PDO
    {
        if ($this->failure !== null && hrtime(true) / 1_000_000_000 < $this->retryAt) {
            throw self::repeat($this->failure);
        }
        try {
            $pdo = $this->openOnce();
        } catch (Throwable $e) {
            $this->failure = $e;
            $this->retryAt = hrtime(true) / 1_000_000_000 + $this->config->connectTimeout;
            throw $e;
        }
        $this->failure = null;
        return $pdo;
    }

    /**
     * A new exception each time, never the remembered one: PHP chains an exception that is in flight
     * onto the one thrown, so throwing the same object from a finally block would collect it.
     */
    private static function repeat(Throwable $failure): Throwable
    {
        $code = $failure->getCode();
        $code = is_int($code) ? $code : 0;
        if (!$failure instanceof PDOException) {
            return new RuntimeException($failure->getMessage(), $code);
        }
        $repeated = new PDOException($failure->getMessage(), $code);
        $repeated->errorInfo = $failure->errorInfo;
        return $repeated;
    }

    private function openOnce(): PDO
    {
        if ($this->config->driver !== 'mysql') {
            return $this->connect();
        }

        // mysqlnd copies this ini at connection creation; PDO has no equivalent read-timeout attribute.
        $previous = ini_set('mysqlnd.net_read_timeout', (string)$this->config->readTimeout);
        try {
            return $this->connect();
        } finally {
            if ($previous !== false) {
                ini_set('mysqlnd.net_read_timeout', $previous);
            }
        }
    }

    private function connect(): PDO
    {
        return new PDO(
            dsn: $this->dsn(),
            username: $this->needsAuth() ? $this->config->username : null,
            password: $this->needsAuth() ? $this->config->password : null,
            options: $this->pdoOptions(),
        );
    }

    /** @return array<int, mixed> */
    private function tlsOptions(): array
    {
        $ssl = $this->config->ssl;
        if (!$ssl->enabled()) {
            return [];
        }

        $options = [Mysql::ATTR_SSL_VERIFY_SERVER_CERT => $ssl->verifyServerCert];

        if ($ssl->ca !== '') {
            $options[Mysql::ATTR_SSL_CA] = $ssl->ca;
        }
        if ($ssl->cert !== '') {
            $options[Mysql::ATTR_SSL_CERT] = $ssl->cert;
            $options[Mysql::ATTR_SSL_KEY] = $ssl->key;
        }

        return $options;
    }

    /**
     * @return array<int, mixed>
     */
    private function pdoOptions(): array
    {
        $defaults = [
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];
        $initCommandAttr = null;

        if ($this->config->driver === 'mysql') {
            // Db::update() returns matched rows, including unchanged values.
            $defaults[Mysql::ATTR_FOUND_ROWS] = true;
            $defaults[PDO::ATTR_TIMEOUT] = $this->config->connectTimeout;
            $defaults += $this->tlsOptions();

            $initCommandAttr = Mysql::ATTR_INIT_COMMAND;
        }

        /** @var array<int, mixed> $options */
        $options = $this->config->options + $defaults;
        if ($initCommandAttr !== null) {
            // Reserve the init command for the UTC session pin.
            if (array_key_exists($initCommandAttr, $this->config->options)) {
                throw new RuntimeException(
                    'Config: database.options must not set the MySQL init command; it is reserved for '
                    . "pinning the session to UTC (SET time_zone = '+00:00').",
                );
            }

            $options[$initCommandAttr] = "SET time_zone = '+00:00'";
        }
        // Last, so the options of a Database built in code cannot weaken either of them.
        $options[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;
        $options[PDO::ATTR_EMULATE_PREPARES] = false;

        return $options;
    }

    private function dsn(): string
    {
        $c = $this->config;

        if ($c->driver === 'sqlite') {
            return 'sqlite:' . $c->database;
        }

        return sprintf(
            '%s:host=%s;port=%d;dbname=%s;charset=%s',
            $c->driver,
            $c->hostname,
            $c->port,
            $c->database,
            $c->charset,
        );
    }

    private function needsAuth(): bool
    {
        return $this->config->driver !== 'sqlite';
    }
}
