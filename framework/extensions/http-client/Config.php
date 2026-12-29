<?php

declare(strict_types=1);

namespace extensions\http_client;

use core\config\Cast;
use core\config\Egress;
use core\config\Map;
use RuntimeException;

final readonly class Config
{
    public const string NAME = 'http-client';

    /**
     * Explicit operator acknowledgment required before verify_tls=false is accepted.
     */
    public const string TLS_INSECURE_ACK = 'I_ACCEPT_INSECURE_TLS';

    private const array DEFAULT_PROTOCOLS = ['http', 'https'];

    /** @param list<string> $allowedProtocols */
    public function __construct(
        public bool $enabled,
        public int $retries,
        public int $retryDelay,
        public int $timeout,
        public int $connectTimeout,
        public bool $verifyTls,
        public int $maxResponseBytes,
        public ?string $proxy,
        public ?string $cookieJarDir,
        public array $allowedProtocols,
        public Egress $egress,
    ) {}

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $cookieJarDir = Cast::string($raw['cookie_jar_dir'] ?? null, 'extensions.http-client.cookie_jar_dir');
        $cookieJarDir = $cookieJarDir !== '' ? $cookieJarDir : null;

        // Operator-only outbound proxy. Never sourced from per-request options (egress bypass).
        $proxy = Cast::trimmedString($raw['proxy'] ?? null, 'extensions.http-client.proxy');
        $proxy = $proxy !== '' ? $proxy : null;

        $verifyTls = Cast::bool($raw['verify_tls'] ?? null, 'extensions.http-client.verify_tls', true);
        if (
            !$verifyTls
            && Cast::trimmedString($raw['tls_insecure_acknowledged'] ?? null, 'extensions.http-client.tls_insecure_acknowledged') !== self::TLS_INSECURE_ACK
        ) {
            throw new RuntimeException(
                'extensions.http-client.verify_tls=false disables TLS peer AND host verification for '
                . 'every outbound HTTP request (MITM-able). It is refused unless you ALSO set '
                . 'extensions.http-client.tls_insecure_acknowledged="' . self::TLS_INSECURE_ACK . '". '
                . 'Never do this in production — provide a CA bundle for self-signed/internal hosts instead.'
            );
        }

        $enabled = Cast::bool($raw['enabled'] ?? null, 'extensions.http-client.enabled', false);
        $egress = Egress::fromArray(Map::section($raw, 'egress'));

        // Proxy-side DNS cannot honor the application's validated-address pins.
        if ($enabled && $proxy !== null && $egress->enabled && $egress->blockPrivateIps) {
            throw new RuntimeException(
                'extensions.http-client.proxy is set while extensions.http-client.egress.'
                . 'block_private_ips is enabled. The proxy resolves the destination hostname itself, '
                . 'so the addresses validated here are not the ones connected to and the private-IP '
                . 'check cannot be enforced. Set extensions.http-client.egress.block_private_ips to false to state that the '
                . 'trusted proxy owns that policy, or remove the proxy to keep enforcement here.'
            );
        }

        return new self(
            enabled: $enabled,
            retries: Cast::atLeast($raw['retries'] ?? null, 'extensions.http-client.retries', minimum: 0, default: 5),
            retryDelay: Cast::atLeast($raw['retry_delay'] ?? null, 'extensions.http-client.retry_delay', minimum: 0, default: 1),
            timeout: Cast::atLeast($raw['timeout'] ?? null, 'extensions.http-client.timeout', minimum: 1, default: 60),
            connectTimeout: Cast::atLeast($raw['connect_timeout'] ?? null, 'extensions.http-client.connect_timeout', minimum: 1, default: 10),
            verifyTls: $verifyTls,
            maxResponseBytes: Cast::atLeast($raw['max_response_bytes'] ?? null, 'extensions.http-client.max_response_bytes', minimum: 1, default: 10_485_760),
            proxy: $proxy,
            cookieJarDir: $cookieJarDir,
            allowedProtocols: self::filterProtocols($raw['allowed_protocols'] ?? null),
            egress: $egress,
        );
    }

    /** @return list<string> */
    private static function filterProtocols(mixed $value): array
    {
        if ($value === null) {
            return self::DEFAULT_PROTOCOLS;
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new RuntimeException("Config: 'extensions.http-client.allowed_protocols' must be a list such as ['https']");
        }

        $allowed = array_values(
            array_filter(
                array_unique(
                    array_map(
                        static fn(mixed $protocol): string => strtolower(trim(
                            Cast::string($protocol, 'extensions.http-client.allowed_protocols[]'),
                        )),
                        $value,
                    )
                ),
                static fn(string $protocol): bool => in_array($protocol, self::DEFAULT_PROTOCOLS, strict: true),
            )
        );

        // Allowing both for a list that names neither would turn a misspelt https-only into plain http as well.
        if ($allowed === []) {
            throw new RuntimeException("Config: 'extensions.http-client.allowed_protocols' names neither 'http' nor 'https'");
        }

        return $allowed;
    }
}
