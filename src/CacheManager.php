<?php

declare(strict_types=1);

namespace Naf\Cache;

use Naf\Core\Config;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;

final class CacheManager
{
    /** @var array<string, Cache> */
    private array $pools = [];

    public function __construct(
        private readonly Config $config,
        private readonly AdapterRegistry $adapters,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function pool(?string $name = null): Cache
    {
        $name ??= $this->config->get('cache:default');
        if (!is_string($name) || !preg_match('/\A[A-Za-z0-9_.-]+\z/', $name)) {
            throw new InvalidArgumentException('A valid cache pool name or cache:default is required.');
        }

        if (isset($this->pools[$name])) {
            return $this->pools[$name];
        }

        $pools     = $this->config->get('cache:pools');
        $settings  = is_array($pools) ? ($pools[$name] ?? null) : null;
        $namespace = $this->config->get('cache:namespace');
        if (!is_array($settings) || !is_string($namespace) || $namespace === '') {
            throw new InvalidArgumentException("Invalid configuration for cache pool '$name' or cache:namespace.");
        }

        $adapter = $settings['adapter'] ?? null;
        $options = $settings['options'] ?? [];
        $ttl     = $settings['ttl'] ?? null;
        if (!is_string($adapter) || !is_array($options) || ($ttl !== null && (!is_int($ttl) || $ttl < 1))) {
            throw new InvalidArgumentException("Cache pool '$name' needs an adapter name, an options array and a positive or null ttl.");
        }

        $namespace = 'naf_cache_v1_' . hash('sha224', serialize([$namespace, $name]));
        $pool      = $this->adapters->create($adapter, $namespace, $options);
        if ($pool instanceof LoggerAwareInterface) {
            $pool->setLogger($this->logger);
        }

        return $this->pools[$name] = new Cache($pool, $ttl);
    }
}
