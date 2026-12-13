<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Pfa\Login;
use Config;

final class PasswordRecoveryDelivery
{
    public function send(string $portal, string $username, ?string $configuredUrl): void
    {
        $table = table_by_key($portal);
        $account = db_query_one("SELECT email_other, phone FROM $table WHERE username = :username AND active = :active", [
            'username' => $username,
            'active' => true,
        ]);
        if ($account === null) {
            return;
        }
        $email = trim((string) ($account['email_other'] ?? ''));
        $phone = trim((string) ($account['phone'] ?? ''));
        $sms = Config::read('sms_send_function');
        $root = $email === '' ? null : $this->canonicalRoot($configuredUrl);
        if ($email !== '' ? $root === null : ($phone === '' || ! is_callable($sms))) {
            return;
        }

        $code = (new Login($portal))->generatePasswordRecoveryCode($username);
        if ($code === false) {
            return;
        }

        if ($email !== '') {
            $path = $portal === 'mailbox' ? '/users/password-change.php' : '/password-change.php';
            $url = $root.$path.'?'.http_build_query(['username' => $username, 'code' => $code], '', '&', PHP_QUERY_RFC3986);
            smtp_mail(to: $email, from: smtp_get_admin_email(false), subject_or_data: Config::lang('pPassword_welcome'), body: Config::lang_f('pPassword_recovery_email_body', $url));
        } else {
            $sms($phone, Config::lang_f('pPassword_recovery_sms_body', $code));
        }
    }

    private function canonicalRoot(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || empty($parts['scheme'])
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            return null;
        }

        return rtrim($url, '/');
    }
}
