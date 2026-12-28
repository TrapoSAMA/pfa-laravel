<?php
// Copyright (C) 2026 Rodrigo Cortés Cano. SPDX-License-Identifier: GPL-2.0-only
declare(strict_types=1);

namespace StrictMx;

if (PHP_SAPI !== 'cli') {
    exit;
}

final class Resolver
{
    private array $cache = [];

    public function __construct(private array $servers, private float $timeout = 2, private float $lifetime = 4,
        private int $capacity = 1000, private int $negative = 300)
    {
    }

    private static function read(string $packet, int &$offset, int $size): string
    {
        if ($offset + $size > strlen($packet)) {
            throw new \RuntimeException('Incomplete DNS packet');
        }
        $offset += $size;
        return substr($packet, $offset - $size, $size);
    }

    private static function name(string $packet, int &$offset): string
    {
        $labels = [];
        $pos = $offset;
        $end = null;
        for ($i = 0; $i < 160; ++$i) {
            $start = $pos;
            $size = ord(self::read($packet, $pos, 1));
            if (!$size) {
                $offset = $end ?? $pos;
                $name = strtolower(implode('.', $labels));
                if (strlen($name) <= 253) {
                    return $name;
                }
                break;
            }
            if ($size >= 192) {
                $pos = (($size & 63) << 8) + ord(self::read($packet, $pos, 1));
                $end ??= $start + 2;
                if ($pos < 12 || $pos >= $start) {
                    break;
                }
                continue;
            }
            if ($size > 63 || str_contains($label = self::read($packet, $pos, $size), '.')) {
                break;
            }
            $labels[] = $label;
        }
        throw new \RuntimeException('Invalid DNS name');
    }

    public static function parse(string $data, int $id, string $domain, int $type): array
    {
        $p = 0;
        $h = unpack('nid/nflags/nqd/nan/nns/nar', self::read($data, $p, 12));
        $rcode = $h['flags'] & 15;
        if ($h['id'] !== $id || ($h['flags'] & 0xf800) !== 0x8000 || $h['qd'] !== 1
            || self::name($data, $p) !== $domain || self::read($data, $p, 4) !== pack('nn', $type, 1)) {
            throw new \RuntimeException('Unexpected DNS response');
        }
        if ($h['flags'] & 512) {
            return ['truncated', 0];
        }
        if (!in_array($rcode, [0, 3], true)) {
            throw new \RuntimeException("DNS RCODE $rcode");
        }
        $records = $aliases = [];
        $ttl = 86400;
        $negative = null;
        for ($i = 0; $i < $h['an'] + $h['ns'] + $h['ar']; ++$i) {
            $owner = self::name($data, $p);
            $r = unpack('ntype/nclass/Nttl/nlen', self::read($data, $p, 10));
            $end = $p + $r['len'];
            if ($r['class'] === 1 && $i < $h['an'] && in_array($r['type'], [$type, 5], true)) {
                $ttl = min($ttl, $r['ttl']);
                if ($r['type'] === 15) {
                    self::read($data, $p, 2);
                }
                $target = self::name($data, $p);
                if ($r['type'] === 5) {
                    $aliases[$owner] = $target;
                } else {
                    $records[$owner][] = $target;
                }
            } elseif ($i >= $h['an'] && $i < $h['an'] + $h['ns'] && $r['type'] === 6 && $r['class'] === 1) {
                self::name($data, $p);
                self::name($data, $p);
                $minimum = unpack('x16/Nminimum', self::read($data, $p, 20))['minimum'];
                $negative = min($minimum, $r['ttl']);
            } else {
                self::read($data, $p, $r['len']);
            }
            if ($p !== $end) {
                throw new \RuntimeException('Invalid DNS record length');
            }
        }
        for ($j = 0; isset($aliases[$domain]); ++$j) {
            if ($j >= 16 || isset($records[$domain])) {
                throw new \RuntimeException('Invalid alias chain');
            }
            $domain = $aliases[$domain];
        }
        if (isset($records[$domain]) && !$rcode) {
            return [in_array('', $records[$domain], true) ? 'null-mx' : 'ok', $ttl];
        }
        if ($rcode === 3 && $records) {
            throw new \RuntimeException('Conflicting DNS answer');
        }
        if ($rcode === 3 || $negative !== null) {
            return [$rcode ? 'nxdomain' : 'no-mx', min($ttl, $negative ?? 0)];
        }
        if ($j) {
            return ['alias', $ttl, $domain];
        }
        if (!$h['an'] && !$h['ns'] && ($h['flags'] & 0x0080)) {
            return ['no-mx', 0];
        }
        throw new \RuntimeException('Inconclusive DNS answer');
    }

