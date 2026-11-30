<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\Config;
use App\Support\Pfa\AccountField;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/**
 * The caller supplies the authenticated mailbox identity and the requested ID.
 * The same-account policy and active row are verified again before saving.
 *
 * @phpstan-import-type Field from DomainAliasFields
 */
final readonly class MailboxName
{
    public function __construct(private PostfixAdminDatabase $database) {}

    public static function canEdit(string $username): bool
    {
        $policy = Config::read('edit_mailbox_name');
        $separator = strrpos($username, '@');
        if ($separator === false) {
            return false;
        }

        return $policy === 'YES'
            || (is_array($policy) && in_array(substr(strtolower($username), $separator + 1), $policy, true));
    }

    public static function valid(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[^\p{Cc}]{0,255}\z/u', $name) === 1;
    }

    /** @return array<string, Field> */
    public function fields(): array
    {
        $fields = [
            'username' => AccountField::define(0, 1, 1, 'text', 'mailbox', ''),
            'name' => AccountField::define(1, 1, 1, 'text', 'name', 'pCreate_mailbox_name_text'),
            '_can_delete' => AccountField::define(0, 0, 1, 'vnum', '', '', dont_write_to_db: 1, select: '0 as _can_delete'),
            '_can_edit' => AccountField::define(0, 0, 1, 'vnum', '', '', dont_write_to_db: 1, select: '1 as _can_edit'),
        ];
        $hook = Config::read('mailbox_struct_hook');

        /** @var array<string, Field> $fields */
        $fields = is_callable($hook) ? $hook($fields) : $fields;

        return $fields;
    }

    /** @return array<string, mixed>|null */
    public function find(string $actor, string $id): ?array
    {
        if (! self::canEdit($actor) || strcasecmp($actor, $id) !== 0) {
            return null;
        }

        $query = $this->lookup($actor);
        $fields = $this->fields();
        $record = $this->database->projectFields('mailbox', ['username', 'name'], $query, $fields)->first();

        return $record === null ? null : (array) $record;
    }

    /** @return array{list<string>, list<string>} Success notices and errors or hook warnings. */
    public function update(string $actor, string $id, ?string $name): array
    {
        if (! self::canEdit($actor) || strcasecmp($actor, $id) !== 0) {
            return [[], [Config::lang_f('edit_not_allowed', $id)]];
        }
        if (! self::valid($name)) {
            return [[], [Config::lang('pUsers_name_invalid')]];
        }

        try {
            $mailbox = $this->database->connection()->transaction(function () use ($actor, $id, $name): ?object {
                $query = $this->lookup($actor);
                $mailbox = (clone $query)->lockForUpdate()->first(['username', 'maildir', 'quota']);
                $field = $this->fields()['name'] ?? null;
                if ($mailbox === null || empty($this->find($actor, $id)['_can_edit'])
                    || empty($field['editable']) || $field['not_in_db'] || $field['dont_write_to_db']) {
                    return null;
                }

                $query->update(['name' => $name, 'modified' => $this->database->connection()->raw('CURRENT_TIMESTAMP')]);

                return $mailbox;
            }, 3);
        } catch (QueryException $error) {
            report($error);

            return [[], [Config::lang_f('mailbox_update_failed', $actor)]];
        }

        if ($mailbox === null) {
            return [[], [Config::lang_f('edit_not_allowed', $id)]];
        }

        $warnings = [];
        $command = Config::read_string('mailbox_postedit_script');
        if ($command !== '' && ! MailboxScripts::runChange($command, $actor, $mailbox->maildir, $mailbox->quota)) {
            $warnings[] = Config::lang('mailbox_postedit_failed');
        }

        $domain = explode('@', $actor)[1];
        db_log($domain, 'edit_mailbox', $actor, $actor);

        return [[Config::lang_f('mailbox_updated', $actor)], $warnings];
    }

    private function lookup(string $username): Builder
    {
        return $this->database->table('mailbox')->where('username', $username)->where('active', true);
    }
}
