<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\PostfixAdminDatabase;

final class RouteIntegrity
{
    public function __construct(private readonly PostfixAdminDatabase $database = new PostfixAdminDatabase) {}

    /**
     * Source access follows current assignments. Resolve targets internally,
     * returning only missing destinations already present on visible routes.
     *
     * @param  list<string>  $domains
     * @param  list<string>|null  $sources
     * @return array{counts: array<string, int>, missing: array<string, array<string, true>>}
     */
    public function findings(string $actor, array $domains, ?array $sources = null, bool $details = false): array
    {
        $result = ['counts' => [], 'missing' => []];
        if ($domains === [] || $sources === []) {
            return $result;
        }

        $scope = new DomainScope($actor, $this->database);
        if ($details && ! $scope->global()) {
            throw new \DomainException('Repair requires an active superadmin.');
        }
        $base = $this->database->table('alias_base')->select('address', 'domain')
            ->whereIn('domain', $scope->domains()->select('domain'));
        if ((! $details && ! Config::bool('alias_control_admin')) || ! MailboxForwarding::adminEnabled($scope->global())) {
            $base->whereNotIn('address', $this->database->table('mailbox')->select('username'));
        }
        $domainSet = array_fill_keys($domains, true);
        $delimiter = Config::read_string('recipient_delimiter');
        foreach (array_chunk(array_unique($sources ?? $domains), 350) as $keys) {
            $visible = (clone $base)->whereIn($sources === null ? 'domain' : 'address', $keys);
            $this->database->connection()->query()->fromSub($visible, 'a')
                ->joinSub($this->database->table('alias_destination'), 'd', 'd.address', '=', 'a.address')
                ->select('a.domain', 'a.address', 'd.destination')
                ->whereColumn('a.address', '<>', 'd.destination')
                ->orderBy('a.address')->orderBy('d.destination')
                ->chunk(350, function ($rows) use (&$result, $delimiter, $sources, $domainSet, $details): void {
                    $candidates = [];
                    $names = [];
                    $addresses = [];
                    foreach ($rows as $row) {
                        $target = strtolower($row->destination);
                        $at = strrpos($target, '@');
                        if (! $at || ! isset($domainSet[$row->domain])
                            || $target === Vacation::aliasTarget($row->address)) {
                            continue;
                        }
                        $domain = substr($target, $at + 1);
                        $plain = recipient_delimiter_base_address($target, $delimiter);
                        $names[$domain] = true;
                        $addresses[$target] = $addresses[$plain] = true;
                        $candidates[] = [$row, $domain, $target, $plain];
                    }
                    if ($candidates === []) {
                        return;
                    }

                    $local = $this->database->table('domain')->whereIn('domain', array_keys($names))
                        ->where('backupmx', false)->whereNotIn('domain', $this->database->table('alias_domain')->select('alias_domain'))
                        ->pluck('domain')->flip();
                    if ($local->isEmpty()) {
                        return;
                    }
                    $keys = array_keys($addresses);
                    $known = $this->database->table('mailbox')->whereIn('username', $keys)->pluck('username')
                        ->merge($this->database->table('alias_base')->whereIn('address', $keys)->pluck('address'))
                        ->map(fn ($value) => strtolower($value))->flip();
                    foreach ($candidates as [$row, $domain, $target, $plain]) {
                        if (! isset($local[$domain]) || isset($known[$target]) || isset($known[$plain])) {
                            continue;
                        }
                        $result['counts'][$row->domain] = ($result['counts'][$row->domain] ?? 0) + 1;
                        if ($sources !== null || $details) {
                            $result['missing'][$row->address][$row->destination] = true;
                        }
                    }
                });
        }

        return $result;
    }

    /** List exact findings, including sources that require manual review. */
    public function globalScan(string $actor): array
    {
        $scope = new DomainScope($actor, $this->database);
        if (! $scope->global()) {
            throw new \DomainException('Repair requires an active superadmin.');
        }
        $domains = $scope->domains()->orderBy('domain')->pluck('domain')->all();
        $missing = $this->findings($actor, $domains, null, true)['missing'];
        $selection = array_map('array_keys', $missing);
        $routes = $this->buildReview($actor, $selection, true);

        return ['routes' => $routes, 'revision' => hash('sha256', serialize([$actor, $routes]))];
    }

