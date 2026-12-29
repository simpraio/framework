<?php

declare(strict_types=1);

namespace extensions\oidc_login;

use core\config\Cast;
use core\config\Config as CoreConfig;
use core\Session;
use InvalidArgumentException;
use RuntimeException;

final readonly class Config
{
    public const string NAME = 'oidc-login';
    public const string DISABLED = 'OIDC_LOGIN_DISABLED';

    /** @param array<string, Provider> $providers */
    private function __construct(public bool $enabled, public array $providers)
    {
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $enabled = Cast::bool($raw['enabled'] ?? null, 'extensions.oidc-login.enabled', false);
        $providers = [];
        // The framework keeps the CSRF token and the flash messages in the same session: an identity
        // stored under one of their keys would overwrite them, or be overwritten. flash keeps its
        // keys private, so they are spelled out here.
        $keys = [Session::CSRF_KEY, '__flash_errors', '__flash_input'];
        foreach (array_keys(Provider::NAMING) as $name) {
            /** @var mixed $settings */
            $settings = array_key_exists($name, $raw) ? $raw[$name] : [];
            if (!is_array($settings)) {
                throw new RuntimeException('extensions.oidc-login.' . $name . ' must be an array.');
            }
            // Switching the extension off switches its providers off, so their credentials are not required.
            Cast::bool($settings['enabled'] ?? null, 'extensions.oidc-login.' . $name . '.enabled', false);
            /** @var array<string, mixed> $settings */
            $provider = Provider::fromArray($name, $enabled ? $settings : [...$settings, 'enabled' => false]);
            if ($provider->enabled) {
                foreach ([$provider->sessionKey, $provider->sessionKey . '.flow'] as $key) {
                    if (in_array($key, $keys, strict: true)) {
                        throw new RuntimeException("Config: 'extensions.oidc-login.{$name}.session_key' must differ from every other provider's session and flow keys and from the framework's own, got '{$provider->sessionKey}'.");
                    }
                    $keys[] = $key;
                }
            }
            $providers[$name] = $provider;
        }

        return new self($enabled, $providers);
    }

    public static function enabled(string $name): Provider
    {
        $config = CoreConfig::enabledExtension(self::NAME, self::class, self::DISABLED);
        $provider = $config->providers[$name] ?? null;
        if ($provider === null) {
            throw new InvalidArgumentException('Unknown OIDC provider: ' . $name);
        }
        CoreConfig::ensureEnabled($provider, 'OIDC_LOGIN_PROVIDER_DISABLED');
        return $provider;
    }
}
