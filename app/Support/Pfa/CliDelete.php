<?php

namespace App\Support\Pfa;

// Derived from Postfix Admin model/CliDelete.php. See licenses/postfixadmin.

final class CliDelete extends CliTask
{
    public function execute(): int
    {
        $address = $this->id ?? $this->prompt("Which {$this->module} do you want to delete?");
        if ($address === '') {
            return 1;
        }
        $handler = $this->handler;
        if ($handler instanceof Mailbox) {
            $preview = $handler->removalPreview($address);
            if ($preview === null) {
                $this->failure('Mailbox unavailable.');

                return 1;
            }
            $routes = $preview['routes'];
            $keep = $this->fields['keep'] ?? null;
            try {
                $selected = $keep === 'all' ? [] : RouteIntegrity::except($routes, $keep === null ? [] : explode(',', $keep));
            } catch (\InvalidArgumentException) {
                $this->failure('Invalid route selection.');

                return 1;
            }
            if ($this->interactive) {
                $selected = $this->chooseRoutes($routes, $selected);
                if ($selected === null || ! $this->console->confirm("Delete '$address' and apply the selected actions?", false)) {
                    return 0;
                }
            }
            $result = $handler->remove($address, $selected, $preview['revision']);
        } else {
            if ($this->id === null && ! $this->console->confirm("Delete '$address'?")) {
                return 0;
            }
            $result = $handler->remove($address);
        }
        if ($result['errors'] !== []) {
            $this->failure($result['errors']);
        }
        if (! $result['saved']) {
            return 1;
        }
        $this->display($result['messages']);

        return 0;
    }

    private function chooseRoutes(array $routes, array $selected): ?array
    {
        $available = array_keys(RouteIntegrity::selectedActions($routes));
        $picked = array_fill_keys($selected, true);
        while ($routes !== []) {
            $index = 0;
            foreach ($routes as $source => $route) {
                $number = $route['permitted'] ? (string) ++$index : '-';
                $mark = isset($picked[$source]) ? 'x' : ' ';
                $action = isset($picked[$source]) ? $route['action'] : 'review';
                $this->display("$number [$mark] $source  ".RouteIntegrity::actionLabel($action));
            }
            if ($available === []) {
                break;
            }
            $answer = strtolower((string) $this->console->ask('Toggle number, [A]ll, [N]one, [C]ontinue, [Q]uit', 'c'));
            if ($answer === 'q') {
                return null;
            }
            if ($answer === 'c') {
                break;
            }
            if ($answer === 'a' || $answer === 'n') {
                $picked = $answer === 'a' ? array_fill_keys($available, true) : [];
            } elseif (ctype_digit($answer) && isset($available[(int) $answer - 1])) {
                $key = $available[(int) $answer - 1];
                if (isset($picked[$key])) {
                    unset($picked[$key]);
                } else {
                    $picked[$key] = true;
                }
            }
        }

        return array_keys($picked);
    }

    public function help(): void
    {
        if ($this->handler instanceof Mailbox) {
            $this->display('Use keep=all or keep=source1,source2 to retain routes. --no-interaction applies the selection without prompting.');
        }
        $this->display("Usage: postfixadmin-cli {$this->module} delete [id]");
        $this->display("       php artisan pfa:manage {$this->module} delete [id]");
    }
}
