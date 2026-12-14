<?php

namespace App\Services\Rfq;

use App\Models\RFQ;
use App\Models\RFQItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Logistics\RendersBladePdf;
use App\Services\PurchaseOrderPdfService;
use App\Support\RfqLinks;

/**
 * Per-vendor RFQ PDF: only the lines assigned to that vendor.
 * Layout is the standard Emerald RFQ; adjust resources/views/pdf/rfq-vendor.blade.php
 * when the business supplies its RFQ template.
 */
class RfqPdfService
{
    use RendersBladePdf;

    public function __construct(private readonly PurchaseOrderPdfService $poPdf)
    {
    }

    public function render(RFQ $rfq, Vendor $vendor, ?User $contact = null): string
    {
        return $this->renderBladePdf('pdf.rfq-vendor', $this->viewData($rfq, $vendor, $contact));
    }

    public function fileName(RFQ $rfq, Vendor $vendor): string
    {
        $slug = preg_replace('/[^A-Za-z0-9]+/', '-', (string) $vendor->name) ?: 'vendor';

        return 'RFQ-'.preg_replace('/[^A-Za-z0-9-]+/', '-', (string) ($rfq->formatted_id ?: $rfq->rfq_id)).'-'.trim($slug, '-').'.pdf';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function vendorLines(RFQ $rfq, Vendor $vendor): array
    {
        $rfq->loadMissing('items.vendorAssignments');

        return $rfq->items
            ->filter(fn (RFQItem $item) => $item->vendorAssignments->contains('vendor_id', $vendor->id))
            ->map(fn (RFQItem $item) => [
                'id' => $item->id,
                'itemName' => $item->item_name,
                'lineType' => $item->line_type,
                'category' => $item->category,
                'description' => $item->description,
                'specifications' => $item->specifications,
                'quantity' => (int) $item->quantity,
                'unit' => $item->unit,
                'currency' => $item->currency,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(RFQ $rfq, Vendor $vendor, ?User $contact): array
    {
        return [
            'logo' => $this->poPdf->logoDataUri(),
            'rfqNumber' => $rfq->formatted_id ?: $rfq->rfq_id,
            'title' => $rfq->title,
            'description' => $rfq->description !== $rfq->title ? $rfq->description : null,
            'department' => $rfq->department,
            'issuedDate' => ($rfq->issued_at ?? now())->format('d M Y'),
            'deadline' => self::formatDeadline($rfq),
            'vendorName' => $vendor->name,
            'vendorEmail' => $vendor->email,
            'isUnregistered' => $vendor->isUnregistered(),
            'contactName' => $contact?->name ?? 'Procurement',
            'contactEmail' => $contact?->email,
            'portalUrl' => RfqLinks::vendorPortal(),
            'lines' => $this->vendorLines($rfq, $vendor),
            'paymentTerms' => $rfq->payment_terms,
            'deliveryTerms' => $rfq->delivery_terms,
            'terms' => $rfq->terms_and_conditions,
            'notes' => $rfq->notes,
        ];
    }

    public static function formatDeadline(RFQ $rfq): string
    {
        $deadline = $rfq->quotation_deadline_at
            ? $rfq->quotation_deadline_at->copy()->timezone(config('app.display_timezone', 'Africa/Lagos'))
            : null;

        return $deadline ? $deadline->format('l, d M Y \a\t H:i').' (WAT)' : ($rfq->deadline?->format('d M Y') ?? 'Not specified');
    }
}
