<?php

declare(strict_types=1);

use Naf\Cache\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\InvalidArgumentException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Filesystem\Filesystem;

final class CacheTest extends TestCase
{
    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directories);
    }

    public function testPsrValuesAndBulkOperations(): void
    {
        $cache  = new Cache(new ArrayAdapter());
        $values = [
            'null'              => null,
            'false'             => false,
            'zero'              => 0,
            'number'            => 7.5,
            'binary'            => "\0\xff",
            '7'                 => ['value'],
            'object'            => new DateTimeImmutable('2026-12-06'),
            str_repeat('a', 64) => 'maximum',
        ];

        self::assertTrue($cache->setMultiple($values));

        $result = $cache->getMultiple(['missing', '7', 'null', 'false'], 'default');
        self::assertSame(['missing' => 'default', 7 => ['value'], 'null' => null, 'false' => false], iterator_to_array($result));
        foreach ($values as $key => $value) {
            $actual = $cache->get((string) $key, 'default');
            if ($value instanceof DateTimeImmutable) {
                self::assertEquals($value, $actual);
                self::assertNotSame($value, $actual);
            } else {
                self::assertSame($value, $actual);
            }
        }

        self::assertTrue($cache->has('null'));
        self::assertTrue($cache->deleteMultiple(['7', 'missing', 'null']));
        self::assertFalse($cache->has('7'));
        self::assertFalse($cache->has('null'));
        self::assertTrue($cache->setMultiple([]));
        self::assertTrue($cache->deleteMultiple([]));
        self::assertSame([], iterator_to_array($cache->getMultiple([])));
        self::assertTrue($cache->clear());
        self::assertFalse($cache->has('false'));
    }

    public function testExpirationAndExpiredWritesRemovePreviousValues(): void
    {
        $cache = new Cache(new ArrayAdapter(), 1);
        self::assertTrue($cache->set('default', 'short lived'));
        self::assertTrue($cache->set('interval', 'short lived', new DateInterval('PT1S')));
        self::assertTrue($cache->setMultiple(['zero' => true, 'negative' => true, 'tagged' => true]));
        self::assertTrue($cache->set('zero', true, 0));
        self::assertTrue($cache->setMultiple(['negative' => true], -1));
        self::assertTrue($cache->setTagged('tagged', true, ['catalogue'], new DateInterval('PT0S')));
        self::assertSame(['zero' => null, 'negative' => null, 'tagged' => null], iterator_to_array(
            $cache->getMultiple(['zero', 'negative', 'tagged']),
        ));
        self::assertSame('short lived', $cache->get('default'));
        self::assertSame('short lived', $cache->get('interval'));
        usleep(1_100_000);
        self::assertFalse($cache->has('default'));
        self::assertFalse($cache->has('interval'));
    }

    public function testCalendarIntervalExpiresRelativeToTheWriteDate(): void
    {
        $pool     = new ArrayAdapter();
        $cache    = new Cache($pool);
        $interval = new DateInterval('P2M');
        $expected = (new DateTimeImmutable())->add($interval)->getTimestamp();

        self::assertTrue($cache->set('period', 'value', $interval));

        $item = $pool->getItem('item.' . hash('sha224', 'period'));
        self::assertEqualsWithDelta($expected, $item->getMetadata()[CacheItem::METADATA_EXPIRY], 2);
    }

    #[DataProvider('invalidKeys')]
    public function testInvalidKeysAreRejected(string $key): void
    {
        $cache = new Cache(new ArrayAdapter());
        $this->expectException(InvalidArgumentException::class);
        $cache->get($key);
    }

    public static function invalidKeys(): iterable
    {
        yield [''];
        yield ['calendar:user'];
        yield ['../config'];
        yield [str_repeat('x', 65)];
    }

    public function testBulkValidationPrecedesMutation(): void
    {
        $cache = new Cache(new ArrayAdapter());

        try {
            $cache->setMultiple(['valid' => 1, 'bad/key' => 2]);
            self::fail('An invalid key was accepted.');
        } catch (InvalidArgumentException) {
            self::assertFalse($cache->has('valid'));
        }

        self::assertTrue($cache->set('valid', 1));

        try {
            $cache->deleteMultiple(['valid', 42]);
            self::fail('A non-string key was accepted.');
        } catch (InvalidArgumentException) {
            self::assertTrue($cache->has('valid'));
        }
    }

    public function testPreciseInvalidationAcrossFilePoolInstances(): void
    {
        $directory = $this->temporaryDirectory();
        $reader    = new Cache(new FilesystemAdapter('zwinka', directory: $directory));
        $writer    = new Cache(new FilesystemAdapter('zwinka', directory: $directory));
        $other     = new Cache(new FilesystemAdapter('other', directory: $directory));

        self::assertTrue($reader->setTagged('types.active', [], ['absence.types']));
        self::assertTrue($reader->setTagged('types.current.3', null, ['absence.types', 'type.3']));
        self::assertTrue($reader->setTagged('types.current.4', false, ['absence.types', 'type.4']));
        self::assertTrue($reader->set('other.data', 'kept'));
        self::assertTrue($other->setTagged('types.active', ['isolated'], ['absence.types']));
        self::assertTrue($reader->has('types.current.3'));

        self::assertTrue($writer->invalidateTags('type.3', 'unknown'));
        self::assertSame(['types.active' => [], 'types.current.3' => 'miss', 'types.current.4' => false], iterator_to_array(
            $reader->getMultiple(['types.active', 'types.current.3', 'types.current.4'], 'miss'),
        ));

        self::assertTrue($writer->delete('types.current.4'));
        self::assertTrue($writer->invalidateTags('absence.types'));
        self::assertFalse($reader->has('types.active'));
        self::assertFalse($reader->has('types.current.4'));
        self::assertSame('kept', $reader->get('other.data'));
        self::assertTrue($writer->clear());
        self::assertFalse($reader->has('other.data'));
        self::assertSame(['isolated'], $other->get('types.active'));
        self::assertTrue($other->prune());
    }

    public function testRememberUsesOriginalTagVersionsAcrossAnOverlappingInvalidation(): void
    {
        $directory = $this->temporaryDirectory();
        $reader    = new Cache(new FilesystemAdapter('zwinka', directory: $directory));
        $writer    = new Cache(new FilesystemAdapter('zwinka', directory: $directory));
        $key       = 'types.active';
        $tags      = ['absence.types'];

        $old = $reader->remember($key, static function () use ($key, $tags, $writer): string {
            self::assertTrue($writer->invalidateTags(...$tags));
            self::assertTrue($writer->setTagged($key, 'fresh rows', $tags));

            return 'old rows';
        }, tags: $tags);

        self::assertSame('old rows', $old);
        self::assertSame('fresh rows', $reader->get($key));
        self::assertSame('fresh rows', $reader->remember($key, static fn() => self::fail('Unexpected reload.'), tags: $tags));
    }

    public function testMissingTagMarkerCannotResurrectAnOldEntry(): void
    {
        $store = new ArrayAdapter();
        $cache = new Cache($store);
        self::assertTrue($cache->setTagged('old', 'old', ['absence.types']));
        $store->deleteItem('tag.' . hash('sha224', 'absence.types'));

        self::assertFalse($cache->has('old'));
        self::assertSame(null, $cache->remember('new', static fn() => null, tags: ['absence.types']));
        self::assertFalse($cache->has('old'));
        self::assertSame(null, $cache->remember('new', static fn() => self::fail('Cached null was lost.'), tags: ['absence.types']));
    }

    private function temporaryDirectory(): string
    {
        $directory           = sys_get_temp_dir() . '/naf-cache-test-' . bin2hex(random_bytes(12));
        $this->directories[] = $directory;

        return $directory;
    }
}
