<?php

declare(strict_types=1);

namespace App\Console;

use App\Support\DomainAliasCli;
use App\Support\Pfa\CliDelete;
use App\Support\Pfa\CliEdit;
use App\Support\Pfa\CliResetmfa;
use App\Support\Pfa\CliScheme;
use App\Support\Pfa\CliView;
use App\Support\Pfa\MailboxForwarding;
use App\Support\PostfixAdmin;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class ManagePostfixAdmin extends Command
{
    protected $signature = 'pfa:manage {module?} {task?} {arguments?* : Record ID and field=value pairs}';

    protected $description = 'Manage PostfixAdmin records through the configured account handlers';

    private const MODULES = [...PostfixAdmin::HANDLERS, 'aliasdomain' => DomainAliasCli::class, 'forwarding' => MailboxForwarding::class];

    private const TASKS = [
        'add' => CliEdit::class,
        'update' => CliEdit::class,
        'view' => CliView::class,
        'delete' => CliDelete::class,
        'scheme' => CliScheme::class,
        'resetmfa' => CliResetmfa::class,
    ];

    public function handle(PostfixAdmin $backend): int
    {
        $module = $this->argument('module');
        $task = strtolower($this->argument('task') ?? 'help');
        if (in_array($module, [null, 'help', '--help', '-h'], true)) {
            $this->line('Usage: php artisan pfa:manage <module> <task> [id] [field=value ...]');
            $this->line('       postfixadmin-cli <module> <task> [id] [--field value ...]');
            $this->line('Modules: '.implode(', ', array_keys(self::MODULES)));
            $this->line('Tasks: help, '.implode(', ', array_keys(self::TASKS)));

            return self::SUCCESS;
        }

        $class = self::MODULES[$module] ?? null;
        if (! $class || ($task !== 'help' && ! isset(self::TASKS[$task]))) {
            $this->error($class ? "Unknown task $task" : "Unknown module $module");

            return self::INVALID;
        }
        if (! defined('POSTFIXADMIN_CLI')) {
            define('POSTFIXADMIN_CLI', 1);
        }
        if (! $backend->hasSupportedSchema()) {
            $this->error('The Postfix Admin schema is unsupported.');

            return self::FAILURE;
        }

        $backend->labels('en');
        $handler = new $class((int) ($task === 'add'));
        $allowed = array_map('strtolower', $handler->taskNames);
        if ($task === 'help') {
            $this->line("Usage: postfixadmin-cli $module <task> [id] [--field value ...]");
            $this->line('Tasks: '.implode(', ', $allowed));

            return self::SUCCESS;
        }
        if (! in_array($task, $allowed, true)) {
            $this->error("Unsupported task $task for $module");

            return self::INVALID;
        }

        $tokens = $this->argument('arguments');
        $id = array_shift($tokens);
        $help = in_array($id, ['help', '--help', '-h'], true);
        if (! $help && ($id === '' || ($id !== null && str_starts_with($id, '-'))
            || ($task === 'scheme' && $id !== null)
            || ($task !== 'scheme' && $id === null && ! $this->input->isInteractive()))) {
            $this->error('Invalid or missing record ID.');

            return self::INVALID;
        }
        try {
            $fields = $this->fields($tokens);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }
        $mailboxDelete = $module === 'mailbox' && $task === 'delete' && array_keys($fields) === ['keep'];
        if ($fields && ! $mailboxDelete && ! in_array($task, ['add', 'update'], true)) {
            $this->error('Only add and update accept fields.');

            return self::INVALID;
        }

        $action = self::TASKS[$task];
        $operation = new $action($this->output, $module, $handler, $task === 'add', $id, $fields, $this->input->isInteractive());
        if ($help) {
            $operation->help();

            return self::SUCCESS;
        }

        return $operation->execute();
    }

    /** @param list<string> $tokens
     * @return array<string,string>
     */
    private function fields(array $tokens): array
    {
        $fields = [];
        while ($tokens !== []) {
            $token = array_shift($tokens);
            if (str_contains($token, '=')) {
                [$key, $value] = explode('=', $token, 2);
            } elseif (str_starts_with($token, '-') && $tokens !== []) {
                $key = $token;
                $value = array_shift($tokens);
            } else {
                throw new InvalidArgumentException('Use field=value or --field value.');
            }
            $key = str_replace('-', '_', ltrim($key, '-'));
            if ($key === '' || isset($fields[$key])) {
                throw new InvalidArgumentException('Missing or duplicate field name.');
            }
            $fields[$key] = $value;
        }

        return $fields;
    }
}
