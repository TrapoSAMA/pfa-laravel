<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Pfa\PasswordHasher;
use PHPUnit\Framework\TestCase;

final class PasswordHasherTest extends TestCase
{
    public function test_existing_passwords_and_new_hashes(): void
    {
        // Generated with postfixadmin/password-hashing 0.0.2 using a synthetic password.
        $fixtures = [
            'COURIER:MD5' => '{MD5}wou5px/SqJSsZZL2Am1Qaw==',
            'COURIER:MD5RAW' => '{MD5RAW}c28bb9a71fd2a894ac6592f6026d506b',
            'COURIER:SSHA' => '{SSHA}ap1qJLX857XgiVOGjNN0nXzeSyZBdDBu',
            'COURIER:SHA256' => '{SHA256}ED1HY3G5guoj+J+x2GThk3xNAkSAoOng50Ag6aqKay0=',
            'SHA1' => '{SHA1}cV0F3E5hd2NmCJz7XD77KQHN5FA=',
            'SHA1.HEX' => '{SHA1.HEX}715d05dc4e61776366089cfb5c3efb2901cde450',
            'SHA1.B64' => '{SHA1.B64}cV0F3E5hd2NmCJz7XD77KQHN5FA=',
            'SSHA' => '{SSHA}AL9FU0pHjQBX0knlstx6xevT+eU3U05H',
            'SSHA512' => '{SSHA512}iwUIeYEPkQksDLlXU77K5jXBQcilcjoGfPl2eWlVKMIiYrhenzA6XYXEISNP9dcRFmyNhGQWJ5bl/4X9EH8jREx2ZE1VTi84VTNFeDNtT0N0Z09Tcmc9PQ==',
            'BLF-CRYPT' => '{BLF-CRYPT}$2y$12$Fg0Z8fAIP7KEUQDEoN5N8e5vEWGBlc2WaaO/PKFMp/vSmfk.lX23u',
            'BLF-CRYPT.B64' => '{BLF-CRYPT.B64}JDJ5JDEyJG04aUVCSFpSRkNseVF0M1ZQeDZTZE9uaVlZV3lTWnU1WHd1dlAxc2lQWmw4QmtMemxqaGlL',
            'SHA512-CRYPT' => '{SHA512-CRYPT}$6$8a541b4c746d3d17$P5FhG85Q7WOpMI4FyoDzY17Q1F5J1OqtDTmepP3KqtP/4KVSDDP9OJLfrOpNtoDnEEBfxBJBEh7ME59I/VtFh/',
            'SHA512-CRYPT.B64' => '{SHA512-CRYPT.B64}JDYkNzIzZWQ3OTEzNjgxZThmYSR5TC5KR1N1TUVDR0cuemNRQmJBTlU0aC9xTm15MnVoR3ZpVVZQSUtYM0VuYVlVTGl5Y2YxbjBPZDZvNUUwMU1qV2JWZlNYUnFsdmU5ZjVOZGdaeTh0Lw==',
            'ARGON2I' => '{ARGON2I}$argon2i$v=19$m=65536,t=4,p=1$WHY0QmltZTM3cURrbmJrWA$ZgZ1kNhxV52wWloowloz4sAy5oR8gT7vIdCpa8T65z8',
            'ARGON2I.B64' => '{ARGON2I.B64}JGFyZ29uMmkkdj0xOSRtPTY1NTM2LHQ9NCxwPTEkUVZWRmFFODRhR3AzY0VOYVRTNXlRZyRlMk1qU0ExSmtJR1VKZ3RFSDZUNHRoaXlMMFFMb1lYZ0hESUtyV0c4aTZr',
            'ARGON2ID' => '{ARGON2ID}$argon2id$v=19$m=65536,t=4,p=1$MkJXdjM1bGtCSGtic240OA$Y+BK5NLFdzewqkM5DmYC4brv50nStMwYUEqlf6zEcds',
            'ARGON2ID.B64' => '{ARGON2ID.B64}JGFyZ29uMmlkJHY9MTkkbT02NTUzNix0PTQscD0xJFkweFRPR2t6WWsxbE5rSkNNVEk1VVEkVmY3N0RKV0N3NkEvKzBFd0hCeWhPT2lMQ2dFcXpjQVdqUHlVSmFGdU02Zw==',
            'SHA256' => '{SHA256}ED1HY3G5guoj+J+x2GThk3xNAkSAoOng50Ag6aqKay0=',
            'SHA256-CRYPT' => '{SHA256-CRYPT}$5$051265c3306ff7d6$sWzwk/lKC1HVTXFkn/JsTcEt19kr10X96thP2GKrRo.',
            'SHA256-CRYPT.B64' => '{SHA256-CRYPT.B64}JDUkNWU3ZGZiM2ZhN2JiZWNhMiQvM0NoWGxMN0ZkZWxnanpHYmNIS3U5cWpPTkJjRkMzdjZzLkRzRWNqU1Yy',
            'SHA512' => '{SHA512}MMI3l6sfqD8KlMwHNhC9+6Uls6djQEH9hUnNv8OdiNjXxAkI81rnM1kOwiO1Wm0gFdGq1HchKLdPosoGDXYkwQ==',
            'SHA512.B64' => '{SHA512.B64}MMI3l6sfqD8KlMwHNhC9+6Uls6djQEH9hUnNv8OdiNjXxAkI81rnM1kOwiO1Wm0gFdGq1HchKLdPosoGDXYkwQ==',
            'MD5-CRYPT' => '{MD5-CRYPT}$1$86d37632$ak1La1hxJr8SvMVlVEBxc0',
            'PLAIN-MD5' => '{PLAIN-MD5}c28bb9a71fd2a894ac6592f6026d506b',
            'MD5' => 'c28bb9a71fd2a894ac6592f6026d506b',
            'CRYPT' => '$2y$10$95b82296449f42075b6a9u6M741KAwN/UYb2KZldRTbMj/czV4R7G',
            'SYSTEM' => 'fbQOieTjjkuxw',
            'PLAIN' => '{PLAIN}Example-42!',
            'CLEAR' => '{CLEAR}Example-42!',
            'CLEARTEXT' => '{CLEARTEXT}Example-42!',
        ];

        foreach ($fixtures as $scheme => $stored) {
            if (str_starts_with($scheme, 'ARGON') && ! in_array(strtolower(explode('.', $scheme)[0]), password_algos(), true)) {
                continue;
            }
            $hasher = new PasswordHasher($scheme);
            $this->assertTrue($hasher->verify('Example-42!', $stored), $scheme);
            $this->assertFalse($hasher->verify('wrong', $stored), $scheme);
            $this->assertTrue($hasher->verify('new password', $hasher->hash('new password')), $scheme);
        }
    }

    public function test_invalid_hashes_do_not_match(): void
    {
        foreach (['*0', '*1', '', '{CRYPT}*0'] as $stored) {
            $this->assertFalse((new PasswordHasher('CRYPT'))->verify('test', $stored));
        }
        $this->assertFalse((new PasswordHasher('SSHA'))->verify('test', '{SSHA}!!!'));
        $this->assertFalse((new PasswordHasher('PLAIN'))->verify('{PLAIN}test', '{PLAIN}test'));
    }

    public function test_bcrypt_cost_check(): void
    {
        $hasher = new PasswordHasher('BLF-CRYPT');
        $this->assertTrue($hasher->needsRehash('{BLF-CRYPT}'.password_hash('test', PASSWORD_BCRYPT, ['cost' => 4])));
        $this->assertFalse($hasher->needsRehash($hasher->hash('test')));
    }
}
