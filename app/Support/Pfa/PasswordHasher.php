<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/** Storage formats used by pacrypt() after configuration and alias resolution. */
final readonly class PasswordHasher
{
    private string $scheme;

    public function __construct(string $scheme)
    {
        $this->scheme = match ($name = strtoupper($scheme)) {
            'COURIER:SSHA' => 'SSHA',
            'COURIER:SHA256' => 'SHA256',
            default => $name,
        };
    }

    public function hash(#[SensitiveParameter] string $password): string
    {
        return $this->crypt($password);
    }

    public function verify(#[SensitiveParameter] string $password, string $stored): bool
    {
        return $stored !== '' && hash_equals($stored, $this->crypt($password, $stored));
    }

    public function needsRehash(string $stored): bool
    {
        $native = $this->nativeAlgorithm();
        if ($native === null) {
            return false;
        }

        return password_needs_rehash($this->payload($stored), $native);
    }

    private function nativeAlgorithm(): ?string
    {
        return match (explode('.', $this->scheme)[0]) {
            'ARGON2I' => 'argon2i',
            'ARGON2ID' => 'argon2id',
            'BLF-CRYPT', 'CRYPT' => PASSWORD_BCRYPT,
            default => null,
        };
    }

    private function payload(string $stored): string
    {
        $prefix = '{'.$this->scheme.'}';
        if (str_starts_with($stored, $prefix)) {
            $stored = substr($stored, strlen($prefix));
        }

        return str_ends_with($this->scheme, '.B64') ? (base64_decode($stored, true) ?: '') : $stored;
    }

    /** Preserve the caller's hash_equals contract. Empty output denotes failed verification. */
    public function crypt(#[SensitiveParameter] string $password, ?string $stored = null): string
    {
        $stored = $stored === '' ? null : $stored;
        $prefix = '{'.$this->scheme.'}';

        return match ($this->scheme) {
            'PLAIN', 'CLEAR', 'CLEARTEXT' => $stored !== null && ! str_starts_with($stored, $prefix)
                ? $password : $prefix.$password,
            'MD5' => md5($password),
            'PLAIN-MD5' => $prefix.md5($password),
            'COURIER:MD5' => '{MD5}'.base64_encode(md5($password, true)),
            'COURIER:MD5RAW' => '{MD5RAW}'.md5($password),
            'SHA1.HEX' => $prefix.sha1($password),
            'SHA1', 'SHA1.B64', 'SHA256', 'SHA512', 'SHA512.B64' => $prefix.base64_encode(hash(strtolower(explode('.', $this->scheme)[0]), $password, true)),
            'SSHA', 'SSHA512' => $this->saltedDigest($password, $stored, $prefix),
            'ARGON2I', 'ARGON2ID', 'ARGON2I.B64', 'ARGON2ID.B64',
            'BLF-CRYPT', 'BLF-CRYPT.B64', 'CRYPT', 'SYSTEM', 'MD5-CRYPT',
            'SHA256-CRYPT', 'SHA256-CRYPT.B64', 'SHA512-CRYPT', 'SHA512-CRYPT.B64' => $this->modularHash($password, $stored, $prefix),
            default => throw new InvalidArgumentException('Unsupported password scheme: '.$this->scheme),
        };
    }

    private function saltedDigest(#[SensitiveParameter] string $password, ?string $stored, string $prefix): string
    {
        $algorithm = $this->scheme === 'SSHA' ? 'sha1' : 'sha512';
        if ($stored === null) {
            $salt = random_bytes(16);
        } else {
            $decoded = base64_decode($this->payload($stored), true);
            $length = $algorithm === 'sha1' ? 20 : 64;
            if ($decoded === false || strlen($decoded) <= $length) {
                return '';
            }
            $salt = substr($decoded, $length);
        }

        return $prefix.base64_encode(hash($algorithm, $password.$salt, true).$salt);
    }

    private function modularHash(#[SensitiveParameter] string $password, ?string $stored, string $prefix): string
    {
        $native = $this->nativeAlgorithm();
        if ($this->scheme === 'SYSTEM' || ($this->scheme === 'CRYPT' && ! str_starts_with($stored ?? '', $prefix))) {
            $prefix = '';
        }

        if ($stored !== null) {
            $raw = $this->payload($stored);
            if ($raw === '' || str_starts_with($raw, '*') || str_contains($raw, "\0")) {
                return '';
            }
            if ($native !== null && $this->scheme !== 'CRYPT') {
                if (str_starts_with($native, 'argon') && ! str_starts_with($raw, '$'.$native.'$')) {
                    return '';
                }
                if ($native === PASSWORD_BCRYPT && ! str_starts_with($raw, '$2')) {
                    return '';
                }

                return password_verify($password, $raw) ? $stored : '';
            }
            $result = crypt($password, $raw);
        } elseif ($native !== null) {
            if (! in_array($native, password_algos(), true)) {
                throw new RuntimeException('Password algorithm unavailable: '.$native);
            }
            $result = password_hash($password, $native);
        } else {
            $salt = match ($this->scheme) {
                'SYSTEM' => bin2hex(random_bytes(1)),
                'MD5-CRYPT' => '$1$'.bin2hex(random_bytes(4)),
                'SHA256-CRYPT', 'SHA256-CRYPT.B64' => '$5$'.bin2hex(random_bytes(8)),
                'SHA512-CRYPT', 'SHA512-CRYPT.B64' => '$6$'.bin2hex(random_bytes(8)),
            };
            $result = crypt($password, $salt);
        }

        if ($result === '' || str_starts_with($result, '*')) {
            if ($stored !== null) {
                return '';
            }
            throw new RuntimeException('Password generation failed for '.$this->scheme);
        }

        return $prefix.(str_ends_with($this->scheme, '.B64') ? base64_encode($result) : $result);
    }
}
