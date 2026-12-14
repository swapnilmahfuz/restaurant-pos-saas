<?php

namespace App\Support;

use Illuminate\Http\Request;

/** Rough device class from the browser's own headers. Used only to keep counter sales off phones; it is a guard, not a security boundary. */
final class Device
{
    public static function isPhone(Request $request): bool
    {
        if ($request->headers->get('Sec-CH-UA-Mobile') === '?1') {
            return true;
        }

        return (bool) preg_match('/iPhone|iPod|Windows Phone|BlackBerry|Opera Mini|IEMobile|Android.*Mobile|Mobile.*Android/i', (string) $request->userAgent());
    }
}
