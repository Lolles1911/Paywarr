<?php

namespace Paymenter\Extensions\Servers\Wizarr;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Contracts\Encryption\DecryptException;

final class PlexServerCredential
{
    public const PREFIX = 'paywarr-plex:';

    public static function seal(string $address, string $token): string
    {
        return self::PREFIX . Crypt::encryptString(json_encode([
            'address' => self::address($address),
            'token' => $token,
        ], JSON_THROW_ON_ERROR));
    }

    public static function open(string $value, string $address): string
    {
        try {
            $credential = json_decode(Crypt::decryptString(substr($value, strlen(self::PREFIX))), true);
        } catch (DecryptException) {
            return '';
        }

        return ($credential['address'] ?? null) === self::address($address) ? (string) ($credential['token'] ?? '') : '';
    }

    private static function address(string $address): string
    {
        return strtolower(rtrim(trim($address), '/'));
    }
}
