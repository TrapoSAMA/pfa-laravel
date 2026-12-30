<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\PostfixAdminDatabase;
use Illuminate\Database\Query\Builder;

final readonly class AliasDestinations
{
    public function __construct(private PostfixAdminDatabase $database) {}

    public static function compatibilityView(string $view): string
    {
        $base = table_by_key('alias_base');
        $targets = table_by_key('alias_destination');

        return "CREATE VIEW $view AS SELECT a.*, d.destination AS goto FROM $base a JOIN $targets d ON d.address = a.address";
    }

    /** Called inside the mailbox creation transaction, after authorization and quota checks. */
    public function initializeMailbox(string $address, string $domain, bool $active): void
    {
        $now = $this->database->connection()->raw('CURRENT_TIMESTAMP');
        $this->database->table('alias_base')->insert([
            'address' => $address, 'domain' => $domain, 'active' => $active,
            'created' => $now, 'modified' => $now,
        ]);
        $this->sync($address, [$address]);
    }

    /** The mailbox operation owns the active flag. */
    public function setMailboxActive(string $address, bool $active): void
    {
        $this->database->table('alias_base')->where('address', $address)->update([
            'active' => $active, 'modified' => $this->database->connection()->raw('CURRENT_TIMESTAMP'),
        ]);
    }

    private function query(): Builder
    {
        return $this->database->table('alias_destination');
    }

    /** @param list<string> $addresses
     * @return array<string, list<string>>
     */
    public function grouped(array $addresses): array
    {
        $result = [];
        foreach (array_chunk($addresses, 500) as $batch) {
            foreach ($this->query()->whereIn('address', $batch)->orderBy('destination')->get() as $row) {
                $result[$row->address][] = $row->destination;
            }
        }

        return $result;
    }

    /** @return list<string> */
    public function forAddress(string $address): array
    {
        return $this->grouped([$address])[$address] ?? [];
    }

    /** Caller holds the parent lock. Change only this route, preserving all other forwards. */
    public function setTarget(string $address, string $destination, bool $enabled): void
    {
        $route = ['address' => $address, 'destination' => $destination];
        $query = $this->query()->where($route);
        if (! $enabled) {
            $query->delete();
        } elseif (! $query->exists()) {
            $this->query()->insert($route);
        }
    }

    /** Caller owns the transaction and locks the parent alias before editing it.
     * @param list<string> $targets
     * @param list<string> $old
     */
    public function sync(string $address, array $targets, array $old = []): void
    {
        $removed = array_diff($old, $targets);
        foreach (array_chunk($removed, 500) as $batch) {
            $this->query()->where('address', $address)->whereIn('destination', $batch)->delete();
        }
        foreach (array_chunk(array_diff(array_unique($targets), $old), 400) as $batch) {
            $this->query()->insert(array_map(static fn (string $destination): array => [
                'address' => $address, 'destination' => $destination,
            ], $batch));
        }
    }

    public function matching(string $operator, string $value): Builder
    {
        return $this->query()->select('address')->where('destination', $operator, $value);
    }
}
