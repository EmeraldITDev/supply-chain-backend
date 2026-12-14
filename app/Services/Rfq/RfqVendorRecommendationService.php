<?php

namespace App\Services\Rfq;

use App\Models\RFQ;
use App\Models\RFQItem;
use App\Models\Vendor;
use App\Support\ItemTextMatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Explainable vendor recommendations for a multi-line RFQ, built only from
 * data the system already holds:
 *   - supplied a similar item on a previous PO   (40)
 *   - quoted a similar item before               (25)
 *   - vendor category matches the line category  (25)
 *   - track record: rating + on-time share       (10, tie-breaker only)
 * Levels: Strong ≥ 70, Good ≥ 40, Possible ≥ 15. Every point is backed by a reason.
 */
class RfqVendorRecommendationService
{
    private const W_SUPPLIED = 40;

    private const W_QUOTED = 25;

    private const W_CATEGORY = 25;

    private const W_TRACK = 10;

    private const MIN_SIMILARITY = 0.34;

    private const LEVEL_STRONG = 70;

    private const LEVEL_GOOD = 40;

    private const LEVEL_POSSIBLE = 15;

    /**
     * @return list<array<string, mixed>>
     */
    public function recommend(RFQ $rfq, int $limit = 10): array
    {
        $rfq->loadMissing('items.vendorAssignments');
        $lines = $rfq->items->map(fn (RFQItem $item) => [
            'item' => $item,
            'tokens' => ItemTextMatcher::tokens($item->item_name, $item->description, $item->specifications),
            'category' => mb_strtolower(trim((string) $item->category)),
            'assigned' => $item->vendorAssignments->pluck('vendor_id')->map(fn ($id) => (int) $id)->all(),
        ])->values();

        if ($lines->isEmpty()) {
            return [];
        }

        $terms = ItemTextMatcher::searchTerms($lines->flatMap(fn ($l) => $l['tokens'])->all(), 12);
        $categories = $lines->pluck('category')->filter()->unique()->values()->all();

        $supplied = $this->suppliedHistory($terms);
        $quoted = $this->quotedHistory($terms, $rfq->id);

        $candidateIds = collect()
            ->merge($supplied->pluck('vendor_id'))
            ->merge($quoted->pluck('vendor_id'))
            ->merge($this->categoryVendorIds($categories))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($candidateIds->isEmpty()) {
            return [];
        }

        $vendors = Vendor::query()
            ->whereIn('id', $candidateIds)
            ->whereIn('status', Vendor::RFQ_ELIGIBLE_STATUSES)
            ->with('users:id,vendor_id')
            ->get()
            ->keyBy('id');

        $suppliedByVendor = $supplied->groupBy('vendor_id');
        $quotedByVendor = $quoted->groupBy('vendor_id');
        $results = [];

        foreach ($vendors as $vendorId => $vendor) {
            $vendorCategories = $this->vendorCategories($vendor);
            $track = $this->trackRecord($vendor);
            $lineResults = [];

            foreach ($lines as $line) {
                if (in_array((int) $vendorId, $line['assigned'], true)) {
                    continue;
                }

                $score = 0.0;
                $reasons = [];

                $best = $this->bestMatch($line['tokens'], $suppliedByVendor->get($vendorId, collect()));
                if ($best !== null) {
                    $score += self::W_SUPPLIED * $best['similarity'];
                    $reasons[] = [
                        'type' => 'supplied',
                        'text' => "Supplied '{$best['row']->label}'".($best['row']->reference ? " on PO {$best['row']->reference}" : '').$this->when($best['row']->at),
                    ];
                }

                $bestQuote = $this->bestMatch($line['tokens'], $quotedByVendor->get($vendorId, collect()));
                if ($bestQuote !== null) {
                    $score += self::W_QUOTED * $bestQuote['similarity'];
                    $reasons[] = [
                        'type' => 'quoted',
                        'text' => "Quoted '{$bestQuote['row']->label}'".$this->when($bestQuote['row']->at),
                    ];
                }

                if ($line['category'] !== '' && in_array($line['category'], $vendorCategories, true)) {
                    $score += self::W_CATEGORY;
                    $reasons[] = ['type' => 'category', 'text' => 'Category: '.$line['item']->category];
                }

                if ($score > 0 && $track !== null) {
                    $score += self::W_TRACK * $track['score'];
                }

                if ($score >= self::LEVEL_POSSIBLE) {
                    $lineResults[] = [
                        'rfqItemId' => $line['item']->id,
                        'itemName' => $line['item']->item_name,
                        'score' => round($score, 1),
                        'level' => $this->level($score),
                        'reasons' => $reasons,
                    ];
                }
            }

            if ($lineResults === []) {
                continue;
            }

            $bestScore = max(array_column($lineResults, 'score'));
            $coverage = count(array_filter($lineResults, fn ($r) => $r['score'] >= self::LEVEL_GOOD));
            $reasons = collect($lineResults)->flatMap(fn ($r) => $r['reasons'])->unique('text')->values();
            if ($track !== null && $track['text'] !== null) {
                $reasons->push(['type' => 'track_record', 'text' => $track['text']]);
            }

            $results[] = [
                'vendor' => [
                    'id' => $vendor->id,
                    'vendorId' => $vendor->vendor_id,
                    'name' => $vendor->name,
                    'email' => $vendor->email,
                    'category' => $vendor->category,
                    'isUnregistered' => $vendor->isUnregistered(),
                ],
                'level' => $this->level($bestScore),
                'score' => $bestScore,
                'coverage' => $coverage,
                'lineCount' => $lines->count(),
                'matchedLineIds' => array_column($lineResults, 'rfqItemId'),
                'lines' => $lineResults,
                'reasons' => $reasons->take(5)->all(),
            ];
        }

        usort($results, fn ($a, $b) => [$b['score'], $b['coverage'], count($b['matchedLineIds'])]
            <=> [$a['score'], $a['coverage'], count($a['matchedLineIds'])]);

        return array_slice($results, 0, $limit);
    }

