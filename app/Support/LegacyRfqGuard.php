<?php

namespace App\Support;

use App\Models\Quotation;
use App\Models\RFQ;
use Illuminate\Http\JsonResponse;

/**
 * Keeps the legacy MRF-linked RFQ endpoints away from multi-line RFQs, which
 * have their own workflow under /api/rfq-requests.
 */
final class LegacyRfqGuard
{
    public static function forRfq(?RFQ $rfq): ?JsonResponse
    {
        if ($rfq === null || ! $rfq->isMultiLine()) {
            return null;
        }

        return response()->json([
            'success' => false,
            'error' => 'This RFQ uses the multi-line RFQ workflow. Open it from the RFQs page.',
            'code' => 'MULTI_LINE_RFQ',
        ], 409);
    }

    public static function forQuotation(?Quotation $quotation): ?JsonResponse
    {
        if ($quotation === null || $quotation->rfq_id === null) {
            return null;
        }

        return self::forRfq(RFQ::query()->find($quotation->rfq_id));
    }
}
