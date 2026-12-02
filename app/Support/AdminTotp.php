<?php

namespace App\Support;

use InvalidArgumentException;

final class AdminTotp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(20)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) $out .= self::ALPHABET[bindec($chunk)];
        return $out;
    }

    public static function code(string $secret, int $step): string
    {
        if ($step < 0 || !preg_match('/^[A-Z2-7]{32}$/D', $secret)) {
            throw new InvalidArgumentException('Invalid authenticator parameters.');
        }
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $chunk) $key .= chr(bindec($chunk));
        $hash = hash_hmac('sha1', pack('N2', intdiv($step, 4294967296), $step % 4294967296), $key, true);
        $offset = ord($hash[19]) & 15;
        $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff;
        return str_pad((string) ($number % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function matchingStep(string $secret, string $code, int $timestamp, ?int $lastStep = null): ?int
    {
        if (!preg_match('/^[0-9]{6}$/D', $code)) return null;
        $step = intdiv($timestamp, 30);
        foreach ([$step, $step - 1, $step + 1] as $candidate) {
            if ($candidate < 0 || ($lastStep !== null && $candidate <= $lastStep)) continue;
            if (hash_equals(self::code($secret, $candidate), $code)) return $candidate;
        }
        return null;
    }
}