    private static function budget($socket, float $until): void
    {
        $left = (int)(($until - microtime(true)) * 1000000);
        if ($left <= 0) {
            throw new \RuntimeException('DNS timeout');
        }
        stream_set_timeout($socket, intdiv($left, 1000000), $left % 1000000);
    }

    private static function receive($socket, int $size, float $until): string
    {
        $data = '';
        while (strlen($data) < $size) {
            self::budget($socket, $until);
            $part = @fread($socket, $size - strlen($data));
            if ($part === false || $part === '') {
                throw new \RuntimeException('DNS timeout or short read');
            }
            $data .= $part;
        }
        return $data;
    }

    private function query(string $server, string $domain, int $type, float $deadline): array
    {
        $id = random_int(0, 65535);
        $packet = pack('n6', $id, 256, 1, 0, 0, 0);
        if ($domain !== '') {
            foreach (explode('.', $domain) as $label) {
                $packet .= chr(strlen($label)) . $label;
            }
        }
        $packet .= pack('Cnn', 0, $type, 1);
        foreach (['udp', 'tcp'] as $proto) {
            $now = microtime(true);
            $until = min($deadline, $now + $this->timeout);
            if ($now >= $until || !($s = @stream_socket_client("$proto://$server", $errno, $error, $until - $now))) {
                throw new \RuntimeException('DNS connection failed');
            }
            try {
                $wire = $proto === 'tcp' ? pack('n', strlen($packet)) . $packet : $packet;
                self::budget($s, $until);
                if (@fwrite($s, $wire) !== strlen($wire)) {
                    throw new \RuntimeException('DNS write failed');
                }
                self::budget($s, $until);
                $data = $proto === 'udp' ? @fread($s, 65535)
                    : self::receive($s, unpack('n', self::receive($s, 2, $until))[1], $until);
                if ($data === false || $data === '') {
                    throw new \RuntimeException('DNS timeout or empty response');
                }
                $result = self::parse($data, $id, $domain, $type);
                if ($result[0] !== 'truncated') {
                    return $result;
                }
            } finally {
                fclose($s);
            }
        }
        throw new \RuntimeException('Truncated TCP reply');
    }

    public function lookup(string $name, int $type = 15): string
    {
        $key = "$type/$name";
        $now = microtime(true);
        if (($this->cache[$key][1] ?? 0) > $now) {
            $entry = $this->cache[$key];
            unset($this->cache[$key]);
            $this->cache[$key] = $entry;
            return $entry[0];
        }
        unset($this->cache[$key]);
        foreach ($this->servers as $server) {
            try {
                $domain = $name;
                $ttl = 86400;
                for ($depth = 0; $depth < 8; ++$depth) {
                    $answer = $this->query($server, $domain, $type, $now + $this->lifetime);
                    $ttl = min($ttl, $answer[1]);
                    if ($answer[0] === 'alias') {
                        $domain = $answer[2];
                        continue;
                    }
                    if ($answer[0] !== 'ok') {
                        $ttl = min($ttl, $this->negative);
                    }
                    if ($this->capacity && $ttl > 0) {
                        if (count($this->cache) >= $this->capacity) {
                            array_shift($this->cache);
                        }
                        $this->cache[$key] = [$answer[0], $now + $ttl];
                    }
                    return $answer[0];
                }
            } catch (\RuntimeException $error) {
                continue;
            }
        }
        throw $error ?? new \RuntimeException('No usable DNS resolver');
    }
}

final class Policy
{
    public function __construct(private \Closure $lookup, private string $language = 'en')
    {
    }

