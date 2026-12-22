<?php

namespace Siteinel\Laravel\Storage;

use Siteinel\Core\Ip\IpAddress;

/** Under which name this site remembers something about a visitor's address. */
final class AddressKey
{
    /** One name per IPv6 /64: its owner has endless addresses, and could start over with each. */
    public static function of(string $ip): string
    {
        $address = IpAddress::tryParse($ip);
        if ($address === null || $address->version === 4) {
            return $address?->toString() ?? $ip;
        }

        return inet_ntop(substr($address->packed, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