    /**
     * Items on issued POs (PO-backed MRFs with a PO number and selected vendor).
     *
     * @param  list<string>  $terms
     * @return Collection<int, object>
     */
    private function suppliedHistory(array $terms): Collection
    {
        if ($terms === []) {
            return collect();
        }

        return DB::table('mrf_line_items as i')
            ->join('m_r_f_s as m', 'm.id', '=', 'i.mrf_id')
            ->whereNotNull('m.selected_vendor_id')
            ->whereNotNull('m.po_number')
            ->where('m.po_number', '!=', '')
            ->where(fn ($q) => $this->likeAny($q, ['i.item_name', 'i.description', 'i.specifications'], $terms))
            ->orderByDesc('m.id')
            ->limit(1500)
            ->get([
                'm.selected_vendor_id as vendor_id',
                'i.item_name as label',
                'i.description',
                'i.specifications',
                'm.po_number as reference',
                'm.created_at as at',
            ]);
    }

    /**
     * Previous quotation lines + price-comparison rows for the vendor (won or not).
     *
     * @param  list<string>  $terms
     * @return Collection<int, object>
     */
    private function quotedHistory(array $terms, int $excludeRfqId): Collection
    {
        if ($terms === []) {
            return collect();
        }

        $quotes = DB::table('quotation_items as qi')
            ->join('quotations as q', 'q.id', '=', 'qi.quotation_id')
            ->whereNotNull('q.vendor_id')
            ->where(fn ($w) => $w->whereNull('q.rfq_id')->orWhere('q.rfq_id', '!=', $excludeRfqId))
            ->where(fn ($q) => $this->likeAny($q, ['qi.item_name', 'qi.description', 'qi.specifications'], $terms))
            ->orderByDesc('q.id')
            ->limit(1500)
            ->get([
                'q.vendor_id',
                'qi.item_name as label',
                'qi.description',
                'qi.specifications',
                DB::raw('NULL as reference'),
                'q.created_at as at',
            ]);

        $comparisons = DB::table('price_comparisons as pc')
            ->where(fn ($q) => $this->likeAny($q, ['pc.item_description'], $terms))
            ->orderByDesc('pc.id')
            ->limit(1500)
            ->get([
                'pc.vendor_id',
                'pc.item_description as label',
                DB::raw('NULL as description'),
                DB::raw('NULL as specifications'),
                DB::raw('NULL as reference'),
                'pc.created_at as at',
            ]);

        return $quotes->concat($comparisons);
    }