    /** Only a fresh scan can resolve submitted row numbers into destinations. */
    public function previewSelection(string $actor, string $revision, ?array $indices): array
    {
        $scan = $this->globalScan($actor);
        if ($scan['revision'] !== $revision) {
            throw new \DomainException('The scan has changed.');
        }
        $wanted = [];
        foreach ($indices ?? [] as $index) {
            if (! is_string($index) || ! ctype_digit($index) || isset($wanted[$index])) {
                throw new \InvalidArgumentException('Invalid selection.');
            }
            $wanted[$index] = true;
        }

        $selection = [];
        $index = 0;
        foreach ($scan['routes'] as $source => $item) {
            foreach ($item['targets'] as $target) {
                if ($item['plan']['permitted'] && ($indices === null || isset($wanted[$index]))) {
                    $selection[$source][] = $target;
                    unset($wanted[$index]);
                }
                $index++;
            }
        }
        if ($wanted !== [] || $selection === []) {
            throw new \InvalidArgumentException('No valid selection.');
        }

        return $this->buildReview($actor, $selection, false);
    }

    /**
     * Build a server-side review for selected missing routes. The selection
     * maps source addresses to the exact destinations to remove.
     *
     * @param  array<string, list<string>>  $selection
     */
    public function reviewRepair(string $actor, array $selection): array
    {
        if (! (new DomainScope($actor, $this->database))->global()) {
            throw new \DomainException('Repair requires an active superadmin.');
        }

        $domains = $this->repairDomains($selection);
        $missing = $this->findings($actor, $domains, array_keys($selection), true)['missing'];
        foreach ($selection as $source => $targets) {
            if (array_diff($targets, array_keys($missing[$source] ?? [])) !== []) {
                throw new \DomainException('The route selection is no longer available.');
            }
        }

        return $this->buildReview($actor, $selection, false);
    }

    private function buildReview(string $actor, array $selection, bool $includeBlocked): array
    {
        $aliases = new Alias(0, $actor, 1, $this->database);
        $forwards = new MailboxForwarding(0, $actor, 1, $this->database);
        $plans = $aliases->repairPlans($selection) + $forwards->repairPlans($selection);
        $review = [];
        ksort($selection);
        foreach ($selection as $source => $targets) {
            sort($targets);
            $plan = $plans[$source] ?? null;
            if ($plan === null || (! $includeBlocked && empty($plan['permitted']))) {
                throw new \DomainException('The route cannot be repaired automatically.');
            }
            $review[$source] = ['targets' => $targets, 'plan' => $plan];
        }

        return $review;
    }

    /** @return list<string> */
    private function repairDomains(array $selection): array
    {
        $domains = [];
        foreach ($selection as $source => $targets) {
            if (! is_array($targets) || ! array_is_list($targets) || $targets === []) {
                throw new \InvalidArgumentException('Invalid route selection.');
            }
            foreach ([$source, ...$targets] as $address) {
                if (! is_string($address) || substr_count($address, '@') !== 1) {
                    throw new \InvalidArgumentException('Invalid route address.');
                }
                $domains[strtolower(explode('@', $address, 2)[1])] = true;
            }
            if (count(array_unique($targets)) !== count($targets)) {
                throw new \InvalidArgumentException('Duplicate route selection.');
            }
        }
        ksort($domains);

        return array_keys($domains);
    }

    /**
     * Apply one reviewed batch atomically. Callers must keep the original
     * review server-side. Neither authorization nor actions are trusted.
     */
    public function repair(string $actor, array $review): array
    {
        $selection = [];
        foreach ($review as $source => $item) {
            $selection[$source] = $item['targets'] ?? null;
        }
        $domains = $this->repairDomains($selection);
        ksort($selection);

        return $this->database->connection()->transaction(function () use ($actor, $review, $selection, $domains): array {
            $admin = $this->database->table('admin')->where('username', $actor)
                ->where('active', true)->where('superadmin', true)->lockForUpdate()->first(['username']);
            if ($admin === null) {
                throw new \DomainException('Repair requires an active superadmin.');
            }
            // Mailbox and alias creation also lock the domain before inserting.
            foreach (array_chunk($domains, 350) as $batch) {
                $this->database->table('domain')->whereIn('domain', $batch)
                    ->orderBy('domain')->lockForUpdate()->get(['domain']);
            }
            foreach (array_chunk(array_keys($selection), 350) as $batch) {
                $this->database->table('alias_base')->whereIn('address', $batch)
                    ->orderBy('address')->lockForUpdate()->get(['address']);
            }

            $current = $this->reviewRepair($actor, $selection);
            if ($current !== $review) {
                throw new \DomainException('The route review has changed.');
            }

            return $this->applyLocked($actor, $current);
        }, 3);
    }

    public static function actionLabel(string $action): string
    {
        return Config::lang(match ($action) {
            'delete_alias' => 'pViewlog_action_delete_alias',
            'remove_destination' => 'route_remove_destination',
            'restore_local_delivery' => 'route_restore_delivery',
            'review' => 'route_keep',
        });
    }

    /** Convert explicit exclusions into the exact permitted selection. */
    public static function except(array $routes, array $keep): array
    {
        $actions = self::selectedActions($routes);
        $excluded = self::selectedActions($routes, $keep);

        return array_keys(array_diff_key($actions, $excluded));
    }

