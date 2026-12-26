<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Support\PostfixAdmin;

trait UsesDomainAliasDatabase
{
    private string $database;

    private function prepareDomainAliasDatabase(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'pfa-domain-alias-');
        self::assertIsString($database);
        $this->database = $database;
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'postfixadmin.configured' => true]);

        global $CONF;
        require_once base_path('pfa-config/config.inc.php');
        $CONF = array_replace($CONF, [
            'configured' => true,
            'database_type' => 'sqlite',
            'database_name' => $database,
            'database_prefix' => 'test_',
            'database_tables' => ['alias_domain' => 'domain_redirect'],
            'alias_domain' => true,
            'logging' => true,
            'language_hook' => '',
            'modern_ui' => false,
        ]);

        $backend = app(PostfixAdmin::class);
        $backend->labels('en');
        ob_start();
        try {
            $upgraded = require base_path('scripts/pfa-schema.php');
        } finally {
            $schemaOutput = ob_get_clean();
        }
        self::assertTrue($upgraded, (string) $schemaOutput);

        foreach (['ALL', 'source.test', 'target.test', 'other.test', 'spare.test', 'outside.test'] as $domain) {
            db_insert('domain', ['domain' => $domain, 'description' => '', 'transport' => 'virtual'], throw_exceptions: true);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            unlink($this->database);
        }

        parent::tearDown();
    }
}
