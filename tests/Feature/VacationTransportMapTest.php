<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\VacationTransportMap;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VacationTransportMapTest extends TestCase
{
    private string $path;

    private PDO $db;

    private const DOMAIN = 'autoreply.edos.cl';

    private const RELAY = "query = SELECT CONCAT('relay:[',target_domain,']') FROM p_alias_domain WHERE alias_domain='%s' AND active='1'";

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'vacation-map-');
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE p_alias_domain(alias_domain TEXT PRIMARY KEY, target_domain TEXT, active INTEGER, created TEXT, modified TEXT)');
        $this->db->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        file_put_contents($this->path, "hosts = localhost\n".self::RELAY."\n");
    }

    protected function tearDown(): void
    {
        unlink($this->path);
        if (is_file($this->path.'.db')) {
            unlink($this->path.'.db');
        }
    }

    private function sql(bool $fix, bool $fail = false): string
    {
        $map = new VacationTransportMap(function ($command) use ($fail) {
            if ($command[0] === 'postconf') {
                return 'proxy:mysql:'.$this->path;
            }
            self::assertSame(['postmap', '-q', self::DOMAIN, 'mysql:'.$this->path], $command);
            preg_match('/^query = (.*)$/m', file_get_contents($this->path), $match);
            $result = $this->db->query(str_replace('%s', self::DOMAIN, $match[1]))->fetchColumn();

            return $fail ? null : ($result ?: null);
        });

        return $map->check(self::DOMAIN, $fix, fn () => $this->db, 'p_alias_domain');
    }

    public function test_sql_check_repair_and_second_run(): void
    {
        $before = file_get_contents($this->path);
        try {
            $this->sql(false);
            self::fail('Missing mapping accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('missing', $error->getMessage());
        }
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM p_alias_domain')->fetchColumn());
        self::assertSame($before, file_get_contents($this->path));
        self::assertStringContainsString('created', $this->sql(true));
        $after = file_get_contents($this->path);
        self::assertStringStartsWith("hosts = localhost\n# ".self::RELAY."\nquery = SELECT CASE", $after);
        self::assertStringContainsString('vacation:', $this->sql(false));
        $this->db->exec('UPDATE p_alias_domain SET active=0');
        self::assertStringContainsString('reactivated', $this->sql(true));
        self::assertSame($after, file_get_contents($this->path));
    }

    public function test_failed_lookup_restores_query(): void
    {
        $before = file_get_contents($this->path);
        try {
            $this->sql(true, true);
            self::fail('Unexpected success');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Restored', $error->getMessage());
            self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM p_alias_domain')->fetchColumn());
        }
        self::assertSame($before, file_get_contents($this->path));
    }

    public function test_custom_query_is_preserved_and_reactivation_reversed(): void
    {
        $this->db->exec("INSERT INTO p_alias_domain VALUES ('autoreply.edos.cl','vacation',0,NULL,NULL)");
        $custom = "query = SELECT 'other:'";
        file_put_contents($this->path, $custom);
        try {
            $this->sql(true);
            self::fail('Unexpected success');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Custom query', $error->getMessage());
        }
        self::assertSame($custom, file_get_contents($this->path));
        self::assertSame(0, $this->db->query('SELECT active FROM p_alias_domain')->fetchColumn());
    }

    public function test_conflicting_target_is_preserved(): void
    {
        $this->db->exec("INSERT INTO p_alias_domain VALUES ('autoreply.edos.cl','example.org',1,NULL,NULL)");
        $this->expectExceptionMessage('different alias target');
        $this->sql(true);
    }

    public function test_static_map_using_local_postmap(): void
    {
        if (! is_executable('/usr/sbin/postmap')) {
            self::markTestSkipped('Local Postfix required');
        }
        file_put_contents($this->path, 'example.org relay:[other]');
        $map = new VacationTransportMap(transportMaps: 'hash:'.$this->path);
        foreach ([true, false, true] as $fix) {
            self::assertStringContainsString('vacation:', $map->check(self::DOMAIN, $fix, fn () => self::fail(), 'alias_domain'));
        }
        self::assertSame("example.org relay:[other]\nautoreply.edos.cl vacation:\n", file_get_contents($this->path));
    }
}
