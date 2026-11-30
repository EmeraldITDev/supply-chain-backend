<?php

namespace App\Support;

use App\Models\SRF;

/**
 * Links to an SRF's page in the frontend (/srfs/{id}). In-app notifications store
 * the path; emails need the full URL on the frontend domain, not the API's.
 */
final class SrfLinks
{
    public static function number(SRF $srf): string
    {
        return (string) ($srf->formatted_id ?: $srf->srf_id);
    }

    public static function path(SRF $srf): string
    {
        return '/srfs/'.rawurlencode(self::number($srf));
    }

    public static function url(SRF $srf): string
    {
        $base = rtrim((string) config('services.frontend_url', 'https://scm.emeraldcfze.com'), '/');

        return $base.self::path($srf);
    }
}
