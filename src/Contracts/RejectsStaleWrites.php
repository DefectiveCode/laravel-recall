<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Contracts;

interface RejectsStaleWrites extends LocalCacheInterface
{
    /**
     * @return array{epoch: int, read_at: int}
     */
    public function snapshot(string $key): array;

    /**
     * @param  array{epoch: int, read_at: int}  $snapshot
     */
    public function putIfUnchanged(string $key, mixed $value, array $snapshot, int $ttl = 0): bool;
}