    public function decide(array $request): array
    {
        $recipient = $request['recipient'] ?? '';
        if (strtoupper(($request['protocol_state'] ?? '') ?: 'RCPT') !== 'RCPT'
            || ($at = strrpos($recipient, '@')) === false || trim(substr($recipient, $at + 1)) === '') {
            return ['DUNNO', 'skipped'];
        }
        $domain = strtolower(rtrim(trim(substr($recipient, $at + 1)), '.'));
        try {
            if (preg_match('/[^\x00-\x7f]/', $domain)) {
                $domain = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII) ?: '';
            }
            $valid = strlen($domain) <= 253 && str_contains($domain, '.')
                && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
            $reason = $valid ? ($this->lookup)($domain) : 'invalid';
            if (!in_array($reason, ['invalid', 'no-mx', 'nxdomain', 'null-mx'], true)) {
                return ['DUNNO', $reason];
            }
            $safe = $valid ? $domain : '[invalid]';
            $message = $this->language === 'es'
                ? "El correo no se pudo entregar porque el dominio destinatario '$safe' no tiene registros MX validos para recibir correo. Verifica la direccion del destinatario."
                : "The message could not be delivered because the recipient domain '$safe' has no valid MX records for receiving mail. Verify the recipient address.";
            return ["550 5.1.2 $message", $reason];
        } catch (\Throwable $e) {
            syslog(LOG_WARNING, 'strict-mx: ' . $e->getMessage());
            return ['DUNNO', 'temporary'];
        }
    }

    public function serve($input, $output): void
    {
        $request = [];
        while (true) {
            $line = fgets($input);
            if ($line === false || trim($line) === '') {
                if ($request) {
                    fwrite($output, 'action=' . $this->decide($request)[0] . "\n\n");
                    fflush($output);
                    $request = [];
                }
                if ($line === false) {
                    return;
                }
            } elseif (str_contains($line, '=')) {
                [$key, $value] = explode('=', rtrim($line, "\r\n"), 2);
                $request[$key] = $value;
            }
        }
    }
}

function serviceEntry(): string
{
    if (!preg_match('~^/[\w./-]+$~D', __FILE__)) {
        throw new \RuntimeException('Install under an absolute path without whitespace or shell characters');
    }
    return "strict-mx unix  -       n       n       -       10      spawn\n"
        . "        user=nobody argv=/usr/bin/php " . __FILE__;
}

