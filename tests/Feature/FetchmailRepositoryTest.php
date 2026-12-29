<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\FetchmailRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class FetchmailRepositoryTest extends TestCase
{
    public function test_polling_interval_includes_exact_boundary(): void
    {
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is required');
        }
        $path = tempnam(sys_get_temp_dir(), 'fetchmail-test-');
        self::assertNotFalse($path);
        try {
            $database = new PDO('sqlite:'.$path);
            // SQLite keeps 'now' constant within a statement, including the view.
            $database->exec("CREATE VIEW fetchmail (id, mailbox, src_server, src_user, src_password,
                src_folder, fetchall, keep, protocol, mda, extra_options, usessl, sslcertck, sslcertpath,
                sslfingerprint, src_port, returned_text, active, date, poll_time, validation_state) AS
                WITH ages(seconds) AS (VALUES (899), (900), (901))
                SELECT CAST(seconds AS INTEGER), '', '', '', '', '', 0, 0, '', '', '', 0, 0, '', '', 993, '', 1,
                    datetime('now', '-' || seconds || ' seconds'), 15, 'ok:fixture' FROM ages");
            $rules = new FetchmailRepository([
                'db_type' => 'SQLite', 'db_name' => $path, 'db_table' => 'fetchmail',
                'db_username' => '', 'db_password' => '', 'require_validation' => 'YES',
            ]);
            self::assertSame([], $rules->due(id: 899));
            self::assertCount(1, $rules->due(id: 900));
            self::assertCount(1, $rules->due(id: 901));
            self::assertEqualsCanonicalizing([900, 901], array_column($rules->due(), 'id'));
        } finally {
            unset($rules, $database);
            unlink($path);
        }
    }
}
