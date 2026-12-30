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

        return PostfixCommand::run($command);
    }

    /** @param Closure(): PDO $connect */
    public function check(string $domain, bool $fix, Closure $connect, string $table, string $aliases = 'alias_base', string $targets = 'alias_destination'): string
    {
        if (! filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table)) {
            throw new RuntimeException('Invalid vacation domain or alias table');
        }
        $maps = $this->transportMaps ?? $this->run(['postconf', '-xh', 'transport_maps']);
        $sqlMaps = [];
        $files = [];
        foreach (preg_split('/[\s,]+/', $maps, -1, PREG_SPLIT_NO_EMPTY) as $item) {
            if (! preg_match('~^(?:proxy:)?((mysql|hash|lmdb|cdb|btree|texthash):(/[^\s,{}]+))$~D', $item, $parts)) {
                throw new RuntimeException('Unsupported transport_maps entry. Review Postfix routing manually.');
            }
            [, $key, $driver, $source] = $parts;
            if ($driver === 'mysql') {
                $sqlMaps[$key] = $source;
            } else {
                $files[$key] = [$driver, $source];
            }
        }
        if (count($sqlMaps) !== 1) {
            throw new RuntimeException('Configure one mysql: or proxy:mysql: transport map for alias_domain in transport_maps. Static routes cannot replace MySQL.');
        }
        $map = array_key_first($sqlMaps);
        $path = $sqlMaps[$map];
        $lookup = fn () => $this->run(['postmap', '-q', $domain, $map]);
        // An installation may have already removed the old map from main.cf.
        $default = rtrim($this->run(['postconf', '-xh', 'config_directory']), '/').'/transport';
        $unlisted = null;
        if (! in_array($default, array_column($files, 1), true) && is_file($default) && ! is_link($default)) {
            $contents = @file_get_contents($default);
            if ($contents === false) {
                throw new RuntimeException("Cannot inspect $default");
            }
            if (preg_match('/^'.preg_quote($domain, '/').'[ \t]+vacation:[ \t]*\r?$/mi', $contents)) {
                $indexes = array_filter(['hash' => '.db', 'lmdb' => '.lmdb', 'cdb' => '.cdb'], fn ($suffix) => is_file($default.$suffix));
                if (count($indexes) > 1) {
                    throw new RuntimeException("Multiple indexes for $default. Review manually.");
                }
                $driver = array_key_first($indexes) ?? 'texthash';
                $unlisted = $driver.':'.$default;
                $files[$unlisted] = [$driver, $default];
            }
        }
        $legacy = null;
        foreach ($files as $key => [$driver, $source]) {
            $route = $this->run(['postmap', '-q', $domain, $key]);
            if ($route === null && $key === $unlisted) {
                throw new RuntimeException("Stale index for $source. Rebuild it before migrating.");
            }
            if ($route === null) {
                continue;
            }
            if ($route !== 'vacation:' || $legacy !== null || $source === $path) {
                throw new RuntimeException("Conflicting transport for $domain in $key. Review manually.");
            }
            $legacy = [$key, $driver, $source];
        }

        $changes = [];
        $db = $connect();
        $stale = $db->prepare("SELECT alias_domain FROM $table WHERE target_domain='vacation' AND alias_domain<>?");
        $stale->execute([$domain]);
        $previous = $stale->fetchAll(PDO::FETCH_COLUMN);
        if ($previous && ! $fix) {
            throw new RuntimeException('Vacation domain changed: '.implode(', ', $previous)." -> $domain. Run --fix.");
        }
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

        $changedRow = $changes !== [];
        try {
            $finish = function () use ($legacy, $domain, $fix, $lookup, &$changes): void {
                if ($legacy === null) {
                    return;
                }
                [$key, $driver, $source] = $legacy;
                if (! $fix) {
                    throw new RuntimeException("MySQL verified but $key still contains $domain. Run --fix to migrate.");
                }
                $this->edit($source, $driver, $key, function (string $original) use ($domain, $source): string {
                    $pattern = '/^'.preg_quote($domain, '/').'(?:[ \t]+(.*))?$/mi';
                    if (preg_match_all($pattern, $original, $matches) !== 1 || trim($matches[1][0]) !== 'vacation:') {
                        throw new RuntimeException("Expected one matching vacation: entry in $source. Check its index.");
                    }

                    return preg_replace('/^'.preg_quote($domain, '/').'[ \t]+vacation:[ \t]*\r?(?:\n|$)/mi', '', $original);
                }, function () use ($domain, $key, $lookup): void {
                    if ($this->run(['postmap', '-q', $domain, $key]) !== null || $lookup() !== 'vacation:') {
                        throw new RuntimeException("Migration verification failed for $domain");
                    }
                });
                $changes[] = "$source: removed legacy entry for $domain";
            };
            if ($lookup() === 'vacation:') {
                $finish();
            } else {
                if (! $fix) {
                    throw new RuntimeException("$map does not return vacation: for $domain. Run --fix.");
                }
                $this->edit($path, 'mysql', $map, fn (string $text) => $this->correctQuery($text, $table),
                    function () use ($lookup, $domain, $finish): void {
                        if ($lookup() !== 'vacation:') {
                            throw new RuntimeException("MySQL lookup failed for $domain");
                        }
                        $finish();
                    });
                $changes[] = "$path: previous query commented and new query enabled";
            }
            if ($previous) {
                $count = $this->moveRecipients($db, $table, $aliases, $targets, $previous, $domain);
                $changes[] = 'Replaced '.implode(', ', $previous)." with $domain ($count mailbox aliases updated)";
            }
        } catch (Throwable $error) {
            if (! $changedRow) {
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

    /** Only replace the mailbox's own encoded recipient. Preserve ordinary forwarding destinations. */
    private function moveRecipients(PDO $db, string $table, string $aliases, string $targets, array $previous, string $domain): int
    {
        if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $aliases) || ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $targets)) {
            throw new RuntimeException('Invalid alias table name');
        }
        $count = 0;
        $db->beginTransaction();
        try {
            $read = $db->prepare("SELECT a.address, d.destination FROM $aliases a JOIN $targets d ON d.address=a.address WHERE d.destination LIKE ?".($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
            $save = $db->prepare("UPDATE $aliases SET modified=CURRENT_TIMESTAMP WHERE address=?");
            $delete = $db->prepare("DELETE FROM $targets WHERE address=? AND destination=?");
            $exists = $db->prepare("SELECT 1 FROM $targets WHERE address=? AND LOWER(destination)=LOWER(?)");
            $insert = $db->prepare("INSERT INTO $targets (address, destination) VALUES (?, ?)");
            $remove = $db->prepare("DELETE FROM $table WHERE alias_domain=? AND target_domain='vacation'");
            foreach ($previous as $old) {
                if (! filter_var($old, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                    throw new RuntimeException('Invalid previous Vacation domain');
                }
                $read->execute(['%#%@'.$old.'%']);
                foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $oldTarget = Vacation::aliasTarget($row['address'], $old);
                    $newTarget = Vacation::aliasTarget($row['address'], $domain);
                    if (strcasecmp($row['destination'], $oldTarget) !== 0) {
                        continue;
                    }
                    $delete->execute([$row['address'], $row['destination']]);
                    if ($delete->rowCount() !== 1) {
                        throw new RuntimeException('Mailbox alias changed during migration');
                    }
                    $exists->execute([$row['address'], $newTarget]);
                    if (! $exists->fetchColumn()) {
                        $insert->execute([$row['address'], $newTarget]);
                    }
                    $save->execute([$row['address']]);
                    $count++;
                }
                $remove->execute([$old]);
                if ($remove->rowCount() !== 1) {
                    throw new RuntimeException('Vacation route changed during migration');
                }
            }
            $db->commit();
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }

        return $count;
    }

    private function edit(string $path, string $type, string $map, Closure $transform, Closure $verify): void
    {
        if (! is_file($path) || is_link($path) || ! ($file = @fopen($path, 'r+'))) {
            throw new RuntimeException("Expected a writable regular map file at $path");
        }
        try {
            if (! flock($file, LOCK_EX) || ($original = stream_get_contents($file)) === false) {
                throw new RuntimeException("Cannot lock or read $path");
            }
            $updated = $transform($original);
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
                $verify();
            } catch (Throwable $error) {
                try {
                    $save($original);
                } catch (Throwable $restore) {
                    throw new RuntimeException("Restore failed for $map. Check immediately.", 0, $restore);
                }
                throw new RuntimeException($error->getMessage().". Restored $path", 0, $error);
            }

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