    /** Restrict even the preview to routes readable by this token. */
    public static function tokenRoutes(array $routes, array $abilities): array
    {
        if (! in_array('aliases:read', $abilities, true)) {
            return [];
        }
        foreach ($routes as &$route) {
            $required = $route['action'] === 'delete_alias' ? 'aliases:delete' : 'aliases:update';
            if (! in_array($required, $abilities, true)) {
                $route['permitted'] = false;
                $route['action'] = 'review';
            }
        }

        return $routes;
    }

    public function lockIncoming(string $username): void
    {
        $sources = (new AliasDestinations($this->database))->matching('=', $username);
        $this->database->table('alias_base')->whereIn('address', $sources)
            ->orderBy('address')->lockForUpdate()->get(['address']);
    }

    /** Only used by the mailbox operation after locking and rebuilding its preview. */
    public function cleanIncoming(string $username, string $actor, array $routes, ?array $selected): void
    {
        if ($this->database->connection()->transactionLevel() === 0) {
            throw new \LogicException('Mailbox cleanup requires a transaction.');
        }
        $current = [];
        foreach (self::selectedActions($routes, $selected) as $source => $action) {
            $current[$source] = ['targets' => [$username], 'plan' => $routes[$source]];
        }
        if ($current !== []) {
            $this->applyLocked($actor, $current);
        }
    }

    /** Use the same connection for locks, handler savepoints and audit rows. */
    private function applyLocked(string $actor, array $current): array
    {
        $aliases = new Alias(0, $actor, 1, $this->database);
        $forwards = new MailboxForwarding(0, $actor, 1, $this->database);
        $actions = [];
        foreach ($current as $source => $item) {
            $plan = $item['plan'];
            $handler = $plan['forwarding'] ? $forwards : $aliases;
            $row = $handler->find($source);
            $checked = $handler->repairPlan($source, $item['targets']);
            if ($row === null || empty($checked['permitted']) || $checked['action'] !== $plan['action']) {
                throw new \DomainException('The route review has changed.');
            }
            $remaining = array_values(array_diff($row['goto'], $item['targets']));
            $result = $plan['action'] === 'delete_alias'
                ? $aliases->remove($source)
                : $handler->update($source, ['goto' => $remaining]);
            if (! $result['saved']) {
                throw new \RuntimeException('Unable to apply route repair.');
            }
            $actions[$source] = $plan['action'];
        }

        return $actions;
    }

    /**
     * Select only from a fresh, server-side preview. Null uses all permitted
     * sources, whereas an explicit empty list keeps every reference.
     *
     * @param  array<string, array{permitted: bool, action: string}>  $routes
     * @param  list<string>|null  $selected
     * @return array<string, string>
     */
    public static function selectedActions(array $routes, ?array $selected = null): array
    {
        $actions = [];
        foreach ($routes as $source => $route) {
            if ($route['permitted']) {
                $actions[$source] = $route['action'];
            }
        }
        if ($selected === null) {
            return $actions;
        }

        $requested = [];
        foreach ($selected as $source) {
            if (! is_string($source) || ! isset($actions[$source]) || isset($requested[$source])) {
                throw new \InvalidArgumentException('Invalid route selection.');
            }
            $requested[$source] = true;
        }

        return array_intersect_key($actions, $requested);
    }

    /**
     * Use the handler's display row: Vacation and local delivery are separate
     * from goto. The returned preview carries no other recipient addresses.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $selected
     * @return array{forwarding: bool, local_copy: bool, active: bool, vacation: bool, last_destination: bool, action: string, permitted: bool}
     */
    public static function plan(array $row, array $selected, bool $forwarding): array
    {
        $local = ! empty($row['goto_mailbox']);
        $vacation = ! empty($row['on_vacation']);
        $targets = $row['goto'];
        if ($selected === [] || array_diff($selected, $targets) !== []) {
            throw new \InvalidArgumentException('Select existing delivery destinations.');
        }

        $last = ! $local && array_diff($targets, $selected) === [];
        $action = match (true) {
            ! $last => 'remove_destination',
            $forwarding => 'restore_local_delivery',
            $vacation => 'review',
            default => 'delete_alias',
        };
        $permitted = match ($action) {
            'delete_alias' => ! empty($row['_can_delete']),
            'review' => false,
            default => ! empty($row['_can_edit']),
        };

        return [
            'forwarding' => $forwarding,
            'local_copy' => $local,
            'active' => (bool) $row['active'],
            'vacation' => $vacation,
            'last_destination' => $last,
            'action' => $permitted ? $action : 'review',
            'permitted' => $permitted,
        ];
    }
}
