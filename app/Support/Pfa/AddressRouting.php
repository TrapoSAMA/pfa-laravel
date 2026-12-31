<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Database\Query\Builder;

/** Shared storage and recipient validation for two distinct delivery operations. */
abstract class AddressRouting extends AccountRecord
{
    protected const TABLE = 'alias_base';

    protected const STRUCT_HOOK = 'alias_struct_hook';

    protected const ID_FIELD = 'address';

    protected const LABEL_FIELD = 'address';

    protected const COLUMNS = ['address', 'domain', 'active'];

    protected const ORDER = ['address'];

    protected const GLOBAL_ROLE_SETTING = null;

    public function find(string $name): ?array
    {
        return $this->findRecord($this->initialId($name));
    }

    protected function initialId(string $id): string
    {
        return strtolower($id);
    }

    protected function displayRow(array $row, array $dates): array
    {
        $row = parent::displayRow($row, $dates);
        $address = is_string($row['address'] ?? null) ? $row['address'] : '';
        /** @var list<string> $targets */
        $targets = is_array($row['goto'] ?? null) ? $row['goto'] : (new AliasDestinations($this->database))->forAddress($address);
        $vacation = Vacation::aliasTarget($address);
        $row['on_vacation'] = (int) in_array($vacation, $targets, true);
        $row['goto'] = array_values(array_diff($targets, [$vacation]));

        return $row;
    }

    protected function listRecords(Builder $query): iterable
    {
        $rows = $query->get();
        /** @var list<string> $addresses */
        $addresses = $rows->pluck('address')->all();
        $targets = (new AliasDestinations($this->database))->grouped($addresses);
        foreach ($rows as $row) {
            $row->goto = $targets[$row->address] ?? [];
        }

        return $rows;
    }

    /** Only return delivery metadata, never the other recipients. */
    public function incomingRoutes(string $target): array
    {
        $sources = (new AliasDestinations($this->database))->matching('=', $target);
        $query = $this->filtered([], [])->whereIn('address', $sources)->where('address', '<>', $target);
        $routes = [];
        foreach ($this->listRecords($query) as $record) {
            $row = $this->displayRow((array) $record, []);
            if (! in_array($target, $row['goto'], true)) {
                continue;
            }

            $routes[$record->address] = $this->planSelection($row, [$target]);
        }

        return $routes;
    }

    /** @param list<string> $targets */
    private function planSelection(array $row, array $targets): array
    {
        if (empty($this->fields['goto']['editable'])) {
            $row['_can_edit'] = 0;
        }

        return RouteIntegrity::plan($row, $targets, $this instanceof MailboxForwarding) + [
            'revision' => hash('sha256', serialize($row['goto'])),
        ];
    }

    /** @param array<string, list<string>> $selection */
    public function repairPlans(array $selection): array
    {
        $plans = [];
        foreach (array_chunk(array_keys($selection), 350) as $addresses) {
            $query = $this->filtered([], [])->whereIn('address', $addresses);
            foreach ($this->listRecords($query) as $record) {
                $row = $this->displayRow((array) $record, []);
                $plans[$record->address] = $this->planSelection($row, $selection[$record->address]);
            }
        }

        return $plans;
    }

    /** @param list<string> $targets */
    public function repairPlan(string $source, array $targets): ?array
    {
        $row = $this->find($source);

        return $row === null ? null : $this->planSelection($row, $targets);
    }

    /** A failed audit must abort an enclosing repair transaction. */
    protected function logRoute(string $domain, string $action, string $address): void
    {
        $logged = db_log($domain, $action, $address, $this->actor !== '' ? $this->actor : null);
        if (! $logged && $this->database->connection()->transactionLevel() > 0) {
            throw new \RuntimeException('Unable to record route changes.');
        }
    }

    public function search(array $search = [], array $modes = [], int $limit = -1, int $offset = -1): array
    {
        return $this->records($search, $modes, $limit, $offset);
    }

    public function pages(array $search, array $modes): array
    {
        return $this->recordPages($search, $modes);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<array-key, string>  $messages
     *
     * @param-out array<array-key, string> $messages
     *
     * @return list<string>|null
     */
    protected function parseDestinations(string $address, array $input, array &$messages): ?array
    {
        $defined = $this->fields['goto'] ?? [];
        if (! $this->new && (empty($defined['editable']) || ! array_key_exists('goto', $input))) {
            return null;
        }
        $raw = ! empty($defined['editable']) ? ($input['goto'] ?? $defined['default'] ?? []) : ($defined['default'] ?? []);
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n,]+/', $raw) ?: [];
        }
        if (! is_array($raw)) {
            $messages['goto'] = Config::lang_f('invalid_value_given', 'goto');

            return null;
        }

        $destinations = [];
        $errors = [];
        foreach ($raw as $destination) {
            if (! is_string($destination)) {
                $errors[] = Config::lang_f('invalid_value_given', 'goto');

                continue;
            }
            $destination = trim($destination);
            if ($destination === '' || $destination === Vacation::aliasTarget($address)) {
                continue;
            }
            if (mb_strlen($destination) > 255) {
                $errors[] = Config::lang_f('invalid_value_given', 'goto');

                continue;
            }
            $domainForward = str_starts_with($address, '@') && str_starts_with($destination, '@');
            $target = $domainForward ? substr($destination, 1) : $destination;
            $check = $domainForward ? check_domain($target) : check_email($target);
            if ($check !== '' && ! (! $domainForward && preg_match('/^[a-z0-9]+$/D', $target))) {
                $errors[] = "$destination: $check";
            }
            $localOnly = check_localaliasonly($target);
            if ($localOnly !== '') {
                $errors[] = "$destination: $localOnly";
            }
            if (strcasecmp($address, $destination) === 0) {
                $errors[] = "$destination: ".Config::lang('alias_points_to_itself');
            }
            $destinations[] = $destination;
        }
        if ($errors !== []) {
            $messages['goto'] = implode('   ', $errors);
        }

        return $destinations;
    }

    /** @param array<array-key, string> $errors
     * @return array{saved: false, errors: array<array-key, string>, messages: array{}}
     */
    protected function writeFailure(array $errors): array
    {
        return ['saved' => false, 'errors' => $errors, 'messages' => []];
    }
}
