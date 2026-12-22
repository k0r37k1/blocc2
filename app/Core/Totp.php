<?php

declare(strict_types=1);

namespace Blocc\Core;

/** TOTP nach RFC 6238 (HMAC-SHA1, 30 s, 6 Stellen) auf Basis von HOTP (RFC 4226). Secrets als Base32 (RFC 4648). */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const STEP = 30;

    public static function generateSecret(): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;
        foreach (str_split(random_bytes(20)) as $char) {
            $buffer = ($buffer << 8) | ord($char);
            $bits += 8;
            while ($bits >= 5) {
                $out .= self::ALPHABET[($buffer >> ($bits - 5)) & 31];
                $bits -= 5;
            }
            $buffer &= (1 << $bits) - 1;
        }

        return $out;
    }

    public static function code(string $secret, int $time, int $digits = 6): string
    {
        return self::hotp(self::decode($secret), intdiv($time, self::STEP), $digits);
    }

    /** @return int|null der passende Zeitschritt (zum Sperren wiederverwendeter Codes) oder null */
    public static function verify(string $secret, string $code, int $now, int $window = 1): ?int
    {
        if (preg_match('/^\d{6}\z/', $code) !== 1) {
            return null;
        }
        $key = self::decode($secret);
        $current = intdiv($now, self::STEP);
        for ($step = $current - $window; $step <= $current + $window; $step++) {
            if ($step >= 0 && hash_equals(self::hotp($key, $step, 6), $code)) {
                return $step;
            }
        }

        return null;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        $issuer = rawurlencode($issuer);

        return "otpauth://totp/$issuer:" . rawurlencode($account) . "?secret=$secret&issuer=$issuer&algorithm=SHA1&digits=6&period=" . self::STEP;
    }

    private static function hotp(string $key, int $counter, int $digits): string
    {
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        $o = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$o]) & 0x7f) << 24) | (ord($hash[$o + 1]) << 16) | (ord($hash[$o + 2]) << 8) | ord($hash[$o + 3]);

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    private static function decode(string $secret): string
    {
        $secret = rtrim(strtoupper(str_replace(' ', '', $secret)), '=');
        if ($secret === '') {
            throw new \InvalidArgumentException('Secret ist leer');
        }
        $out = '';
        $buffer = 0;
        $bits = 0;
        foreach (str_split($secret) as $char) {
            $value = strpos(self::ALPHABET, $char);
            if ($value === false) {
                throw new \InvalidArgumentException('Secret ist kein gültiges Base32');
            }
            $buffer = ($buffer << 5) | $value;
            $bits += 5;
            if ($bits >= 8) {
                $out .= chr(($buffer >> ($bits - 8)) & 255);
                $bits -= 8;
                $buffer &= (1 << $bits) - 1;
            }
        }

        return $out;
    }
}
