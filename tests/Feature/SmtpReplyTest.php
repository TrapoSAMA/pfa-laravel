<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use PostfixAdmin\VirtualVacation\VacationCli;
use ReflectionMethod;
use RuntimeException;

final class SmtpReplyTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2).'/scripts/vacation.php';
        require_once dirname(__DIR__, 2).'/app/Support/Pfa/functions.inc.php';
    }

    public function test_both_readers_accept_complete_replies_and_preserve_next_reply(): void
    {
        foreach ([false, true] as $vacation) {
            $stream = fopen('php://memory', 'w+');
            $reply = "250-host\r\n250 STARTTLS\r\n";
            fwrite($stream, $reply."220\r\n");
            rewind($stream);
            if ($vacation) {
                self::assertSame([250, "250-host\n250 STARTTLS"], (new ReflectionMethod(VacationCli::class, 'smtpReadResponse'))->invoke(new VacationCli, $stream));
            } else {
                self::assertSame($reply, smtp_get_response($stream));
            }
            self::assertTrue(smtp_expect($stream, 220));
            fclose($stream);
        }
    }

    public function test_vacation_errors_only_report_the_operation_and_status(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^SMTP authentication failed with status 535$/');
        (new ReflectionMethod(VacationCli::class, 'smtpExpect'))->invoke(new VacationCli, [535, '535 secret'], [235], 'authentication');
    }

    public function test_invalid_replies_are_rejected_without_echoing_server_text(): void
    {
        $reader = new ReflectionMethod(VacationCli::class, 'smtpReadResponse');
        foreach (["250-secret\r\n", '250 secret', "250-secret\r\n550 error\r\n", '250 secret'.str_repeat('x', 501)."\r\n", str_repeat("250-secret\r\n", 64)."250 OK\r\n"] as $reply) {
            $stream = fopen('php://memory', 'w+');
            fwrite($stream, $reply);
            rewind($stream);
            self::assertFalse(smtp_expect($stream, 250));
            rewind($stream);
            try {
                $reader->invoke(new VacationCli, $stream);
                self::fail('Invalid reply accepted');
            } catch (RuntimeException $error) {
                self::assertStringNotContainsString('secret', $error->getMessage());
            } finally {
                fclose($stream);
            }
        }
    }
}
