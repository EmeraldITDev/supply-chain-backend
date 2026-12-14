<?php

namespace App\Support;

use App\Models\RFQ;

final class RfqLinks
{
    public static function base(): string
    {
        return rtrim((string) config('services.frontend_url', 'https://scm.emeraldcfze.com'), '/');
    }

    public static function workspace(RFQ $rfq): string
    {
        return self::base().'/rfq-requests/'.$rfq->rfq_id;
    }

    public static function vendorPortal(): string
    {
        return self::base().'/vendor-portal';
    }
}
