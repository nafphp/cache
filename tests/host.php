<?php

declare(strict_types=1);

use Naf\Cache\AdapterRegistry;
use Naf\Cache\Cache;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;

use function Naf\app;
use function Naf\Cache\cache;

$host = sys_get_temp_dir() . '/naf-cache-host-' . bin2hex(random_bytes(12));
define('BASE_PATH', $host);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';

mkdir($host . '/app', 0700, true);

try {
    file_put_contents($host . '/app/config.php', <<<'CONFIG'
    <?php

    return [
        'cache' => [
            'default' => 'catalogue',
            'pools' => [
                'catalogue' => ['adapter' => 'test'],
                'redis.a' => ['adapter' => 'redis', 'options' => ['dsn' => getenv('NAF_CACHE_TEST_REDIS_DSN')]],
                'redis.b' => ['adapter' => 'redis', 'options' => ['dsn' => getenv('NAF_CACHE_TEST_REDIS_DSN')]],
                'redis.offline' => ['adapter' => 'redis', 'options' => ['dsn' => 'redis://' . BASE_PATH . '/missing.sock']],
            ],
        ],
    ];
    CONFIG);

    app()->run();
    $container = app()->container();
    $registry  = $container->get(AdapterRegistry::class);
    $created   = 0;
    $registry->register('test', static function (string $namespace, array $options) use (&$created): ArrayAdapter {
        check(str_starts_with($namespace, 'naf_cache_v1_'), 'Factory did not receive an isolated namespace.');
        check($options === [], 'Factory received unexpected options.');
        $created++;

        return new ArrayAdapter();
    });

    check(app()->hasPlugin('naf/cache'), 'Composer did not discover naf/cache.');
    check($created === 0 && !is_dir($host . '/storage/cache'), 'The plugin opened a pool at boot.');
    check(cache() === $container->get(CacheInterface::class) && cache() === $container->get(Cache::class), 'Default cache binding differs from the helper.');
    check($created === 1, 'The same pool was created twice.');
    check(cache()->set('example', true) && cache()->get('example') === true, 'Custom storage did not persist a value.');
    check(cache('memory')->get('example') === null, 'Memory pools are not isolated.');
    check(cache('file')->set('example', 13) && cache('file')->get('example') === 13, 'Configured file pool did not work.');

    if (getenv('NAF_CACHE_TEST_REDIS_DSN')) {
        $first  = cache('redis.a');
        $second = cache('redis.b');

        try {
            check($first->setTagged('types.active', ['Vacation'], ['absence.types'], ttl: 30), 'Redis tagged write failed.');
            check($second->set('types.active', ['Other'], ttl: 30), 'Redis normal write failed.');
            check(iterator_to_array($first->getMultiple(['types.active'])) === ['types.active' => ['Vacation']], 'Redis tagged read failed.');
            check($first->invalidateTags('absence.types') && !$first->has('types.active'), 'Redis tag invalidation failed.');
            check($first->set('expires', true, 1) && $first->has('expires'), 'Redis TTL write failed.');
            usleep(1_100_000);
            check(!$first->has('expires'), 'Redis did not expire an item when its TTL elapsed.');
            check($first->set('types.current.4', 42) && $first->clear(), 'Redis pool clear failed.');
            check(!$first->has('types.current.4') && $second->get('types.active') === ['Other'], 'Redis clear crossed pool boundaries.');

            $offline = cache('redis.offline');
            check($offline->remember('sample', static fn() => 'from source', tags: ['test']) === 'from source', 'Redis outage prevented a load.');
            check(!$offline->invalidateTags('test'), 'Redis outage produced a false invalidation success.');
        } finally {
            $first->clear();
            $second->clear();
        }
        echo "Redis persistence, tag invalidation, pool isolation and outage handling passed.\n";
    }

    echo "Installed NAF host discovery, config, lazy pools, DI and custom adapter passed.\n";
} finally {
    (new Filesystem())->remove($host);
}
