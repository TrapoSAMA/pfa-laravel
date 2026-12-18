<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use Closure;
use PDO;
use RuntimeException;
use Throwable;

/** Administrative use only. The caller must be authorized to manage the local Postfix instance. */
final class VacationTransportMap
{
    public function __construct(private readonly ?Closure $runner = null, private readonly ?string $transportMaps = null) {}

    private function run(array $command): ?string
    {
        if ($this->runner !== null) {
            return ($this->runner)($command);
        }

        $binary = '/usr/sbin/'.$command[0];
        if (! is_executable($binary) || ! function_exists('proc_open')) {
            throw new RuntimeException("Cannot run $binary locally. Check Postfix and proc_open.");
        }
        $command[0] = $binary;
        $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException("Cannot start $binary");
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        if (($command[1] ?? '') === '-q' && $status === 1 && $output === '') {
            return null;
        }
        if ($status !== 0 || $output === false) {
            throw new RuntimeException("$binary failed (exit $status). Check permissions, map driver and Postfix logs.");
        }

        return trim($output);
    }

    /** @param Closure(): PDO $connect */
    public function check(string $domain, bool $fix, Closure $connect, string $table): string
    {
        if (! filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table)) {
            throw new RuntimeException('Invalid vacation domain or alias table');
        }
        $maps = $this->transportMaps ?? $this->run(['postconf', '-xh', 'transport_maps']);
        if (! preg_match('~^(?:proxy:)?((mysql|hash|lmdb|cdb|btree|texthash):(/[^\s,{}]+))$~D', $maps, $parts)) {
            throw new RuntimeException('Expected one local MySQL or indexed transport map. Check transport_maps manually.');
        }
        [, $map, $type, $path] = $parts;
        $lookup = fn () => $this->run(['postmap', '-q', $domain, $map]);
        $changes = [];
        if ($type === 'mysql') {
            $db = $connect();
            $select = $db->prepare("SELECT target_domain, active, modified FROM $table WHERE alias_domain = ?");
            $select->execute([$domain]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            $select->closeCursor();
            if ($row && $row['target_domain'] !== 'vacation') {
                throw new RuntimeException("$domain already has a different alias target. Resolve the conflict manually.");
            }
            if (! $row || ! $row['active']) {
                if (! $fix) {
                    throw new RuntimeException("$table mapping missing or inactive for $domain. Run --fix.");
                }
                // postmap opens a separate connection and must see the committed row.
                $stamp = $db->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
                $sql = $row
                    ? "UPDATE $table SET active=1, modified=? WHERE alias_domain=? AND target_domain='vacation' AND active=0"
                    : "INSERT INTO $table (alias_domain,target_domain,active,created,modified) VALUES (?,'vacation',1,CURRENT_TIMESTAMP,?)";
                $write = $db->prepare($sql);
                $write->execute($row ? [$stamp, $domain] : [$domain, $stamp]);
                if ($write->rowCount() !== 1) {
                    throw new RuntimeException('Alias changed concurrently. Run --check again.');
                }
                $changes[] = $table.($row ? ' reactivated' : ' created');
            }
        }

        try {
            $missingIndex = $type === 'hash' && is_file($path) && ! file_exists($path.'.db');
            $current = $missingIndex ? null : $lookup();
            if ($current !== 'vacation:') {
                if (! $fix) {
                    throw new RuntimeException("$map does not return vacation: for $domain. Run --fix.");
                }
                $changes[] = $this->repair($path, $type, $map, $domain, $table, $current, $lookup);
            }
        } catch (Throwable $error) {
            if ($changes === []) {
                throw $error;
            }
            $guard = "WHERE alias_domain=? AND target_domain='vacation' AND active=1 AND modified=?";
            try {
                $undo = $db->prepare($row ? "UPDATE $table SET active=0, modified=? $guard" : "DELETE FROM $table $guard");
                $undo->execute($row ? [$row['modified'], $domain, $stamp] : [$domain, $stamp]);
                $restored = $undo->rowCount() === 1;
            } catch (Throwable) {
                $restored = false;
            }
            $status = $restored ? "Reverted $table change" : "Could not revert $table change. Check $domain immediately";
            throw new RuntimeException($error->getMessage().'. '.$status, 0, $error);
        }

        return implode('. ', [...$changes, "$map $domain => vacation:"]);
    }

