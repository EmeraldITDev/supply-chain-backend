<?php

namespace App\Services;

use App\Models\MRF;
use App\Models\PoCreationAttestation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

class PoCreationAttestationService
{
    public function recordFirstCreation(
        MRF $mrf,
        string $poNumber,
        ?User $actor,
        string $source,
        bool $eligible,
    ): ?PoCreationAttestation {
        $existing = PoCreationAttestation::query()
            ->where('mrf_id', $mrf->id)
            ->first();

        if ($existing || ! $eligible || blank($poNumber) || blank($mrf->scm_transaction_id)) {
            return $existing;
        }

        $activatedAt = $this->activationTime();
        if (! mrfUsesFinanceAp($mrf)
            || ! config('finance_ap.enabled')
            || ! filled(config('finance_ap.base_url'))
            || ! filled(config('finance_ap.api_key'))
            || ! $activatedAt
            || now()->lt($activatedAt)) {
            return null;
        }

        return PoCreationAttestation::create([
            'mrf_id' => $mrf->id,
            'procurement_event_id' => (string) Str::uuid(),
            'scm_transaction_id' => (string) $mrf->scm_transaction_id,
            'mrf_reference' => (string) $mrf->mrf_id,
            'formatted_mrf_id' => $mrf->formatted_id,
            'po_number' => $poNumber,
            'source' => $source,
            'integration_activated_at' => $activatedAt,
            'created_by' => $actor?->id,
        ]);
    }

    private function activationTime(): ?CarbonImmutable
    {
        $value = config('finance_ap.provenance_activation_at');
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
