<?php

namespace App\Services\Rfq;

use App\Models\RFQ;
use App\Models\RFQItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Logistics\RendersBladePdf;
use App\Services\PurchaseOrderPdfService;
use App\Support\RfqDocumentDefaults;
use App\Support\RfqLinks;

/**
 * Per-vendor RFQ PDF: only the lines assigned to that vendor.
 * Layout follows the Emerald "REQUEST FOR QUOTATION (RFQ)" template.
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
                'partNumber' => $item->part_number,
                'customValues' => $item->custom_values ?? [],
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(RFQ $rfq, Vendor $vendor, ?User $contact): array
    {
        $rfq->loadMissing('creator:id,name,email');
        $validity = $rfq->quote_validity_days;

        return [
            'company' => RfqDocumentDefaults::company(),
            'requesterName' => $rfq->creator?->name,
            'requesterEmail' => $rfq->creator?->email,
            'requesterPhone' => $rfq->requester_phone,
            'incoterm' => $rfq->incoterm,
            'quoteValidity' => $validity ? $validity.' day'.($validity === 1 ? '' : 's') : null,
            'customFields' => array_values($rfq->custom_fields ?? []),
            'lineColumns' => array_values($rfq->line_custom_columns ?? []),
            'termsList' => self::termsList($rfq->terms_and_conditions),
            'logo' => $this->poPdf->logoDataUri(),
            'rfqNumber' => $rfq->formatted_id ?: $rfq->rfq_id,
            'title' => $rfq->title,
            'description' => $rfq->description !== $rfq->title ? $rfq->description : null,
            'department' => $rfq->department,
            'issuedDate' => self::ordinalDate($rfq->issued_at ?? now()),
            'closingDate' => $rfq->quotation_deadline_at ? self::ordinalDate($rfq->quotation_deadline_at) : ($rfq->deadline ? self::ordinalDate($rfq->deadline) : '—'),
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

    /**
     * Split terms into numbered items: one per line, existing "1." / "1)" prefixes removed.
     *
     * @return list<string>
     */
    public static function termsList(?string $terms): array
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', (string) $terms) ?: []),
            fn (string $l) => $l !== '',
        ));
        $numbered = '/^\d{1,3}\s*[.)\-:]\s*/';
        $hasNumbers = (bool) array_filter($lines, fn (string $l) => preg_match($numbered, $l) === 1);

        if (! $hasNumbers) {
            return $lines; // one term per line
        }

        $out = [];
        foreach ($lines as $line) {
            if (preg_match($numbered, $line) === 1 || $out === []) {
                $out[] = (string) preg_replace($numbered, '', $line, 1);
            } else {
                // Continuation of the previous numbered term.
                $out[count($out) - 1] .= ' '.$line;
            }
        }

        return $out;
    }

    private static function ordinalDate(\DateTimeInterface $date): string
    {
        $local = \Illuminate\Support\Carbon::instance($date)->timezone(config('app.display_timezone', 'Africa/Lagos'));

        return $local->format('F jS, Y');
    }

    public static function formatDeadline(RFQ $rfq): string
    {
        $deadline = $rfq->quotation_deadline_at
            ? $rfq->quotation_deadline_at->copy()->timezone(config('app.display_timezone', 'Africa/Lagos'))
            : null;

        return $deadline ? $deadline->format('l, d M Y \a\t H:i').' (WAT)' : ($rfq->deadline?->format('d M Y') ?? 'Not specified');
    }
}
