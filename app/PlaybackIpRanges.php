<?php

declare(strict_types=1);

namespace SesamePortal;

final class PlaybackIpRanges
{
    // Store one IPv4/IPv6 address or CIDR per line. An empty list is unrestricted.
    public static function normalize(mixed $input): ?string
    {
        if (!is_string($input) || strlen($input) > 8192) {
            return null;
        }
        $input = trim($input, " \t\r\n");
        if ($input === '') {
            return '';
        }
        $entries = preg_split('/[\s,]+/', $input);
        foreach ($entries as $entry) {
            if (self::network($entry) === null) {
                return null;
            }
        }
        return implode("\n", array_unique($entries));
    }

    public static function allows(?string $ranges, mixed $clientIp): bool
    {
        if ($ranges === null || $ranges === '') {
            return true;
        }
        if (!is_string($clientIp) || !filter_var($clientIp, FILTER_VALIDATE_IP)) {
            return false;
        }
        $address = inet_pton($clientIp);
        foreach (explode("\n", $ranges) as $entry) {
            $network = self::network($entry);
            if ($network === null) {
                continue;
            }
            [$base, $bits] = $network;
            if (strlen($address) !== strlen($base)) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $remaining = $bits % 8;
            if (substr($address, 0, $bytes) === substr($base, 0, $bytes)
                && ($remaining === 0 || (ord($address[$bytes]) >> (8 - $remaining)) === (ord($base[$bytes]) >> (8 - $remaining)))) {
                return true;
            }
        }
        return false;
    }

    private static function network(string $entry): ?array
    {
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        $address = inet_pton($ip);
        $width = strlen($address) * 8;
        if ($prefix !== null && (!ctype_digit($prefix) || (int)$prefix > $width)) {
            return null;
        }
        return [$address, $prefix === null ? $width : (int)$prefix];
    }
}
