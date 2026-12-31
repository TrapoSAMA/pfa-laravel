<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\DomainAliasCli;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Output\OutputInterface;

abstract class CliTask
{
    /** @param array<string,string> $fields */
    public function __construct(
        protected readonly OutputStyle $console,
        protected readonly string $module,
        protected readonly AccountRecord|DomainAliasCli $handler,
        protected readonly bool $creating,
        protected readonly ?string $id,
        protected readonly array $fields,
        protected readonly bool $interactive = true,
    ) {}

    abstract public function execute(): int;

    abstract public function help(): void;

    protected function prompt(string $label, array $choices = []): string
    {
        if (! $choices) {
            return (string) $this->console->ask($label);
        }

        do {
            $answer = strtolower((string) $this->console->ask($label.' ('.implode('/', $choices).')'));
        } while (! in_array($answer, array_map('strval', $choices), true));

        return $answer;
    }

    protected function display(string|array $lines): void
    {
        $this->console->writeln($lines, OutputInterface::OUTPUT_RAW);
    }

    protected function failure(string|array $messages): void
    {
        $this->console->getErrorStyle()->writeln($messages, OutputInterface::OUTPUT_RAW);
    }
}
