<?php

declare(strict_types=1);

namespace App\Support\Pfa;

interface AccountRead
{
    /** @return array<string, mixed>|null */
    public function find(string $name): ?array;

    /**
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     * @return array<array-key, array<string, mixed>>
     */
    public function search(array $search = [], array $modes = [], int $limit = -1, int $offset = -1): array;

    /**
     * @param  array<array-key, scalar>  $search
     * @param  array<array-key, string>  $modes
     * @return list<string>
     */
    public function pages(array $search, array $modes): array;
}
