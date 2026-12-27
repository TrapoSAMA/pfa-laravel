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

    public static function userEnabled(): bool
    {
        return Config::bool('fetchmail') && Config::bool('user_fetchmail');
    }

    protected function mayAccess(): bool
    {
        if ($this->administratorPortal) {
            return parent::mayAccess();
        }

        return self::userEnabled() && $this->actor !== ''
            && $this->database->table('mailbox')->where('username', $this->actor)->where('active', true)->exists();
    }

    public function webformConfig(): array
    {
        return parent::webformConfig() + ['user_hardcoded_field' => self::userEnabled() ? 'mailbox' : ''];
    }

    protected function recordFields(): array
    {
        $src_auth_options = ['password', 'kerberos_v5', 'kerberos', 'kerberos_v4', 'gssapi', 'cram-md5', 'otp', 'ntlm', 'msn', 'ssh', 'any'];
        $src_protocol_options = ['POP3', 'IMAP', 'POP2', 'ETRN', 'AUTO'];

        $extra = $this->administratorPortal ? Config::intbool('fetchmail_extra_options') : 0;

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

        if (!$this->administratorPortal) {
            $this->mailboxes = [$this->actor];
            $fields['mailbox']['default'] = $this->actor;
            $fields['mailbox']['display_in_form'] = 0;
            $fields['mailbox']['editable'] = 0;
        } elseif ($this->domains !== []) {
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
        $query = $this->database->table('fetchmail');

        return $this->administratorPortal
            ? $query->whereIn('domain', $this->domains)
            : $query->where('mailbox', $this->actor);
    }

    protected function validateOperation(array &$values, array &$errors): void
    {
        if (!$this->administratorPortal) {
            $values['mailbox'] = $this->actor;
            $values['domain'] = explode('@', $this->actor, 2)[1] ?? '';
            foreach (['mda', 'extra_options', 'sslcertpath', 'sslfingerprint'] as $option) {
                if ($this->new) {
                    $values[$option] = '';
                } else {
                    unset($values[$option]);
                }
            }
        } elseif ($this->new || array_key_exists('mailbox', $values)) {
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
        if (isset($values['protocol'], $values['usessl'], $values['src_port']) && (int) $values['src_port'] === 0
            && in_array($values['protocol'], ['POP3', 'IMAP'], true)) {
            $ssl = FetchmailTransport::enabled($values['usessl']);
            $values['src_port'] = $values['protocol'] === 'IMAP' ? ($ssl ? 993 : 143) : ($ssl ? 995 : 110);
        }
        if (FetchmailOAuth::oauthProvider($values) !== null && in_array(strtolower($values['src_server']), self::oauthHosts(), true)) {
            if ($this->new) {
                $values['src_password'] = 'oauth:pending';
            } else {
                unset($values['src_password']);
            }
        }
        foreach (['src_user' => 'pFetchmail_user_missing', 'src_password' => 'pFetchmail_password_missing'] as $field => $error) {
            if (array_key_exists($field, $values) && $values[$field] === '') {
                $errors[$field] = Config::lang($error);
            }
        }
        $keyFile = Config::read_string('fetchmail_password_key_file');
        if (!isset($errors['src_password']) && isset($values['src_password']) && $keyFile !== '' && $values['src_password'] !== 'oauth:pending') {
            try {
                $values['src_password'] = FetchmailOAuth::encodePassword(base64_decode($values['src_password'], true), $keyFile);
            } catch (\RuntimeException) {
                $errors['src_password'] = Config::lang_f('invalid_value_given', 'src_password');
            }
        }
        if (isset($values['poll_time']) && is_numeric($values['poll_time']) && $values['poll_time'] < 1) {
            $errors['poll_time'] = Config::lang_f('must_be_numeric_bigger_than_null', 'poll_time');
        }
    }

    /** @return list<string> */
    public static function oauthHosts(): array
    {
        $file = Config::read_string('fetchmail_oauth_file');
        if (!self::validationEnabled() || !str_starts_with($file, '/')) {
            return [];
        }
        $settings = json_decode((string) @file_get_contents($file), true);
        $hosts = [];
        foreach (['imap.gmail.com', 'imap.googlemail.com', 'outlook.office365.com'] as $host) {
            $rule = ['src_server' => $host, 'protocol' => 'IMAP', 'usessl' => true, 'src_port' => 993];
            if (isset($settings[FetchmailOAuth::oauthProvider($rule)]) && FetchmailTransport::destinationAllowed($rule, Config::read_string('fetchmail_allowed_endpoints'))) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    public static function validationEnabled(): bool
    {
        return Config::bool('fetchmail_validation_enabled');
    }

    protected function prepareWrite(int|string|null $id, array $values): ?array
    {
        $enabled = self::validationEnabled();
        if (!$this->administratorPortal) {
            $existing = $id === null ? [] : (array) $this->scope()->where('id', $id)->first();
            $rule = array_replace($existing, $values);
            if ($existing !== [] && !isset($values['src_password'])
                && FetchmailTransport::connectionChanged($existing, array_intersect_key($values, array_flip(['src_server', 'src_port', 'protocol', 'usessl', 'src_user'])))) {
                if (!in_array(strtolower($rule['src_server']), self::oauthHosts(), true) || FetchmailOAuth::oauthProvider($rule) === null) {
                    return null;
                }
                $values['src_password'] = 'oauth:pending';
            }
            if (!FetchmailTransport::destinationAllowed($rule, Config::read_string('fetchmail_allowed_endpoints'))
                || !in_array(strtoupper($rule['protocol']), ['IMAP', 'POP3'], true)) {
                return null;
            }
        }
        if (!$enabled && $id === null) {
            return $values;
        }
        $record = $id === null ? null : $this->scope()->where('id', $id)->first();
        if (!$enabled && empty($record->validation_state)) {
            return $values;
        }
        if ($record !== null && str_starts_with((string) $record->src_password, 'oauth:')) {
            if (!$enabled) {
                return null;
            }
            if (FetchmailOAuth::oauthProvider(array_replace((array) $record, $values)) !== null) {
                unset($values['src_password']);
            } elseif (empty($values['src_password'])) {
                return null;
            } else {
                $this->discardToken((array) $record);
            }
        }
        if ($record === null || FetchmailTransport::connectionChanged((array) $record, $values)) {
            $values['validation_state'] = FetchmailTransport::pendingValidation();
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
        $result = $this->authorizeConnection($id);

        return is_array($result) ? 'pending' : $result;
    }

    public function authorizeConnection(string $id, ?array $flow = null, string $code = ''): array|string|null
    {
        if (!self::validationEnabled() || empty($this->find($id)['_can_edit'])) {
            return null;
        }
        $row = $this->scope()->where('id', $id)->first();
        if ($row === null) {
            return null;
        }
        $rule = (array) $row;
        $file = Config::read_string('fetchmail_oauth_file');
        $provider = FetchmailOAuth::oauthProvider($rule);
        $marked = str_starts_with($row->src_password, 'oauth:');
        if ($flow !== null && ($flow['version'] !== $row->validation_state || $flow['provider'] !== $provider)) {
            return 'pending';
        }
        if ($provider !== null && $file !== '' && ($marked || in_array(strtolower($row->src_server), self::oauthHosts(), true))) {
            if (!FetchmailTransport::destinationAllowed($rule, Config::read_string('fetchmail_allowed_endpoints'))) {
                return 'unsupported';
            }
            if (!FetchmailTransport::hasGetmail6(Config::read_string('getmail_binary') ?: '/usr/bin/getmail')) {
                return 'getmail_missing';
            }
            try {
                $client = FetchmailOAuth::oauthSettings($file, $provider);
                $key = FetchmailOAuth::passwordKey(Config::read_string('fetchmail_password_key_file'));
                FetchmailTransport::getmailConfig($rule, ['dovecot_deliver' => '/usr/lib/dovecot/deliver'], '/tmp/check');
                if (!function_exists('curl_init') || !in_array('imaps', curl_version()['protocols'], true)) {
                    return 'oauth_config';
                }
            } catch (\RuntimeException) {
                return 'oauth_config';
            }
            $oauth = new FetchmailOAuth($client['client_id'], $client['client_secret'], $client['callback'], $provider, $client['token']);
            if ($flow === null) {
                $state = bin2hex(random_bytes(32));
                $verifier = bin2hex(random_bytes(32));

                return [
                    'url' => $oauth->authorizationUrl($row->src_user, $state, $verifier),
                    'flow' => compact('state', 'verifier', 'provider', 'id') + ['version' => $row->validation_state, 'expires' => time() + 600],
                ];
            }
            if ($code === '') {
                return 'oauth_retry';
            }
            try {
                $tokens = $oauth->exchange($code, $flow['verifier'], $row->src_user);
                if (!FetchmailOAuth::checkMailbox($rule, $tokens['access_token'])) {
                    return 'oauth_retry';
                }
                $rule['src_password'] = 'oauth:'.bin2hex(random_bytes(24));
                FetchmailOAuth::storeRefresh($client, $rule, $key, $tokens['refresh_token']);
            } catch (\Throwable) {
                return 'oauth_retry';
            }
            $saved = $this->scope()->where('id', $id)->where('validation_state', $row->validation_state)->update([
                'src_password' => $rule['src_password'], 'validation_state' => 'ok:'.bin2hex(random_bytes(16)), 'active' => true,
            ]);
            if (!$saved) {
                @unlink(FetchmailOAuth::oauthPath($client, $rule));
                return 'pending';
            }
            if ($marked && $row->src_password !== 'oauth:pending') {
                @unlink(FetchmailOAuth::oauthPath($client, (array) $row));
            }

            return 'ok';
        }
        if ($marked || $flow !== null) {
            return 'oauth_config';
        }
        $status = FetchmailTransport::checkConnection(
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

    protected function beforeDelete(int|string $id): void
    {
        $this->discardToken((array) $this->scope()->where('id', $id)->first());
    }

    private function discardToken(array $rule): void
    {
        if (!preg_match('/^oauth:[a-f0-9]{48}$/D', $rule['src_password'] ?? '')) {
            return;
        }
        try {
            $client = FetchmailOAuth::oauthSettings(Config::read_string('fetchmail_oauth_file'), FetchmailOAuth::oauthProvider($rule) ?? '');
            $path = FetchmailOAuth::oauthPath($client, $rule);
            $this->database->connection()->afterCommit(static fn () => @unlink($path));
        } catch (\RuntimeException) {
            error_log('Fetchmail OAuth credential cleanup requires administrator attention');
        }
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
