<?php

declare(strict_types=1);

namespace core\cache;

/**
 * @internal Per-request in-memory store. Use {@see Cache} as the public facade.
 */
final class Memory
{
    /** @var array<array-key, mixed> An all-digit key such as '42' is stored as the integer 42. */
    private array $store = [];

    public function get(string $key): mixed
    {
        return $this->store[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->store);
    }

    public function set(string $key, mixed $value): void
    {
        $this->store[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->store[$key]);
    }

    public function deletePrefix(string $prefix): void
    {
        foreach ($this->store as $key => $_) {
            if (!str_starts_with((string)$key, $prefix)) {
                continue;
            }
            unset($this->store[$key]);
        }
    }
}