function ensureService(string $file, bool $fix): bool
{
    $entry = serviceEntry();
    if (!is_file($file) || ($fix && is_link($file))) {
        throw new \RuntimeException("Expected a regular file at $file");
    }
    $stream = fopen($file, $fix ? 'r+b' : 'rb');
    if (!$stream) {
        throw new \RuntimeException("Cannot open $file");
    }
    try {
        if (!flock($stream, ($fix ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
            throw new \RuntimeException('master.cf is busy');
        }
        $text = stream_get_contents($stream);
        if ($text === false || trim($text) === '') {
            throw new \RuntimeException('Cannot read master.cf or file empty');
        }
        $logical = preg_replace('/^\h*#[^\n]*\n/m', '', $text);
        $logical = preg_replace('/\R\h+/', ' ', $logical);
        $count = preg_match_all('/^strict-mx\h+unix(?:\h+.*)?$/m', $logical, $matches);
        if ($count === false || $count > 1) {
            throw new \RuntimeException('Cannot identify a unique strict-mx/unix service');
        }
        if ($count === 1) {
            $normalize = static fn(string $s): string => preg_replace('/\s+/', ' ', trim($s));
            if ($normalize($matches[0][0]) !== $normalize($entry)) {
                throw new \RuntimeException('Existing strict-mx/unix differs. Preserved for manual review.');
            }
            return true;
        }
        if (!$fix) {
            return false;
        }
        $newline = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $suffix = (str_ends_with($text, "\n") ? '' : $newline)
            . str_replace("\n", $newline, $entry) . $newline;
        if (fseek($stream, 0, SEEK_END) !== 0 || ftell($stream) !== strlen($text)) {
            throw new \RuntimeException('master.cf changed during inspection');
        }
        if (fwrite($stream, $suffix) !== strlen($suffix) || !fflush($stream)
            || !rewind($stream) || stream_get_contents($stream) !== $text . $suffix) {
            ftruncate($stream, strlen($text));
            throw new \RuntimeException('Cannot verify master.cf write');
        }
        return true;
    } finally {
        fclose($stream);
    }
}

function guidance(string $main): string
{
    $indent = '        ';
    if (preg_match('/^smtpd_recipient_restrictions\h*=.*\R((?:\h+.*(?:\R|$))*)/m', $main, $block)
        && preg_match('/^(\h+)[^#\s]/m', $block[1], $match)) {
        $indent = $match[1];
    }
    return "main.cf (manual only): smtpd_recipient_restrictions after relay protection "
        . "and before any permit that would skip the intended check.\n"
        . $indent . "check_policy_service unix:private/strict-mx\n";
}

function main(array $args): int
{
    $mode = 'serve';
    $language = 'en';
    $verbose = false;
    for ($i = 1; $i < count($args); ++$i) {
        [$key, $value] = array_pad(explode('=', $args[$i], 2), 2, null);
        if ($key === '--language') {
            $language = $value ?? $args[++$i] ?? '';
            if (!in_array($language, ['en', 'es'], true)) {
                throw new \RuntimeException('Expected en or es');
            }
            continue;
        }
        if ($key === '--verbose') {
            $verbose = true;
            continue;
        }
        if ($mode !== 'serve' || !in_array($key, ['--check', '--fix', '--test', '--help', '--version'], true)
            || ($value !== null && $key !== '--test')) {
            throw new \RuntimeException('Invalid arguments. See --help');
        }
        $mode = $key;
        if ($mode === '--test') {
            $address = $value ?? $args[++$i] ?? '';
            if (trim($address) === '') {
                throw new \RuntimeException('Expected a domain or recipient');
            }
        }
    }
    if ($mode === '--help' || $mode === '--version') {
        echo "Strict MX Policy 2.0.0-dev\n";
        if ($mode === '--help') {
            echo "[--check | --fix | --test DOMAIN] [--verbose] [--language en|es]\n";
        }
        return 0;
    }
    preg_match_all('/^\h*nameserver\h+(\S+)/m', (string)@file_get_contents('/etc/resolv.conf'), $matches);
    $servers = [];
    foreach ($matches[1] as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $servers[] = str_contains($ip, ':') ? "[$ip]:53" : "$ip:53";
        }
    }
    $resolver = new Resolver($servers);
    $policy = new Policy($resolver->lookup(...), $language);
    if ($mode === '--test') {
        [$action, $reason] = $policy->decide(['recipient' => str_contains($address, '@') ? $address : "test@$address"]);
        if ($verbose) {
            echo "Result: $reason\n";
        }
        echo "action=$action\n";
        return $reason === 'temporary' ? 2 : (str_starts_with($action, '550') ? 1 : 0);
    }
    if ($mode === 'serve') {
        $policy->serve(STDIN, STDOUT);
        return 0;
    }
    $fix = $mode === '--fix';
    echo 'PHP CLI ' . PHP_VERSION . (function_exists('idn_to_ascii') ? " (IDN enabled)\n" : " (optional intl missing, IDN skipped)\n");
    if ($fix && (!function_exists('posix_geteuid') || posix_geteuid() !== 0)) {
        throw new \RuntimeException('Run --fix as root');
    }
    if (!is_executable('/usr/bin/php') || !function_exists('stream_socket_client')
        || array_diff(['udp', 'tcp'], stream_get_transports())) {
        throw new \RuntimeException('Need /usr/bin/php with UDP and TCP streams');
    }
    if (!in_array($resolver->lookup('example.com'), ['ok', 'null-mx'], true)) {
        throw new \RuntimeException('Could not verify MX resolution for example.com');
    }
    echo "DNS: OK\n";
    $main = file_get_contents('/etc/postfix/main.cf');
    if ($main === false) {
        throw new \RuntimeException('Cannot read main.cf');
    }
    echo guidance($main);
    $present = ensureService('/etc/postfix/master.cf', $fix);
    echo $present ? "master.cf: OK\n" : "master.cf: missing strict-mx/unix\n";
    if ($fix) {
        echo "Review the configuration, run postfix check, then reload Postfix manually.\n";
    }
    return $present ? 0 : 1;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    ini_set('display_errors', 'stderr');
    try {
        exit(main($argv));
    } catch (\Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(2);
    }
}
