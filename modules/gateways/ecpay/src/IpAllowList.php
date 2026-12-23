<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 通知來源的 IP 允許清單（選用）。
 *
 * 以空白、逗號或分號分隔的 IP 或 CIDR 網段，支援 IPv4 與 IPv6。
 * 清單為空表示不限制；格式錯誤的項目不會符合任何來源。
 */
final class IpAllowList
{
    public static function isEmpty(string $list): bool
    {
        return self::entries($list) === [];
    }

    public static function allows(string $list, string $ip): bool
    {
        $entries = self::entries($list);
        if ($entries === []) {
            return true;
        }

        $address = self::pack($ip);
        if ($address === null) {
            return false;
        }

        foreach ($entries as $entry) {
            if (self::matches($entry, $address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function entries(string $list): array
    {
        $parts = preg_split('/[\s,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : array_values($parts);
    }

    private static function matches(string $entry, string $address): bool
    {
        $bits = null;
        if (str_contains($entry, '/')) {
            [$entry, $prefix] = explode('/', $entry, 2);
            if (preg_match('/\A[0-9]{1,3}\z/', $prefix) !== 1) {
                return false;
            }
            $bits = (int) $prefix;
        }

        $network = self::pack($entry);
        if ($network === null || strlen($network) !== strlen($address)) {
            return false;
        }

        $max = strlen($network) * 8;
        $bits ??= $max;
        if ($bits > $max) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($network, 0, $bytes) !== substr($address, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($network[$bytes]) & $mask) === (ord($address[$bytes]) & $mask);
    }

    /**
     * 轉為二進位位址；IPv4-mapped IPv6（::ffff:a.b.c.d）視為 IPv4。
     */
    private static function pack(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($ip);
        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xFF\xFF")) {
            return substr($packed, 12);
        }

        return $packed;
    }
}
