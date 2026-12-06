<?php

declare(strict_types=1);

namespace Naf\Cache;

use Closure;
use Psr\Cache\CacheItemPoolInterface;

final class AdapterRegistry
{
    /** @var array<string, Closure(string, array): CacheItemPoolInterface> */
    private array $factories = [];

    /** @param callable(string, array): CacheItemPoolInterface $factory */
    public function register(string $name, callable $factory): void
    {
        if ($name === '' || isset($this->factories[$name])) {
            throw new InvalidArgumentException('Cache adapter names must be non-empty and unique: ' . $name);
        }

        $this->factories[$name] = Closure::fromCallable($factory);
    }

    /** @param array<string, mixed> $options */
    public function create(string $name, string $namespace, array $options): CacheItemPoolInterface
    {
        $factory = $this->factories[$name]
            ?? throw new InvalidArgumentException('Unknown cache adapter: ' . $name);

        return $factory($namespace, $options);
    }
}
