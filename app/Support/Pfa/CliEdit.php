<?php

namespace App\Support\Pfa;

// Derived from Postfix Admin model/CliEdit.php. See licenses/postfixadmin.

final class CliEdit extends CliTask
{
    public function execute(): int
    {
        return $this->id === null ? $this->interactive() : $this->saveFields($this->id);
    }

    private function saveFields(string $id): int
    {
        $fields = $this->handler->getStruct();
        $values = [];
        foreach ($this->fields as $key => $value) {
            $field = $fields[$key] ?? null;
            if (! $field || ! $field['editable'] || ! $field['display_in_form'] || $key === $this->handler->getId_field()) {
                $this->failure("Invalid parameter --$key");

                return 1;
            }
            $values[$key] = match ($field['type']) {
                'txtl' => explode(',', $value),
                'bool' => match (strtolower($value)) {
                    'y' => 1,
                    'n' => 0,
                    default => $value,
                },
                default => $value,
            };
        }

        return $this->save($id, $values);
    }

    private function interactive(): int
    {
        $handler = $this->handler;
        $fields = $handler->getStruct();
        $key = $handler->getId_field();
        $id = '';
        if (! $this->creating || $fields[$key]['editable']) {
            do {
                $id = $this->prompt($fields[$key]['label'].':');
                $errors = $handler->writeTargetErrors($id);
                if ($errors) {
                    $this->failure($errors);
                }
            } while ($errors);
        }

        $fields = match (true) {
            $handler instanceof Mailbox => $handler->editFields($id),
            $handler instanceof Alias && ! $this->creating => $handler->editFields($handler->find($id) ?? []),
            default => $fields,
        };
        $values = [$key => $id];
        foreach ($fields as $name => $field) {
            if (! $field['editable'] || ! $field['display_in_form'] || $key === $name) {
                continue;
            }
            $question = $field['label'].': '.($field['desc'] ?? '');
            $value = match ($field['type']) {
                'bool' => (int) ($this->prompt($question, ['y', 'n']) === 'y'),
                'enum' => $this->selectValue($question, array_values($field['options'])),
                'txtl' => $this->readList($question),
                'pass' => (string) $this->console->askHidden($question),
                default => $this->prompt($question),
            };
            if ($value === '' && ! $this->creating) {
                continue;
            }
            $values[$name] = $value;
            $errors = $handler->writeInputErrors($id, $values);
            if (isset($errors[$name])) {
                $this->failure($errors[$name]);

                return 1;
            }
        }

        return $this->save($id, $values);
    }

    private function selectValue(string $question, array $options): string
    {
        if (! $options) {
            throw new \RuntimeException('No choices available for '.$question);
        }
        foreach ($options as $index => $option) {
            $this->display(sprintf('[%d] %s', $index + 1, $option));
        }

        return $options[(int) $this->prompt($question, range(1, count($options))) - 1];
    }

    private function readList(string $question): array
    {
        $values = [];
        while (($item = $this->prompt($question)) !== '') {
            $values[] = $item;
            $question = 'Next item (leave blank to finish)';
        }

        return $values;
    }

    private function save(string $id, array $values): int
    {
        $handler = $this->handler;
        $result = $this->creating ? $handler->create($id, $values) : $handler->update($id, $values);
        if ($result['errors'] !== []) {
            $this->failure($result['errors']);
        }
        if (! $result['saved']) {
            return 1;
        }
        $this->display('');
        $this->display($result['messages']);
        $this->display(str_repeat('-', 60));

        return 0;
    }

    public function help(): void
    {
        $task = $this->creating ? 'add' : 'update';
        $this->display("Usage: postfixadmin-cli {$this->module} $task [id --field value ...]");
        $this->display("       php artisan pfa:manage {$this->module} $task [id field=value ...]");
        $this->display('Omit the ID for interactive input. Available fields:');
        foreach ($this->handler->getStruct() as $key => $field) {
            if ($field['editable'] && $field['display_in_form'] && $key !== $this->handler->getId_field()) {
                $this->display('  --'.str_replace('_', '-', $key).'  '.$field['label'].' '.($field['desc'] ?? ''));
            }
        }
    }
}
