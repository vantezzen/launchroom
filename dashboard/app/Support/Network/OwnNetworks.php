<?php

declare(strict_types=1);

namespace App\Support\Network;

/**
 * The networks the control plane itself sits on (docs/09 R5): the subnets of
 * this container's interfaces (the compose network with Postgres, Valkey,
 * Zot and Reverb, and its gateway, the host) plus configured extras such as
 * Docker's default bridge gateway. The private-network override never
 * reaches them, by address, not only by service name.
 */
final class OwnNetworks
{
    /**
     * The subnets of this machine's non-loopback interfaces as CIDRs
     * (`172.18.0.4/16`, the address with its prefix length).
     *
     * @return list<string>
     */
    public static function interfaces(): array
    {
        $interfaces = function_exists('net_get_interfaces') ? @net_get_interfaces() : false;

        if (! is_array($interfaces)) {
            return [];
        }

        $cidrs = [];

        foreach ($interfaces as $interface) {
            $unicast = is_array($interface) && is_array($interface['unicast'] ?? null) ? $interface['unicast'] : [];

            foreach ($unicast as $address) {
                $ip = is_array($address) ? ($address['address'] ?? null) : null;
                $mask = is_array($address) ? ($address['netmask'] ?? null) : null;
                $bits = is_string($mask) ? self::prefixLength($mask) : null;

                if (is_string($ip) && IpClassifier::isIp($ip) && $bits !== null && $bits > 0 && ! IpClassifier::inCidr($ip, '127.0.0.0/8') && $ip !== '::1') {
                    $cidrs[] = $ip.'/'.$bits;
                }
            }
        }

        return array_values(array_unique($cidrs));
    }

    /**
     * Valid CIDRs of $values (config strings), others dropped.
     *
     * @param  array<mixed>  $values
     * @return list<string>
     */
    public static function cidrs(array $values): array
    {
        $cidrs = [];

        foreach ($values as $value) {
            if (! is_string($value) || preg_match('#^([0-9a-fA-F:.]+)/(\d{1,3})$#D', trim($value), $m) !== 1 || ! IpClassifier::isIp($m[1])) {
                continue;
            }

            $max = str_contains($m[1], ':') ? 128 : 32;

            if ((int) $m[2] <= $max) {
                $cidrs[] = $m[1].'/'.$m[2];
            }
        }

        return $cidrs;
    }

    /** "255.255.0.0" → 16; null for a netmask that isn't contiguous ones. */
    private static function prefixLength(string $mask): ?int
    {
        $packed = IpClassifier::isIp($mask) ? @inet_pton($mask) : false;

        if ($packed === false) {
            return null;
        }

        $bits = '';

        foreach (str_split($packed) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        return preg_match('/^1*0*$/D', $bits) === 1 ? substr_count($bits, '1') : null;
    }
}
