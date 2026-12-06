<?php

declare(strict_types=1);

use Naf\Cache\AdapterRegistry;
use Naf\Cache\Cache;
use Naf\Cache\CacheManager;
use Naf\Cache\InvalidArgumentException;
use Naf\Core\Config;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;

use function Naf\app;

$container = app()->container();

$container->set(AdapterRegistry::class, static function (): AdapterRegistry {
    $registry = new AdapterRegistry();

    $registry->register('memory', static fn() => new ArrayAdapter());
    $registry->register('file', static function (string $namespace, array $options): FilesystemAdapter {
        $directory = $options['directory'] ?? BASE_PATH . '/storage/cache';
        if (!is_string($directory) || $directory === '') {
            throw new InvalidArgumentException('The file cache directory must be a non-empty path.');
        }

        return new FilesystemAdapter($namespace, directory: $directory);
    });
    $registry->register('redis', static function (string $namespace, array $options): RedisAdapter {
        $dsn        = $options['dsn'] ?? null;
        $connection = $options['connection'] ?? [];
        if (!is_string($dsn) || $dsn === '' || !is_array($connection)) {
            throw new InvalidArgumentException('Redis cache requires a DSN and a connection options array.');
        }

        return new RedisAdapter(RedisAdapter::createConnection($dsn, $connection + ['lazy' => true]), $namespace);
    });

    return $registry;
});

$container->set(CacheManager::class, static fn() => new CacheManager(
    $container->get(Config::class),
    $container->get(AdapterRegistry::class),
    $container->get(LoggerInterface::class),
));
$container->set(Cache::class, static fn() => $container->get(CacheManager::class)->pool());
$container->set(CacheInterface::class, static fn() => $container->get(Cache::class));
