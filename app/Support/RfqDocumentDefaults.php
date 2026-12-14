<?php

namespace App\Support;

/**
 * Defaults for the multi-line RFQ document (Emerald RFQ template).
 */
final class RfqDocumentDefaults
{
    /** Incoterms 2020. */
    public const INCOTERMS = [
        'EXW' => 'EXW — Ex Works',
        'FCA' => 'FCA — Free Carrier',
        'CPT' => 'CPT — Carriage Paid To',
        'CIP' => 'CIP — Carriage and Insurance Paid To',
        'DAP' => 'DAP — Delivered at Place',
        'DPU' => 'DPU — Delivered at Place Unloaded',
        'DDP' => 'DDP — Delivered Duty Paid',
        'FAS' => 'FAS — Free Alongside Ship',
        'FOB' => 'FOB — Free on Board',
        'CFR' => 'CFR — Cost and Freight',
        'CIF' => 'CIF — Cost, Insurance and Freight',
    ];

    public const MAX_CUSTOM_FIELDS = 20;

    public const MAX_LINE_CUSTOM_COLUMNS = 8;

    /**
     * Standard RFQ terms, pre-filled on new RFQs (editable per RFQ).
     * Adapted from the Emerald RFQ template: currency follows each line and the
     * validity period follows the RFQ's "Quote validity" field.
     */
    public const TERMS = [
        "Supplier's response to this RFQ must be submitted through the Emerald vendor portal or, where instructed, by e-mail to the attention of the Requester specified above.",
        'The quantity specified above is provided as a best estimate only. Emerald reserves the right to order the quantity that it requires.',
        'Prices must be quoted in the currency stated for each item and must include freight, in-transit insurance and unloading of the goods at Emerald Industrial. Title and risk remain with the Supplier until delivery to the delivery address/destination stated above.',
        'Where taxes (i.e. VAT) are applicable, they should be included and stated as a separate line.',
        "Terms of payment shall be Net 30 days from the date the Supplier's invoice and evidence of delivery (where applicable) are submitted to Emerald Industrial Accounts Payable.",
        "Supplier's proposal shall be valid for the quote validity period stated above, from the date of Supplier's submission.",
        'Price is significant but not the only factor in determining Supplier selection. The award may be made to the Supplier(s) whose proposal(s) is (are) determined to be of highest value in terms of quality and price.',
        'Emerald Industrial reserves the right to request the Supplier(s) to demonstrate that adequate skills, equipment and resources are available for performance of the services.',
        'Emerald Industrial reserves the right to request any additional information that it deems necessary in order to make a decision on any proposal.',
        'Emerald Industrial reserves the right to reject any or all proposals after evaluation. Rejection of all proposals will mean that Emerald Industrial, in its own best interest at this time, has determined not to pursue the acquisition.',
        'Supplier who submits a proposal to Emerald Industrial in response to this RFQ must be licensed/certified to deliver the service/product of the RFQ. Where necessary, Emerald Industrial may request the Supplier to share a copy of the license/certification/attestation.',
        'Any resulting purchase shall be subject to Emerald Industrial Terms and Conditions of Purchase.',
        'Any proposal not supported by the information requested in the RFQ, or not complying with the RFQ requirements, may not be considered.',
        'All supplies must be in adherence to the specification. On no condition should the specification be changed without alignment with Emerald Industrial, even where such change is beneficial to Emerald Industrial.',
    ];

    public static function termsText(): string
    {
        $lines = [];
        foreach (self::TERMS as $i => $term) {
            $lines[] = ($i + 1).'. '.$term;
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function incotermOptions(): array
    {
        $out = [];
        foreach (self::INCOTERMS as $code => $label) {
            $out[] = ['value' => $code, 'label' => $label];
        }

        return $out;
    }

    /** @return array{name: string, address: string, website: string} */
    public static function company(): array
    {
        return [
            'name' => (string) env('COMPANY_NAME', 'Emerald Industrial Co. FZE'),
            'address' => (string) env('COMPANY_ADDRESS', 'Plot A10, Calabar Free Trade Zone, Calabar, Cross River 540001 NG'),
            'website' => (string) env('COMPANY_WEBSITE', 'https://emeraldcfze.com/'),
        ];
    }
}
