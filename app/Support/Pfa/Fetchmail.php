<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Illuminate\Database\Query\Builder;

final class Fetchmail extends AutoNumberedAccount
{
    protected const TABLE = 'fetchmail';

    protected const MODULE = 'fetchmail';

    protected const FORM_CREATE_TITLE = 'pMenu_fetchmail';

    protected const FORM_EDIT_TITLE = 'pMenu_fetchmail';

    protected const ALREADY_EXISTS = 'fetchmail_already_exists';

    protected const DOES_NOT_EXIST = 'fetchmail_does_not_exist';

    protected const CREATE_ACTION = 'create_fetchmail';

    protected const EDIT_ACTION = 'edit_fetchmail';

    protected const DELETE_ACTION = 'delete_fetchmail';

    protected const GLOBAL_ROLE_SETTING = null;

    protected const PREFILL = ['mailbox'];

    protected const LABEL_FIELD = 'id';

    protected const COLUMNS = ['id', 'domain', 'mailbox', 'src_user'];

    protected const ORDER = ['domain', 'mailbox'];

    protected const SECRET_FIELDS = ['src_password'];

    protected const WRITE_ONLY_FIELDS = ['src_password'];

    protected const NONSEARCHABLE_FIELDS = ['validation_state'];

    /** @var list<string> */
    private array $mailboxes = [];

    protected function recordFields(): array
    {
        $src_auth_options = ['password', 'kerberos_v5', 'kerberos', 'kerberos_v4', 'gssapi', 'cram-md5', 'otp', 'ntlm', 'msn', 'ssh', 'any'];
        $src_protocol_options = ['POP3', 'IMAP', 'POP2', 'ETRN', 'AUTO'];

        $extra = Config::intbool('fetchmail_extra_options');
        require_once base_path('ADDITIONS/fetchmail.php');

        $fields = [
            'id' => AccountField::define(0, 0, 1, 'num', '', '', '', [], 0, 1),
            'domain' => AccountField::define(0, 0, 1, 'text', '', ''),
            'mailbox' => AccountField::define(1, 1, 1, 'enum', 'pFetchmail_field_mailbox', 'pFetchmail_desc_mailbox'),
            'src_server' => AccountField::define(1, 1, 1, 'text', 'pFetchmail_field_src_server', 'pFetchmail_desc_src_server'),
            'src_port' => AccountField::define(1, 1, 1, 'num', 'pFetchmail_field_src_port', 'pFetchmail_desc_src_port', 0),
            'src_auth' => AccountField::define(1, 1, 1, 'enum', 'pFetchmail_field_src_auth', 'pFetchmail_desc_src_auth', '', $src_auth_options),
            'src_user' => AccountField::define(1, 1, 1, 'text', 'pFetchmail_field_src_user', 'pFetchmail_desc_src_user'),
            'src_password' => AccountField::define(1, 1, 0, 'b64p', 'pFetchmail_field_src_password', 'pFetchmail_desc_src_password'),
            'src_folder' => AccountField::define(1, 1, 1, 'text', 'pFetchmail_field_src_folder', 'pFetchmail_desc_src_folder'),
            'poll_time' => AccountField::define(1, 1, 1, 'num', 'pFetchmail_field_poll_time', 'pFetchmail_desc_poll_time', 10),
            'fetchall' => AccountField::define(1, 1, 1, 'bool', 'pFetchmail_field_fetchall', 'pFetchmail_desc_fetchall'),
            'keep' => AccountField::define(1, 1, 1, 'bool', 'pFetchmail_field_keep', 'pFetchmail_desc_keep'),
            'protocol' => AccountField::define(1, 1, 1, 'enum', 'pFetchmail_field_protocol', 'pFetchmail_desc_protocol', '', $src_protocol_options),
            'usessl' => AccountField::define(1, 1, 1, 'bool', 'pFetchmail_field_usessl', 'pFetchmail_desc_usessl'),
            'sslcertck' => AccountField::define(1, 1, 1, 'bool', 'pFetchmail_field_sslcertck', ''),
            'sslcertpath' => AccountField::define($extra, $extra, $extra, 'text', 'pFetchmail_field_sslcertpath', ''),
            'sslfingerprint' => AccountField::define($extra, $extra, $extra, 'text', 'pFetchmail_field_sslfingerprint', ''),
            'extra_options' => AccountField::define($extra, $extra, $extra, 'text', 'pFetchmail_field_extra_options', 'pFetchmail_desc_extra_options'),
            'mda' => AccountField::define($extra, $extra, $extra, 'text', 'pFetchmail_field_mda', 'pFetchmail_desc_mda'),
            'date' => AccountField::define(0, 0, 1, 'text', 'pFetchmail_field_date', 'pFetchmail_desc_date', '2000-01-01'),
            'returned_text' => AccountField::define(0, 0, 1, 'text', 'pFetchmail_field_returned_text', 'pFetchmail_desc_returned_text'),
            'active' => AccountField::define(1, 1, 1, 'bool', 'active', '', 1),
            'created' => AccountField::define(0, 0, 0, 'ts', 'created', ''),
            'modified' => AccountField::define(0, 0, 1, 'ts', 'last_modified', ''),
        ];

        if ($this->domains !== []) {
            $handler = new Mailbox(0, $this->actor);
            $rows = $handler->search();
            $this->mailboxes = array_keys($rows);
        }
        $fields['mailbox']['options'] = $this->mailboxes;
        if (self::validationEnabled()) {
            $fields['active']['default'] = 0;
            $fields['validation_state'] = AccountField::define(0, 0, 1, 'text', '', '', dont_write_to_db: 1);
        }

        return $fields;
    }