    /**
     * @param  list<string>  $categories  lowercase
     * @return list<int>
     */
    private function categoryVendorIds(array $categories): array
    {
        if ($categories === []) {
            return [];
        }

        return Vendor::query()
            ->whereIn('status', Vendor::RFQ_ELIGIBLE_STATUSES)
            ->where(function ($q) use ($categories) {
                foreach ($categories as $category) {
                    $like = '%'.$category.'%';
                    $q->orWhereRaw('LOWER(category) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(category_other) LIKE ?', [$like]);
                }
            })
            ->limit(500)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $terms
     */
    private function likeAny($query, array $columns, array $terms): void
    {
        foreach ($terms as $term) {
            foreach ($columns as $column) {
                $query->orWhereRaw("LOWER({$column}) LIKE ?", ['%'.$term.'%']);
            }
        }
    }

    /**
     * @param  list<string>  $lineTokens
     * @param  Collection<int, object>  $rows
     * @return array{similarity: float, row: object}|null
     */
    private function bestMatch(array $lineTokens, Collection $rows): ?array
    {
        $best = null;
        foreach ($rows as $row) {
            $sim = ItemTextMatcher::similarity(
                $lineTokens,
                ItemTextMatcher::tokens($row->label, $row->description ?? null, $row->specifications ?? null),
            )['score'];

            if ($sim >= self::MIN_SIMILARITY && ($best === null || $sim > $best['similarity'])) {
                $best = ['similarity' => $sim, 'row' => $row];
            }
        }

        return $best;
    }

    /**
     * @return list<string> lowercase
     */
    private function vendorCategories(Vendor $vendor): array
    {
        $raw = implode(',', array_filter([(string) $vendor->category, (string) $vendor->category_other]));

        return collect(explode(',', $raw))
            ->map(fn ($c) => mb_strtolower(trim($c)))
            ->filter(fn ($c) => $c !== '' && $c !== 'unknown')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array{score: float, text: ?string}|null
     */
    private function trackRecord(Vendor $vendor): ?array
    {
        $rating = (float) ($vendor->rating ?? 0);
        $completed = (int) ($vendor->completed_orders ?? 0);
        $onTime = $completed > 0 ? min(1.0, (int) ($vendor->on_time_deliveries ?? 0) / $completed) : null;

        if ($rating <= 0 && $onTime === null) {
            return null;
        }

        $parts = [];
        $score = 0.0;
        $weights = 0.0;
        if ($rating > 0) {
            $parts[] = number_format($rating, 1).' rating';
            $score += min(1.0, $rating / 5);
            $weights++;
        }
        if ($onTime !== null) {
            $parts[] = round($onTime * 100).'% on time';
            $score += $onTime;
            $weights++;
        }

        return ['score' => $weights > 0 ? $score / $weights : 0.0, 'text' => implode(' · ', $parts) ?: null];
    }

    private function level(float $score): string
    {
        return match (true) {
            $score >= self::LEVEL_STRONG => 'strong',
            $score >= self::LEVEL_GOOD => 'good',
            default => 'possible',
        };
    }

    private function when(mixed $at): string
    {
        if (! $at) {
            return '';
        }

        try {
            return ' ('.Carbon::parse($at)->format('M Y').')';
        } catch (\Throwable) {
            return '';
        }
    }
}
