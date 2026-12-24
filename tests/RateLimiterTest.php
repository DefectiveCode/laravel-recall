<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Tests;

use Redis;
use Illuminate\Cache\RateLimiter;
use DefectiveCode\Recall\Cache\RecallStore;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\DataProvider;

#[WithConfig('cache.default', 'recall')]
#[WithConfig('cache.stores.recall', ['driver' => 'recall'])]
class RateLimiterTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        config()->set('cache.stores.redis', ['driver' => 'redis', 'connection' => 'default']);
        config()->set('database.redis.client', 'phpredis');
        config()->set('database.redis.default', ['host' => '127.0.0.1', 'port' => 6379, 'database' => 0]);
    }

    /**
     * @param  array<string, int>  $options
     */
    #[DataProvider('packedConnections')]
    public function testItCountsHitsWhenRecallIsTheDefaultStore(array $options): void
    {
        config()->set('database.redis.options', $options);

        $this->assertInstanceOf(RecallStore::class, cache()->getStore());

        $limiter = app(RateLimiter::class);
        $limiter->clear('recall-limiter');

        $this->assertSame(1, $limiter->hit('recall-limiter'));
        $this->assertSame(2, $limiter->hit('recall-limiter'));
        $this->assertSame(3, $limiter->hit('recall-limiter'));
        $this->assertTrue($limiter->tooManyAttempts('recall-limiter', 3));

        $limiter->clear('recall-limiter');
    }

    /**
     * @return array<string, array{array<string, int>}>
     */
    public static function packedConnections(): array
    {
        return [
            'serializer' => [['serializer' => Redis::SERIALIZER_PHP]],
            ...(defined('Redis::COMPRESSION_LZ4') ? ['compression' => [['compression' => Redis::COMPRESSION_LZ4]]] : []),
        ];
    }
}