    protected function scope(): Builder
    {
        return $this->database->table('fetchmail')->whereIn('domain', $this->domains);
    }

    protected function validateOperation(array &$values, array &$errors): void
    {
        if ($this->new || array_key_exists('mailbox', $values)) {
            $mailbox = $values['mailbox'] ?? null;
            $domain = is_string($mailbox) ? (explode('@', $mailbox)[1] ?? '') : '';
            if (! in_array($mailbox, $this->mailboxes, true) || ! in_array($domain, $this->domains, true)) {
                $errors['mailbox'] = Config::lang_f('invalid_value_given', 'mailbox');
            } else {
                $values['domain'] = $domain;
            }
        }
        if (array_key_exists('src_server', $values)) {
            $server = $values['src_server'];
            $message = is_string($server) && $server !== '' ? check_domain($server) : Config::lang('pFetchmail_server_missing');
            if ($message !== '') {
                $errors['src_server'] = $message;
            }
        }
        foreach (['src_user' => 'pFetchmail_user_missing', 'src_password' => 'pFetchmail_password_missing'] as $field => $error) {
            if (array_key_exists($field, $values) && $values[$field] === '') {
                $errors[$field] = Config::lang($error);
            }
        }
        $keyFile = Config::read_string('fetchmail_password_key_file');
        if (!isset($errors['src_password']) && isset($values['src_password']) && $keyFile !== '') {
            try {
                $values['src_password'] = \PostfixAdmin\Fetchmail\encodePassword(base64_decode($values['src_password'], true), $keyFile);
            } catch (\RuntimeException) {
                $errors['src_password'] = Config::lang_f('invalid_value_given', 'src_password');
            }
        }
        if (isset($values['poll_time']) && is_numeric($values['poll_time']) && $values['poll_time'] < 1) {
            $errors['poll_time'] = Config::lang_f('must_be_numeric_bigger_than_null', 'poll_time');
        }
    }

    public static function validationEnabled(): bool
    {
        return Config::bool('fetchmail_validation_enabled');
    }

    protected function prepareWrite(int|string|null $id, array $values): ?array
    {
        $enabled = self::validationEnabled();
        if (!$enabled && $id === null) {
            return $values;
        }
        $record = $id === null ? null : $this->scope()->where('id', $id)->first();
        if (!$enabled && empty($record->validation_state)) {
            return $values;
        }
        require_once base_path('ADDITIONS/fetchmail.php');
        if ($record === null || \PostfixAdmin\Fetchmail\connectionChanged((array) $record, $values)) {
            $values['validation_state'] = \PostfixAdmin\Fetchmail\pendingValidation();
            if ($enabled) {
                $values['active'] = 0;
            }
        } elseif ($enabled && !empty($values['active']) && !str_starts_with($record->validation_state, 'ok:')) {
            return null;
        }

        return $values;
    }

    public function validateConnection(string $id): ?string
    {
        if (!self::validationEnabled() || empty($this->find($id)['_can_edit'])) {
            return null;
        }
        $row = $this->scope()->where('id', $id)->first();
        if ($row === null) {
            return null;
        }
        $status = \PostfixAdmin\Fetchmail\checkConnection(
            (array) $row,
            Config::read_string('fetchmail_binary'),
            Config::read_string('fetchmail_allowed_endpoints'),
            Config::read_string('fetchmail_password_key_file'),
        );
        $values = [
            'validation_state' => $status . ':' . bin2hex(random_bytes(16)),
            'active' => $status === 'ok',
        ];
        $updated = $this->scope()->where('id', $id)->where('validation_state', $row->validation_state)->update($values);

        return $updated === 1 ? $status : 'pending';
    }

    protected function saveAuditDomain(array $values): string
    {
        $domain = $values['domain'] ?? '';

        return is_string($domain) ? $domain : '';
    }

    protected function deleteAudit(array $row): array
    {
        $id = $row['id'] ?? '';

        return is_scalar($id) ? [(string) $id, (string) $id] : ['', ''];
    }

    protected function removalLabel(array $row, string $fallback): string
    {
        $user = $row['src_user'] ?? '';
        $mailbox = $row['mailbox'] ?? '';

        return (is_string($user) ? $user : '').' -> '.(is_string($mailbox) ? $mailbox : '');
    }
}
