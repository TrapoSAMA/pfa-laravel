<?php

namespace App\Support\Pfa;

// Derived from Postfix Admin model/CliView.php. See licenses/postfixadmin.

final class CliView extends CliTask
{
    public function execute(): int
    {
        $address = $this->id ?? $this->prompt("Which {$this->module} do you want to view?");
        if ($address === '') {
            return 1;
        }
        $handler = $this->handler;

        $result = $handler->find($address);
        if ($result === null) {
            $this->failure($handler->notFoundMessage());

            return 1;
        }
        foreach ($handler->getStruct() as $field => $definition) {
            if (empty($definition['display_in_list']) || empty($definition['label'])) {
                continue;
            }
            if ($handler instanceof Alias && $field === 'goto_mailbox' && empty($result['is_mailbox'])) {
                continue;
            }
            $formatter = '_formatted_'.$field;
            $value = is_callable([$handler, $formatter]) ? $handler->{$formatter}($result) : ($result[$field] ?? '');
            $value = match ($definition['type']) {
                'txtl' => implode(', ', (array) $value),
                'bool' => Config::lang($value ? 'YES' : 'NO'),
                default => $value,
            };
            $this->display(sprintf('%20s: %s', $definition['label'], $value));
        }

        return 0;
    }

    public function help(): void
    {
        $this->display("Usage: postfixadmin-cli {$this->module} view [id]");
        $this->display("       php artisan pfa:manage {$this->module} view [id]");
    }
}
