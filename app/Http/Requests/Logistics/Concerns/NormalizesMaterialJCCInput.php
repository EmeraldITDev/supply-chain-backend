<?php

namespace App\Http\Requests\Logistics\Concerns;

/**
 * Maps the portal's JCC field names (certification_statement, upper-case
 * condition_on_arrival, linked_po_number) onto the stored columns.
 */
trait NormalizesMaterialJCCInput
{
    protected function prepareForValidation(): void
    {
        $merge = [];

        if (! $this->has('certification_text') && $this->filled('certification_statement')) {
            $merge['certification_text'] = $this->input('certification_statement');
        }

        if (! $this->has('po_number') && $this->filled('linked_po_number')) {
            $merge['po_number'] = $this->input('linked_po_number');
        }

        $condition = $this->input('condition_on_arrival');
        if (is_string($condition)) {
            $condition = strtolower(trim($condition));
            $merge['condition_on_arrival'] = $condition === '' ? null : $condition;
        }

        $lineItems = $this->input('line_items');
        if (is_array($lineItems)) {
            $merge['line_items'] = array_values(array_filter(
                $lineItems,
                fn ($row) => is_array($row) && trim((string) ($row['material_name'] ?? '')) !== ''
            ));
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }
}
