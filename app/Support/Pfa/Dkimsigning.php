<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

final class Dkimsigning extends AccountRecord
{
    protected const TABLE = 'dkim_signing';

    protected const MODULE = 'dkimsigning';

    protected const FORM_CREATE_TITLE = 'pDkim_new_sign';

    protected const FORM_EDIT_TITLE = 'pDkim_edit_sign';

    protected const ALREADY_EXISTS = 'dkim_signing_already_exists';

    protected const DOES_NOT_EXIST = 'dkim_signing_does_not_exist';

    protected const CREATE_ACTION = 'create_dkim_signing_entry';

    protected const DELETE_ACTION = 'delete_dkim_signing_entry';

    protected const LABEL_FIELD = 'id';

    protected const COLUMNS = ['id', 'dkim_id', 'author'];

    protected const ORDER = ['__dkim_domain_selector', 'author'];

    /** @var list<string> */
    private array $authors = [];

    /** @var array<int, string> */
    private array $keys = [];

    protected function recordFields(): array
    {
        if ($this->domains !== []) {
            // Continue to use the account selectors, including installation field hooks.
            $domains = new DomainHandler(0, $this->actor);
            $domains->getList('1=1');
            /** @var array<string, mixed> $domainRows */
            $domainRows = $domains->result();
            $this->domains = array_values(array_intersect($this->domains, array_keys($domainRows)));

            $mailboxes = new MailboxHandler(0, $this->actor);
            $mailboxes->getList('1=1');
            /** @var array<string, mixed> $mailboxRows */
            $mailboxRows = $mailboxes->result();
            $this->authors = array_merge($this->domains, array_keys($mailboxRows));
            $this->keys = (new Dkim(0, $this->actor, database: $this->database))->signingOptions();
        }

        $keyTable = table_by_key('dkim');
        $selector = db_mysql() ? "CONCAT(domain_name, ':', selector)" : "(domain_name || ':' || selector)";

        return [
            'id' => PFAHandler::pacol(0, 0, 1, 'num', 'pFetchmail_field_id', '', dont_write_to_db: 1),
            'dkim_id' => PFAHandler::pacol(1, 1, 1, 'enma', 'pDkim_field_dkim_id', 'pDkim_field_dkim_id_desc', options: $this->keys),
            '__dkim_domain_selector' => PFAHandler::pacol(0, 0, 1, 'text', 'pDkim_field_domain_and_selector', '', dont_write_to_db: 1,
                extrafrom: "LEFT JOIN (SELECT id AS __dkim_id, $selector AS __dkim_domain_selector, description AS __dkim_description FROM $keyTable) AS __dkim ON __dkim_id = dkim_id"),
            '__dkim_description' => PFAHandler::pacol(0, 0, 1, 'text', 'pDkim_field_description', '', dont_write_to_db: 1),
            'author' => PFAHandler::pacol(1, 1, 1, 'enum', 'pDkim_field_author', 'pDkim_field_author_desc', options: $this->authors),
        ];
    }

    protected function scope(): Builder
    {
        // Match the legacy rule's domain part, including stored authors whose
        // mailbox has since been removed. Apply scope before SQL pagination.
        $domain = match (true) {
            db_mysql() => "CASE WHEN LOCATE('@', author) > 1 THEN SUBSTRING_INDEX(SUBSTRING_INDEX(author, '@', 2), '@', -1) ELSE author END",
            db_pgsql() => "CASE WHEN strpos(author, '@') > 1 THEN split_part(author, '@', 2) ELSE author END",
            default => "CASE WHEN instr(author, '@') > 1 THEN substr(substr(author, instr(author, '@') + 1) || '@', 1, instr(substr(author, instr(author, '@') + 1) || '@', '@') - 1) ELSE author END",
        };

        return $this->database->table('dkim_signing')->whereIn(new Expression($domain), $this->domains);
    }

    protected function validateScope(array &$values): void
    {
        if (($this->new || array_key_exists('author', $values))
            && ! in_array($values['author'] ?? null, $this->authors, true)) {
            $this->errormsg['author'] = Config::lang_f('invalid_value_given', 'author');
        }
        if ($this->new || array_key_exists('dkim_id', $values)) {
            $id = $values['dkim_id'] ?? null;
            if ((! is_string($id) && ! is_int($id)) || ! array_key_exists($id, $this->keys)) {
                $this->errormsg['dkim_id'] = Config::lang_f('invalid_value_given', 'dkim_id');
            }
        }
    }

    protected function deleteAudit(array $row): array
    {
        $author = $row['author'] ?? '';
        $id = $row['id'] ?? '';

        return [is_string($author) ? $author : '', is_scalar($id) ? (string) $id : ''];
    }
}
