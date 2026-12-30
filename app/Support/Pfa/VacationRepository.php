<?php

declare(strict_types=1);

namespace App\Support\Pfa;

// Virtual Vacation. See DOCUMENTS/VACATION-CREDITS.txt for contributors.

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use RuntimeException;

final class VacationRepository
{
    /** @var array<string, string> */
    private array $tables;

    /** @param array<string, string> $tables */
    public function __construct(private readonly PDO $database, array $tables, private readonly string $databaseType)
    {
        foreach (['vacation', 'vacation_notification', 'mailbox'] as $key) {
            $identifier = (string) ($tables[$key] ?? $key);
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/', $identifier)) {
                throw VacationException::configuration("Unsafe table identifier: {$identifier}");
            }
            $this->tables[$key] = $this->quoteIdentifier($identifier);
        }
    }

    /** @return array<string, mixed>|null */
    public function findActiveVacation(string $email): ?array
    {
        // Postfix already resolved forwarding and encoded the mailbox for this delivery.
        $statement = $this->database->prepare(
            'SELECT email, subject, body, activefrom, activeuntil, interval_time, active '
            ."FROM {$this->tables['vacation']} WHERE email = ?"
        );
        $statement->execute([strtolower($email)]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row) || ! $this->databaseBoolean($row['active'] ?? false)) {
            return null;
        }
        $now = time();
        $from = strtotime((string) ($row['activefrom'] ?? ''));
        $until = strtotime((string) ($row['activeuntil'] ?? ''));
        if ($from === false || $until === false || $from > $now || $until < $now) {
            return null;
        }

        return $row;
    }

    public function claimNotification(array $vacation, string $sender): bool
    {
        $email = strtolower((string) $vacation['email']);
        $sender = strtolower($sender);
        try {
            $insert = $this->database->prepare(
                "INSERT INTO {$this->tables['vacation_notification']} "
                .'(on_vacation, notified) VALUES (?, ?)'
            );
            $insert->execute([$email, $sender]);

            return true;
        } catch (PDOException $exception) {
            if (! in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw $exception;
            }
        }

        $interval = max(0, (int) ($vacation['interval_time'] ?? 0));
        $timestampStatement = $this->database->query('SELECT CURRENT_TIMESTAMP');
        $databaseTimestamp = $timestampStatement === false ? false : $timestampStatement->fetchColumn();
        if (! is_string($databaseTimestamp) || $databaseTimestamp === '') {
            throw new RuntimeException('The database did not return its current timestamp');
        }
        $databaseNow = new DateTimeImmutable($databaseTimestamp, new DateTimeZone('UTC'));
        $conditions = [];
        $parameters = [];
        $activeFrom = trim((string) ($vacation['activefrom'] ?? ''));
        if ($activeFrom !== '') {
            $conditions[] = 'notified_at < ?';
            $parameters[] = $activeFrom;
        }
        if ($interval > 0) {
            $conditions[] = 'notified_at < ?';
            $parameters[] = $databaseNow->modify("-{$interval} seconds")->format('Y-m-d H:i:s');
        }
        if ($conditions === []) {
            return false;
        }
        array_push($parameters, $email, $sender);
        $update = $this->database->prepare(
            "UPDATE {$this->tables['vacation_notification']} SET notified_at = CURRENT_TIMESTAMP "
            .'WHERE ('.implode(' OR ', $conditions).') AND on_vacation = ? AND notified = ?'
        );
        $update->execute($parameters);

        return $update->rowCount() === 1;
    }

    public function accountName(string $email): string
    {
        $statement = $this->database->prepare("SELECT name FROM {$this->tables['mailbox']} WHERE username = ?");
        $statement->execute([$email]);
        $name = $statement->fetchColumn();

        return is_string($name) ? trim($name) : '';
    }

    public function forgetNotification(string $vacationAddress, string $sender): void
    {
        $statement = $this->database->prepare(
            "DELETE FROM {$this->tables['vacation_notification']} WHERE on_vacation = ? AND notified = ?"
        );
        $statement->execute([strtolower($vacationAddress), strtolower($sender)]);
    }

    private function databaseBoolean(mixed $value): bool
    {
        return in_array(strtolower((string) $value), ['1', 't', 'true', 'y', 'yes'], true);
    }

    private function quoteIdentifier(string $identifier): string
    {
        return $this->databaseType === 'mysql' ? "`{$identifier}`" : '"'.$identifier.'"';
    }
}
