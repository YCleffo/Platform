<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

/** Independent reference calculation for the authentication fixtures. */
trait GeneratesTotp
{
    private function totp(string $secret, int $timestamp): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin((int) strpos($alphabet, $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $part) {
            $key .= chr(intval($part, 2));
        }
        $counter = intdiv($timestamp, 30);
        $mac = hash_hmac('sha1', pack('N2', intdiv($counter, 4294967296), $counter % 4294967296), $key, true);
        $offset = ord($mac[19]) & 15;
        $value = ((ord($mac[$offset]) & 127) << 24) | ((ord($mac[$offset + 1]) & 255) << 16) | ((ord($mac[$offset + 2]) & 255) << 8) | (ord($mac[$offset + 3]) & 255);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
