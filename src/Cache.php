<?php

declare(strict_types=1);

namespace Naf\Cache;

use DateInterval;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;
use stdClass;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\Psr16Cache;

final readonly class Cache implements CacheInterface
{
    private Psr16Cache $store;

    public function __construct(private CacheItemPoolInterface $pool, private ?int $defaultTtl = null)
    {
        if ($defaultTtl !== null && $defaultTtl < 1) {
            throw new InvalidArgumentException('The default cache TTL must be positive or null.');
        }

        $this->store = new Psr16Cache($pool);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->store->get(self::storageKey($key, 'item.'));

        if (!self::isEntry($entry) || !$this->versionsMatch($entry['tags'])) {
            return $default;
        }

        return $entry['value'];
    }

    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        return $this->store->set(self::storageKey($key, 'item.'), self::entry($value, []), $this->lifetime($ttl));
    }

    public function delete(string $key): bool
    {
        return $this->store->delete(self::storageKey($key, 'item.'));
    }

    public function clear(): bool
    {
        return $this->store->clear();
    }

    public function getMultiple(mixed $keys, mixed $default = null): iterable
    {
        $itemKeys = self::keyMap($keys, 'item.');
        $entries  = [];
        $tagKeys  = [];
        if ($itemKeys !== []) {
            foreach ($this->store->getMultiple(array_keys($itemKeys)) as $key => $entry) {
                if (self::isEntry($entry)) {
                    $entries[$key] = $entry;
                    $tagKeys += $entry['tags'];
                }
            }
        }

        $versions = $this->readVersions(array_keys($tagKeys));

        return (static function () use ($itemKeys, $entries, $versions, $default): iterable {
            foreach ($itemKeys as $storageKey => $key) {
                $entry = $entries[$storageKey] ?? null;
                if ($entry !== null && self::matches($entry['tags'], $versions)) {
                    yield $key => $entry['value'];
                } else {
                    yield $key => $default;
                }
            }
        })();
    }

    public function setMultiple(mixed $values, int|DateInterval|null $ttl = null): bool
    {
        if (!is_iterable($values)) {
            throw new InvalidArgumentException('Cache values must be iterable.');
        }

        $entries = [];
        foreach ($values as $key => $value) {
            // PHP converts numeric string keys to integers in arrays.
            $itemKey           = self::storageKey(is_int($key) ? (string) $key : $key, 'item.');
            $entries[$itemKey] = self::entry($value, []);
        }

        return $entries === [] || $this->store->setMultiple($entries, $this->lifetime($ttl));
    }

    public function deleteMultiple(mixed $keys): bool
    {
        $itemKeys = self::keyMap($keys, 'item.');

        return $itemKeys === [] || $this->store->deleteMultiple(array_keys($itemKeys));
    }

    public function has(string $key): bool
    {
        $missing = new stdClass();

        return $this->get($key, $missing) !== $missing;
    }

    /** @param list<string> $tags */
    public function setTagged(string $key, mixed $value, array $tags, int|DateInterval|null $ttl = null): bool
    {
        $itemKey = self::storageKey($key, 'item.');
        $tagKeys = array_keys(self::keyMap($tags, 'tag.'));
        $ttl     = $this->lifetime($ttl);

        if ($ttl !== null && $ttl <= 0) {
            return $this->store->delete($itemKey);
        }

        $versions = $this->snapshot($tagKeys);

        return $versions !== null && $this->store->set($itemKey, self::entry($value, $versions), $ttl);
    }

    /** @param list<string> $tags */
    public function remember(string $key, callable $load, int|DateInterval|null $ttl = null, array $tags = []): mixed
    {
        $itemKey       = self::storageKey($key, 'item.');
        $requestedTags = self::keyMap($tags, 'tag.');
        $entry         = $this->store->get($itemKey);

        if (self::isEntry($entry)
            && count($requestedTags) === count($entry['tags'])
            && array_diff_key($requestedTags, $entry['tags']) === []
            && $this->versionsMatch($entry['tags'])
        ) {
            return $entry['value'];
        }

        $versions = $this->snapshot(array_keys($requestedTags));
        $value    = $load();

        // A loader that overlapped invalidation must never attach its data to the new versions.
        if ($versions !== null && $this->versionsMatch($versions)) {
            $this->store->set($itemKey, self::entry($value, $versions), $this->lifetime($ttl));
        }

        return $value;
    }

    /** Mark matching entries stale without enumerating their keys. */
    public function invalidateTags(string ...$tags): bool
    {
        $versions = [];
        foreach (array_keys(self::keyMap($tags, 'tag.')) as $tagKey) {
            $versions[$tagKey] = bin2hex(random_bytes(16));
        }

        return $versions === [] || $this->store->setMultiple($versions);
    }

    /** Remove expired entries if supported by the adapter. */
    public function prune(): ?bool
    {
        return $this->pool instanceof PruneableInterface ? $this->pool->prune() : null;
    }

    private function lifetime(int|DateInterval|null $ttl): ?int
    {
        if (!$ttl instanceof DateInterval) {
            return $ttl ?? $this->defaultTtl;
        }

        // Calendar intervals are relative to the write time, including month lengths and DST.
        $now       = new DateTimeImmutable();
        $expiresAt = $now->add($ttl);

        return (int) ((float) $expiresAt->format('U.u') - (float) $now->format('U.u'));
    }

    private function versionsMatch(array $versions): bool
    {
        return self::matches($versions, $this->readVersions(array_keys($versions)));
    }

    private static function matches(array $expected, array $actual): bool
    {
        foreach ($expected as $tagKey => $version) {
            if (($actual[$tagKey] ?? null) !== $version) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $tagKeys */
    private function readVersions(array $tagKeys): array
    {
        if ($tagKeys === []) {
            return [];
        }

        return iterator_to_array($this->store->getMultiple($tagKeys));
    }

    /** @param list<string> $tagKeys */
    private function snapshot(array $tagKeys): ?array
    {
        $versions = $this->readVersions($tagKeys);
        $new      = [];
        foreach ($tagKeys as $tagKey) {
            if (!is_string($versions[$tagKey] ?? null)) {
                $new[$tagKey] = bin2hex(random_bytes(16));
            }
        }

        // A missing marker always invalidates older entries, including after eviction or clear().
        if ($new !== [] && !$this->store->setMultiple($new)) {
            return null;
        }

        return $new + $versions;
    }

    /** @return array{value: mixed, tags: array} */
    private static function entry(mixed $value, array $versions): array
    {
        return ['value' => $value, 'tags' => $versions];
    }

    private static function isEntry(mixed $entry): bool
    {
        return is_array($entry) && array_key_exists('value', $entry) && is_array($entry['tags'] ?? null);
    }

    /** @return array<string, string> */
    private static function keyMap(mixed $keys, string $prefix): array
    {
        if (!is_iterable($keys)) {
            throw new InvalidArgumentException('Cache keys must be iterable.');
        }

        $map = [];
        foreach ($keys as $key) {
            $map[self::storageKey($key, $prefix)] = $key;
        }

        return $map;
    }

    private static function storageKey(mixed $key, string $prefix): string
    {
        if (!is_string($key) || !preg_match('/\A[A-Za-z0-9_.]{1,64}\z/', $key)) {
            throw new InvalidArgumentException('Cache keys and tags must use 1 to 64 letters, digits, underscores or dots.');
        }

        return $prefix . hash('sha224', $key);
    }
}
