<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests\Cache;

use Swoole\Table;
use ErrorException;
use PHPUnit\Framework\TestCase;
use DefectiveCode\Recall\Tests\RequiresExtensions;
use DefectiveCode\Recall\Cache\SharedSwooleTableCache;

class SharedSwooleTableCacheTest extends TestCase
{
    use RequiresExtensions;

    protected Table $data;

    protected Table $epochs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireSwoole();

        $this->data = new Table(256, 1);
        $this->data->column('value', Table::TYPE_STRING, 1024);
        $this->data->column('expires_at', Table::TYPE_INT);
        $this->data->column('epoch', Table::TYPE_INT);
        $this->data->column('read_at', Table::TYPE_INT);
        $this->data->create();

        $this->epochs = new Table(512, 1);
        $this->epochs->column('epoch', Table::TYPE_INT);
        $this->epochs->create();
    }

    public function testItSharesValuesAndInvalidationsBetweenWorkers(): void
    {
        $workerA = $this->cache();
        $workerB = $this->cache();

        $this->assertTrue($workerA->put('k', ['a' => 1]));
        $this->assertSame(['a' => 1], $workerB->get('k'));

        $workerB->forget('k');

        $this->assertNull($workerA->get('k'));
    }

    public function testItExpiresValues(): void
    {
        $cache = $this->cache();

        $cache->put('k', 'v', 1);
        $this->assertSame('v', $cache->get('k'));

        sleep(2);

        $this->assertNull($cache->get('k'));
    }

    public function testItDoesNotStoreAnOversizeValue(): void
    {
        $cache = $this->cache();

        $cache->put('k', 'small');

        $this->assertFalse($cache->put('k', str_repeat('x', 4096)));
        $this->assertNull($cache->get('k'));
    }

    public function testItStoresAnUnchangedValue(): void
    {
        $cache = $this->cache();

        $this->assertTrue($cache->putIfUnchanged('k', 'v', $cache->snapshot('k')));
        $this->assertSame('v', $cache->get('k'));
    }

    public function testItRefusesAFillThatRacedAnInvalidation(): void
    {
        $workerA = $this->cache();
        $workerB = $this->cache();

        $snapshot = $workerA->snapshot('k');
        $workerB->forget('k');
        $workerB->put('k', 'fresh');

        $this->assertFalse($workerA->putIfUnchanged('k', 'stale', $snapshot));
        $this->assertSame('fresh', $workerB->get('k'));
    }

    public function testItNeverServesARowWrittenWithAnOutdatedEpoch(): void
    {
        $cache = $this->cache();

        $snapshot = $cache->snapshot('k');
        $cache->put('k', 'stale');
        $this->epochs->incr((string) (crc32(md5('recall:k')) % $this->data->getSize()), 'epoch');

        $this->assertSame(1, $this->data->count());
        $this->assertNull($cache->get('k'));
        $this->assertFalse($cache->putIfUnchanged('k', 'stale', $snapshot));
    }

    public function testItIgnoresRowsReadBeforeTheWorkerStartedListening(): void
    {
        $oldWorker = $this->cache();
        $snapshot = $oldWorker->snapshot('late');
        $oldWorker->put('k', 'v1');

        $newWorker = $this->cache();
        $newWorker->ignoreEarlierRows();
        $oldWorker->putIfUnchanged('late', 'v1', $snapshot);

        $this->assertNull($newWorker->get('k'));
        $this->assertNull($newWorker->get('late'));
        $this->assertSame('v1', $oldWorker->get('k'));

        $newWorker->put('k', 'v2');

        $this->assertSame('v2', $newWorker->get('k'));
        $this->assertSame('v2', $oldWorker->get('k'));
    }

    public function testItFreesTheTableOnFlush(): void
    {
        $cache = $this->cache();
        $cache->put('a', 1);
        $cache->put('b', 2);

        $cache->flush();

        $this->assertSame(0, $this->data->count());
        $this->assertNull($cache->get('a'));
    }

    public function testItSkipsTheFillWhenTheDataTableIsFull(): void
    {
        $cache = $this->cache();

        set_error_handler(static function (int $severity, string $message): bool {
            if (! (error_reporting() & $severity)) {
                return false;
            }

            throw new ErrorException($message, 0, $severity);
        });

        try {
            $results = array_map(fn (int $i): bool => $cache->put("k{$i}", 'v'), range(1, 4096));
        } finally {
            restore_error_handler();
        }

        $this->assertContains(false, $results);
        $this->assertContains(true, $results);
    }

    protected function cache(): SharedSwooleTableCache
    {
        return new SharedSwooleTableCache($this->data, $this->epochs, ['value_size' => 1024]);
    }
}
