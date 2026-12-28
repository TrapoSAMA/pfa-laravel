<?php

declare(strict_types=1);

namespace App\Support;

use Config;
use RuntimeException;

final class PostfixAdmin
{
    public function activeMailbox(string $username): ?array
    {
        $table = table_by_key('mailbox');

        return db_query_one("SELECT username FROM $table WHERE username = :username AND active = :active",
            ['username' => $username, 'active' => true]);
    }

    public const HANDLERS = [
        'admin' => Pfa\Admin::class,
        'alias' => Pfa\Alias::class,
        'dkim' => Pfa\Dkim::class,
        'dkimsigning' => Pfa\Dkimsigning::class,
        'domain' => Pfa\Domain::class,
        'fetchmail' => Pfa\Fetchmail::class,
        'mailbox' => Pfa\Mailbox::class,
        'totpexception' => Pfa\TotpException::class,
    ];

    public static function supportsWebTable(string $table): bool
    {
        return in_array($table, ['adminpassword', 'aliasdomain', 'mailboxname'], true) || isset(self::HANDLERS[$table]);
    }

    public function boot(): void
    {
        global $CONF, $min_db_version;

        // The unchanged procedural helpers use these original class names.
        foreach ([
            Config::class => Pfa\Config::class,
            'Exec' => Pfa\Exec::class,
            'Languages' => Pfa\Languages::class,
        ] as $legacy => $local) {
            if (! class_exists($legacy, false)) {
                class_alias($local, $legacy);
            }
        }

        require_once base_path('pfa-config/config.inc.php');
        require_once __DIR__.'/Pfa/functions.inc.php';

        if (! is_array($CONF) || ($CONF['configured'] ?? false) !== true) {
            throw new RuntimeException('The Postfix Admin backend is unconfigured.');
        }

        $version = $CONF['version'] ?? null;
        $CONF['version'] = is_string($version) && trim($version) !== ''
            ? trim($version)
            : config('postfixadmin.package_version');
        config(['postfixadmin.version' => $CONF['version']]);

        Config::getInstance()->setAll($CONF);
    }

    public function hasSupportedSchema(): bool
    {
        global $min_db_version;

        return ($this->schemaRevision() ?? 0) >= $min_db_version;
    }

    public function schemaRevision(): ?int
    {
        $this->boot();

        return $this->loadedSchemaRevision();
    }

    /** Read the revision after boot without resetting request-specific labels. */
    public function loadedSchemaRevision(): ?int
    {
        $table = table_by_key('config');
        $row = db_query_one("SELECT value FROM $table WHERE name = :name", ['name' => 'version']);

        return isset($row['value']) ? (int) $row['value'] : null;
    }

    public function asActor(string $username, array $roles, \Closure $operation): mixed
    {
        $previous = $_SESSION ?? null;
        $_SESSION['sessid'] = [
            'username' => $username,
            'roles' => $roles,
            'mfa_complete' => true,
        ];

        try {
            return $operation();
        } finally {
            if ($previous === null) {
                unset($_SESSION);
            } else {
                $_SESSION = $previous;
            }
        }
    }

    public function activeAdmin(string $username): ?array
    {
        $table = table_by_key('admin');

        return db_query_one(
            "SELECT username, superadmin FROM $table WHERE username = :username AND active = :active",
            ['username' => $username, 'active' => true],
        );
    }

    public function labels(string $language): array
    {
        global $CONF;

        $this->boot();

        if (! isset(Pfa\Languages::$SUPPORTED_LANGUAGES[$language])) {
            $language = 'en';
        }

        $PALANG = [];
        $catalogs = lang_path();
        require $catalogs.'/en.lang';

        if ($language !== 'en') {
            require $catalogs.'/'.$language.'.lang';
        }

        $hook = Config::read('language_hook');
        if (is_string($hook) && function_exists($hook)) {
            $PALANG = $hook($PALANG, $language);
        }

        Config::write('__LANG', $PALANG);

        return $PALANG;
    }
}
