<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\PostfixAdminDatabase;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/** Callers supply an authenticated actor, or use expire() from the local maintenance command. */
final readonly class Vacation
{
    private const PRESETS = [0 => 'reply_once', 86400 => 'reply_once_per_day', 604800 => 'reply_once_per_week'];

    private const UNITS = ['hours' => 3600, 'days' => 86400];

    private const MAX_INTERVAL = 2147483647;

    public function __construct(private PostfixAdminDatabase $database) {}

    public static function aliasTarget(string $mailbox, ?string $domain = null): string
    {
        return str_replace('@', '#', $mailbox).'@'.($domain ?? Config::read_string('vacation_domain'));
    }

    public function supported(): bool
    {
        return Config::bool('vacation') && Config::bool('vacation_control');
    }

    public function allows(string $actor, string $mailbox, bool $administrator): bool
    {
        if ($actor === '' || self::domain($mailbox) === '') {
            return false;
        }
        if (! $administrator) {
            return $actor === $mailbox && Config::bool('vacation_control');
        }

        return Config::bool('vacation_control_admin')
            && $this->database->table('admin')->where('username', $actor)->where('active', true)->exists()
            && in_array($this->database->table('domain_admins')->where('username', $actor)
                ->where('active', true)->whereIn('domain', [self::domain($mailbox), 'ALL'])->count(), [1, 2], true);
    }

    public function mailbox(string $mailbox): ?object
    {
        return $this->database->table('mailbox')->where('username', $mailbox)->first(['username', 'active']);
    }

    /** @return array<string, mixed>|false */
    public function details(string $mailbox): array|false
    {
        $row = $this->entry($mailbox)->first(['subject', 'body', 'active', 'interval_time', 'activefrom', 'activeuntil']);

        return $row === null ? false : [
            'subject' => $row->subject,
            'body' => $row->body,
            'active' => in_array($row->active, [true, 1, '1', 't'], true),
            'interval_time' => $row->interval_time,
            'activeFrom' => $row->activefrom,
            'activeUntil' => $row->activeuntil,
        ];
    }

    public function isAway(string $mailbox): bool
    {
        $goto = $this->alias($mailbox)->value('goto');

        return is_string($goto) && in_array(self::aliasTarget($mailbox), explode(',', $goto), true);
    }

    /** @return array{selection: string, amount: string, unit: string, options: array<int|string,string>} */
    public function intervalForm(int $seconds): array
    {
        $options = array_map(static fn (string $key): string => Config::lang($key), self::PRESETS);
        $selection = (string) $seconds;
        $amount = '1';
        $unit = 'hours';
        if (! isset($options[$seconds])) {
            // Preserve intervals written by older clients, even fractions of an hour.
            if ($seconds % self::UNITS['hours'] !== 0) {
                $options[$seconds] = $seconds === 1 ? Config::lang('reply_every_mail') : Config::lang('pVacation_reply_delay_time_text').' ('.$seconds.')';
            } else {
                $selection = 'custom';
                $unit = $seconds % self::UNITS['days'] === 0 ? 'days' : 'hours';
                $amount = (string) intdiv($seconds, self::UNITS[$unit]);
            }
        }
        $options['custom'] = Config::lang('reply_custom');

        return compact('selection', 'amount', 'unit', 'options');
    }

    public function intervalSeconds(string $selection, string $amount, string $unit, int $current): ?int
    {
        if ($selection !== 'custom') {
            return isset(self::PRESETS[$selection]) || $selection === (string) $current ? (int) $selection : null;
        }
        $scale = self::UNITS[$unit] ?? null;
        if ($scale === null || ! preg_match('/^[1-9][0-9]*$/D', $amount) || (int) $amount > intdiv(self::MAX_INTERVAL, $scale)) {
            return null;
        }

        return (int) $amount * $scale;
    }

    public function defaultEnd(): DateTimeImmutable
    {
        // The existing MySQL TIMESTAMP column uses this portable upper date.
        return new DateTimeImmutable(db_mysql() ? '2038-01-18' : '2099-12-31');
    }

    public function dateError(DateTimeInterface $from, DateTimeInterface $until, DateTimeInterface $now): ?string
    {
        return match (true) {
            $until < $now => 'pVacation_until_before_today',
            $until < $from => 'pVacation_until_before_from',
            default => null,
        };
    }

    public function enable(
        string $actor,
        string $mailbox,
        bool $administrator,
        string $subject,
        string $body,
        int $interval,
        DateTimeInterface $from,
        DateTimeInterface $until,
        ?DateTimeInterface $now = null,
        ?bool $expectActive = null,
    ): bool {
        if ($interval < 0 || $interval > self::MAX_INTERVAL || $this->dateError($from, $until, $now ?? new DateTimeImmutable) !== null) {
            return false;
        }

        return $this->change($actor, $mailbox, $administrator, [
            'domain' => self::domain($mailbox),
            'subject' => $subject,
            'body' => $body,
            'interval_time' => $interval,
            'active' => true,
            'activefrom' => $from->format('Y-m-d H:i:s'),
            'activeuntil' => $until->format('Y-m-d H:i:s'),
        ] + (db_pgsql() ? [] : ['cache' => '']), $expectActive);
    }

    public function disable(string $actor, string $mailbox, bool $administrator = false): bool
    {
        return $this->change($actor, $mailbox, $administrator);
    }

    /** @return list<string> */
    public function expiredMailboxes(): array
    {
        /** @var list<string> $mailboxes */
        $mailboxes = $this->expired($this->database->table('vacation'))->pluck('email')->all();

        return $mailboxes;
    }

    public function expire(string $mailbox): bool
    {
        return $this->change(null, $mailbox, false);
    }

    /** @param array<string, bool|int|string>|null $settings */
    private function change(?string $actor, string $mailbox, bool $administrator, ?array $settings = null, ?bool $expectActive = null): bool
    {
        $connection = $this->database->connection();
        try {
            $changed = $connection->transaction(function () use ($actor, $mailbox, $administrator, $settings, $connection, $expectActive): ?bool {
                if ($actor !== null && (! Config::bool('vacation') || ! $this->allows($actor, $mailbox, $administrator))) {
                    return false;
                }
                $account = $this->database->table('mailbox')->where('username', $mailbox)->lockForUpdate()->first(['active']);
                if ($actor !== null && ($account === null || (! $administrator && ! in_array($account->active, [true, 1, '1', 't'], true)))) {
                    return false;
                }

                $alias = $this->alias($mailbox);
                $goto = (clone $alias)->lockForUpdate()->value('goto');
                $entry = $this->entry($mailbox);
                if ($expectActive !== null && $this->isAway($mailbox) !== $expectActive) {
                    return false;
                }
                if ($actor === null && $this->expired(clone $entry)->lockForUpdate()->first(['email']) === null) {
                    return null; // A user renewed or disabled this entry after the initial scan.
                }
                if (! is_string($goto)) {
                    return false;
                }

                $target = self::aliasTarget($mailbox);
                $destinations = array_values(array_filter(explode(',', $goto), static fn (string $address): bool => $address !== '' && $address !== $target));
                $modified = $connection->raw('CURRENT_TIMESTAMP');
                if ($settings === null) {
                    $entry->update(['active' => false, 'modified' => $modified]);
                } else {
                    $destinations[] = $target;
                    $this->database->table('vacation')->upsert(
                        [$settings + ['email' => $mailbox, 'created' => $modified, 'modified' => $modified]],
                        ['email'],
                        [...array_keys($settings), 'modified'],
                    );
                }
                $alias->update(['goto' => implode(',', $destinations), 'modified' => $modified]);
                $this->database->table('vacation_notification')->where('on_vacation', $mailbox)->delete();

                return true;
            }, 3);
        } catch (QueryException $error) {
            error_log('Vacation database operation failed. SQLSTATE: '.$error->getCode());

            return false;
        }

        if ($changed === true) {
            db_log(self::domain($mailbox), 'edit_alias', $mailbox, $actor);
        }

        return $changed !== false;
    }

    private function entry(string $mailbox): Builder
    {
        return $this->database->table('vacation')->where('email', $mailbox);
    }

    private function alias(string $mailbox): Builder
    {
        return $this->database->table('alias')->where('address', $mailbox);
    }

    private function expired(Builder $query): Builder
    {
        return $query->where('active', true)->whereRaw('activeuntil <= CURRENT_TIMESTAMP');
    }

    private static function domain(string $mailbox): string
    {
        $separator = strrpos($mailbox, '@');

        return $separator === false ? '' : substr($mailbox, $separator + 1);
    }
}
