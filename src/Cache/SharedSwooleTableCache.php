<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Cache;

use Swoole\Table;
use DefectiveCode\Recall\Contracts\RejectsStaleWrites;

class SharedSwooleTableCache extends SwooleTableCache implements RejectsStaleWrites
{
    protected int $trustedFrom = 0;

    /**
     * @param  array{key_prefix?: string, default_ttl?: int, value_size?: int}  $config
     */
    public function __construct(
        protected Table $table,
        protected Table $epochs,
        array $config = [],
    ) {
        $this->keyPrefix = $config['key_prefix'] ?? 'recall:';
        $this->defaultTtl = $config['default_ttl'] ?? 3600;
        $this->valueSize = $config['value_size'] ?? 8192;
    }

    public function put(string $key, mixed $value, int $ttl = 0): bool
    {
        return $this->putIfUnchanged($key, $value, $this->snapshot($key), $ttl);
    }

    /**
     * @return array{epoch: int, read_at: int}
     */
    public function snapshot(string $key): array
    {
        return [
            'epoch' => $this->epoch($this->hashKey($key)),
            'read_at' => hrtime(true),
        ];
    }

    /**
     * @param  array{epoch: int, read_at: int}  $snapshot
     */
    public function putIfUnchanged(string $key, mixed $value, array $snapshot, int $ttl = 0): bool
    {
        return $this->epoch($this->hashKey($key)) === $snapshot['epoch']
            && $this->store($key, $value, $ttl, $snapshot);
    }

    public function forget(string $key): bool
    {
        $this->epochs->incr($this->stripe($this->hashKey($key)), 'epoch');

        return parent::forget($key);
    }

    public function flush(): bool
    {
        $this->ignoreEarlierRows();

        return parent::flush();
    }

    public function ignoreEarlierRows(): void
    {
        $this->trustedFrom = hrtime(true);
    }

    /**
     * @param  array{value: string, expires_at: int}  $row
     */
    protected function isFresh(string $hashedKey, array $row): bool
    {
        /** @var array{value: string, expires_at: int, epoch: int, read_at: int} $row */
        return parent::isFresh($hashedKey, $row)
            && $row['read_at'] > $this->trustedFrom
            && $row['epoch'] === $this->epoch($hashedKey);
    }

    protected function epoch(string $hashedKey): int
    {
        /** @var int|false $epoch */
        $epoch = $this->epochs->get($this->stripe($hashedKey), 'epoch');

        return (int) $epoch;
    }

    protected function stripe(string $hashedKey): string
    {
        return (string) (crc32($hashedKey) % $this->table->getSize());
    }
}
