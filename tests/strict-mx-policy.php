<?php
declare(strict_types=1);

use StrictMx\Policy;
use StrictMx\Resolver;
use function StrictMx\ensureService;
use function StrictMx\guidance;

require dirname(__DIR__) . '/scripts/strict-mx-policy.php';

function verify(bool $value): void
{
    if (!$value) {
        throw new RuntimeException('Assertion failed at line ' . debug_backtrace()[0]['line']);
    }
}

$file = tempnam(sys_get_temp_dir(), 'strict-mx-');
try {
    $original = "# strict-mx unix ignored\nsmtp      inet  n       -       y       -       -       smtpd";
    file_put_contents($file, $original);
    verify(!ensureService($file, false));
    verify(file_get_contents($file) === $original);
    verify(ensureService($file, true));
    verify(ensureService($file, true));
    $expected = $original . "\nstrict-mx unix  -       n       n       -       10      spawn\n"
        . "        user=nobody argv=/usr/bin/php " . realpath(dirname(__DIR__) . '/scripts/strict-mx-policy.php') . "\n";
    verify(file_get_contents($file) === $expected);
    foreach ([$expected . "strict-mx unix - n n - 10 spawn\n", str_replace('user=nobody', 'user=other', $expected)] as $bad) {
        file_put_contents($file, $bad);
        try {
            ensureService($file, true);
            verify(false);
        } catch (RuntimeException $error) {
            verify(str_contains($error->getMessage(), 'strict-mx/unix'));
        }
        verify(file_get_contents($file) === $bad);
    }
    verify(str_contains(guidance("smtpd_recipient_restrictions =\n    reject_unauth_destination\n"), "\n    check_policy_service"));
    verify(str_contains(guidance(''), "\n        check_policy_service"));
} finally {
    unlink($file);
}

$policy = new Policy(static fn($name) => match ($name) {
    'mx.test' => 'ok',
    'err.test' => throw new RuntimeException('timeout'),
    default => 'no-mx',
});
$in = fopen('php://memory', 'w+');
$out = fopen('php://memory', 'w+');
fwrite($in, "protocol_state=DATA\nrecipient=a@none.test\n\nrecipient=a@MX.TEST.\n\nrecipient=b@err.test\n\nrecipient=c@none.test\n\n");
rewind($in);
$policy->serve($in, $out);
rewind($out);
verify(str_starts_with(stream_get_contents($out), str_repeat("action=DUNNO\n\n", 3) . "action=550 5.1.2 "));
verify($policy->decide(['recipient' => 'x@bad..test'])[1] === 'invalid');
verify($policy->decide([])[0] === 'DUNNO');

$q = "\x02mx\x04test\0" . pack('nn', 15, 1);
$parse = static fn($flags, $count, $body = '') => Resolver::parse(pack('n6', 1, $flags, 1, $count, 0, 0) . $q . $body, 1, 'mx.test', 15);
verify($parse(0x8183, 0) === ['nxdomain', 0]);
verify($parse(0x8180, 0) === ['no-mx', 0]);
verify($parse(0x8380, 0)[0] === 'truncated');
$mx = pack('nnnNn', 0xc00c, 15, 1, 60, 4) . "\0\x0a\xc0\x0c";
verify($parse(0x8180, 1, $mx) === ['ok', 60]);
verify($parse(0x8180, 1, pack('nnnNn', 0xc00c, 15, 1, 60, 3) . "\0\0\0")[0] === 'null-mx');
foreach ([[0x8182, 0], [0x8185, 0], [0x8180, 1], [0x8180, 1, "\xc0\x19"]] as $args) {
    try {
        $parse(...$args);
    } catch (RuntimeException) {
        continue;
    }
    verify(false);
}

if (function_exists('pcntl_fork')) {
    $udp = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    $address = stream_socket_get_name($udp, false);
    $tcp = stream_socket_server("tcp://$address");
    $pid = pcntl_fork();
    verify($pid >= 0);
    if (!$pid) {
        pcntl_alarm(6);
        $packet = stream_socket_recvfrom($udp, 512, 0, $peer);
        stream_socket_sendto($udp, substr($packet, 0, 2) . pack('n5', 0x8380, 1, 0, 0, 0) . $q, 0, $peer);
        $conn = stream_socket_accept($tcp, 3);
        $request = stream_get_contents($conn, strlen($packet) + 2);
        $reply = substr($request, 2, 2) . pack('n5', 0x8180, 1, 1, 0, 0) . $q . $mx;
        fwrite($conn, pack('n', strlen($reply)) . $reply);
        exit(0);
    }
    fclose($udp);
    fclose($tcp);
    $resolver = new Resolver([$address]);
    verify($resolver->lookup('mx.test') === 'ok');
    pcntl_waitpid($pid, $status);
    verify(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
    verify($resolver->lookup('mx.test') === 'ok');
}
echo "Strict MX tests passed\n";