    private function repair(string $path, string $type, string $map, string $domain, string $table, ?string $current, Closure $lookup): string
    {
        if (! is_file($path) || is_link($path) || ! ($file = @fopen($path, 'r+'))) {
            throw new RuntimeException("Expected a writable regular map file at $path");
        }
        try {
            if (! flock($file, LOCK_EX) || ($original = stream_get_contents($file)) === false) {
                throw new RuntimeException("Cannot lock or read $path");
            }
            if ($type === 'mysql') {
                $updated = $this->correctQuery($original, $table);
                $action = 'previous query commented and new query enabled';
            } else {
                $entries = preg_match_all('/^'.preg_quote($domain, '/').'(?:[ \t]+(.*))?$/mi', $original, $matches);
                if ($current !== null || $entries > 1 || ($entries === 1 && trim($matches[1][0]) !== 'vacation:')) {
                    throw new RuntimeException("Conflicting or stale entry in $path. Check the map and its index.");
                }
                $updated = $original.($original !== '' && ! str_ends_with($original, "\n") ? "\n" : '')."$domain vacation:\n";
                $action = 'added vacation entry';
                if ($entries === 1) {
                    $updated = $original;
                    $action = 'rebuilt vacation index';
                }
            }
            $save = function (string $contents) use ($file, $map, $type): void {
                if (! rewind($file) || fwrite($file, $contents) !== strlen($contents) || ! ftruncate($file, strlen($contents)) || ! fflush($file)) {
                    throw new RuntimeException("Cannot write $map");
                }
                if (! in_array($type, ['mysql', 'texthash'], true)) {
                    $this->run(['postmap', $map]);
                }
            };
            try {
                $save($updated);
                if ($lookup() !== 'vacation:') {
                    throw new RuntimeException("Lookup failed for $domain");
                }
            } catch (Throwable $error) {
                try {
                    $save($original);
                } catch (Throwable $restore) {
                    throw new RuntimeException("Restore failed for $map. Check immediately.", 0, $restore);
                }
                throw new RuntimeException($error->getMessage().". Restored $path", 0, $error);
            }

            return "$path: $action";
        } finally {
            fclose($file);
        }
    }

    private function correctQuery(string $contents, string $table): string
    {
        $relay = "CONCAT('relay:[',target_domain,']')";
        $from = "FROM $table WHERE alias_domain='%s' AND active='1'";
        $query = "query = SELECT CASE WHEN target_domain='vacation' THEN 'vacation:' ELSE $relay END $from";
        $count = preg_match_all('/^query[ \t]*=[^\n]*(?:\n[ \t]+[^\n]*)*/mi', $contents, $matches, PREG_OFFSET_CAPTURE);
        if ($count !== 1) {
            throw new RuntimeException("Expected one query directive. Review manually: $query");
        }
        [$old, $offset] = $matches[0][0];
        $normalize = static fn (string $sql) => preg_replace("/'[^']*'(*SKIP)(*F)|\s+/", '', rtrim($sql, " \t\r\n;"));
        $expected = "query = SELECT $relay $from";
        if (! in_array($normalize($old), [$normalize($expected), $normalize(str_replace("active='1'", 'active=1', $expected))], true)) {
            throw new RuntimeException("Custom query left unchanged. Review other routes before using: $query");
        }
        $eol = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $replacement = '# '.str_replace("\n", "\n# ", $old).$eol.$query;

        return substr_replace($contents, $replacement, $offset, strlen($old));
    }
}
