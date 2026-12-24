<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Contracts;

interface FencedLocalCache extends LocalCacheInterface
{
    /**
     * @return array{epoch: int, read_at: int}
     */
    public function fence(string $key): array;

    /**
     * @param  array{epoch: int, read_at: int}  $fence
     */
    public function putFenced(string $key, mixed $value, array $fence, int $ttl = 0): bool;
}
