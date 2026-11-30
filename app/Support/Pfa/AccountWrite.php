<?php

declare(strict_types=1);

namespace App\Support\Pfa;

interface AccountWrite
{
    /** @param array<string, mixed> $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<array-key, string>}
     */
    public function create(string $name, array $input): array;

    /** @param array<string, mixed> $input
     * @return array{saved: bool, errors: array<array-key, string>, messages: array<array-key, string>}
     */
    public function update(string $name, array $input): array;

    /** @return array{saved: bool, errors: array<array-key, string>, messages: array<array-key, string>} */
    public function remove(string $name): array;
}
