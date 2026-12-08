<?php

namespace App\Services;

use App\Models\Vendor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SupplierResolutionService
{
    /**
     * @return array{status: string, vendor: ?Vendor, matched_on?: string, reason?: string, message?: string}
     */
    public function resolve(string $name, string $email): array
    {
        $normalizedName = Vendor::normalizeName($name);
        $normalizedEmail = Vendor::normalizeEmail($email);

        $emailMatches = $normalizedEmail === ''
            ? collect()
            : Vendor::query()
                ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                ->orderBy('id')
                ->get();
        $nameMatches = $normalizedName === ''
            ? collect()
            : $this->findNameMatches($normalizedName);

        if ($emailMatches->count() > 1) {
            return $this->reviewResult(
                'Multiple suppliers share the normalized email address.',
                'multiple_email_matches',
                $emailMatches->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            );
        }

        if ($emailMatches->count() === 1) {
            $emailVendor = $emailMatches->first();
            if ($nameMatches->count() === 0) {
                if (
                    $normalizedName !== ''
                    && Vendor::normalizeName((string) $emailVendor->name) !== $normalizedName
                ) {
                    return $this->reviewResult(
                        'The normalized email and company name identify different suppliers.',
                        'email_name_conflict',
                        [(int) $emailVendor->id],
                    );
                }

                return $this->matchedResult($emailVendor, 'email');
            }
            if ($nameMatches->count() === 1 && $nameMatches->first()->id === $emailVendor->id) {
                return $this->matchedResult($emailVendor, 'email_and_name');
            }

            return $this->reviewResult(
                'The normalized email and company name identify different suppliers.',
                'email_name_conflict',
                $emailMatches->merge($nameMatches)->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            );
        }

        if ($nameMatches->count() > 1) {
            return $this->reviewResult(
                'Multiple suppliers share the normalized company name.',
                'multiple_name_matches',
                $nameMatches->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            );
        }

        if ($nameMatches->count() === 1) {
            $nameVendor = $nameMatches->first();
            $existingEmail = Vendor::normalizeEmail((string) $nameVendor->email);
            if ($normalizedEmail !== '' && $this->isReliableEmail($existingEmail) && $existingEmail !== $normalizedEmail) {
                return $this->reviewResult(
                    'The company name matches a supplier with a different email address.',
                    'name_email_conflict',
                    [(int) $nameVendor->id],
                );
            }

            return $this->matchedResult($nameVendor, 'name');
        }

        return [
            'status' => 'unmatched',
            'vendor' => null,
        ];
    }

    /**
     * Resolve and create atomically when no supplier matches.
     *
     * @param  callable(string, string): Vendor  $create
     * @param  callable(Vendor): void|null  $onMatch
     * @return array{status: string, vendor: ?Vendor, matched_on?: string, reason?: string, message?: string}
     */
    public function resolveOrCreate(
        string $name,
        string $email,
        callable $create,
        ?callable $onMatch = null,
    ): array {
        $normalizedEmail = Vendor::normalizeEmail($email);
        $normalizedName = Vendor::normalizeName($name);
        if ($normalizedEmail === '' || $normalizedName === '') {
            throw new \InvalidArgumentException('Supplier name and email are required for identity resolution.');
        }

        try {
            return $this->withIdentityLocks($normalizedName, $normalizedEmail, function () use (
                $name,
                $normalizedEmail,
                $create,
                $onMatch,
            ) {
                return DB::transaction(function () use ($name, $normalizedEmail, $create, $onMatch) {
                    $resolved = $this->resolve($name, $normalizedEmail);
                    if ($resolved['status'] !== 'unmatched') {
                        if ($resolved['status'] === 'matched' && $onMatch !== null) {
                            $onMatch($resolved['vendor']);
                        }

                        return $resolved;
                    }

                    return [
                        'status' => 'created',
                        'vendor' => $create(trim($name), $normalizedEmail),
                    ];
                });
            });
        } catch (QueryException $exception) {
            if (! $this->isDuplicateKey($exception)) {
                throw $exception;
            }

            $resolved = $this->resolve($name, $normalizedEmail);
            if ($resolved['status'] === 'matched') {
                if ($onMatch !== null) {
                    $onMatch($resolved['vendor']);
                }

                return $resolved;
            }

            throw $exception;
        }
    }

    /**
     * @return Collection<int, Vendor>
     */
    /** @var array<string, list<int>>|null normalized name => vendor ids */
    private ?array $nameIndex = null;

    private ?string $nameIndexSignature = null;

    private function findNameMatches(string $normalizedName): Collection
    {
        $ids = $this->nameIndex()[$normalizedName] ?? [];
        if ($ids === []) {
            return collect();
        }

        // Load the candidates fresh and re-check, so a stale index can never produce a wrong match.
        return Vendor::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->filter(fn (Vendor $vendor) => Vendor::normalizeName($vendor->name) === $normalizedName)
            ->values();
    }

    /**
     * Normalized vendor names, built once and reused while the vendors table
     * is unchanged. Comparing names needs PHP normalization, so without this
     * every lookup loaded every vendor, which made classifying many
     * QuickBooks suppliers slow. The signature query sees rows created or
     * renamed in the current request or transaction, so a vendor created by an
     * import is matched straight away.
     *
     * @return array<string, list<int>>
     */
    private function nameIndex(): array
    {
        $state = Vendor::query()->toBase()->selectRaw('COUNT(*) as total, MAX(id) as max_id, MAX(updated_at) as max_updated')->first();
        $signature = implode('|', [(int) ($state->total ?? 0), (int) ($state->max_id ?? 0), (string) ($state->max_updated ?? '')]);
        if ($this->nameIndex !== null && $this->nameIndexSignature === $signature) {
            return $this->nameIndex;
        }

        $index = [];
        foreach (Vendor::query()->toBase()->orderBy('id')->get(['id', 'name']) as $vendor) {
            $index[Vendor::normalizeName($vendor->name)][] = (int) $vendor->id;
        }
        $this->nameIndex = $index;
        $this->nameIndexSignature = $signature;

        return $index;
    }

    /**
     * @return array{status: string, vendor: Vendor, matched_on: string}
     */
    private function matchedResult(Vendor $vendor, string $matchedOn): array
    {
        return [
            'status' => 'matched',
            'vendor' => $vendor,
            'matched_on' => $matchedOn,
        ];
    }

    /**
     * @return array{status: string, vendor: null, reason: string, message: string}
     */
    /**
     * @param list<int> $candidateVendorIds
     * @return array{status: string, vendor: null, reason: string, message: string, candidate_vendor_ids: list<int>}
     */
    private function reviewResult(string $message, string $reason = 'supplier_identity_ambiguous', array $candidateVendorIds = []): array
    {
        return [
            'status' => 'review_required',
            'vendor' => null,
            'reason' => $reason,
            'message' => $message,
            'candidate_vendor_ids' => $candidateVendorIds,
        ];
    }

    private function isReliableEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && ! str_contains(strtolower($email), '@supplier.placeholder');
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            || str_contains(strtolower($exception->getMessage()), 'duplicate');
    }

    private function withIdentityLocks(string $normalizedName, string $normalizedEmail, callable $callback): mixed
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            return $callback();
        }

        $lockNames = [
            'scm_supplier_'.substr(hash('sha256', 'email:'.$normalizedEmail), 0, 48),
            'scm_supplier_'.substr(hash('sha256', 'name:'.$normalizedName), 0, 48),
        ];
        sort($lockNames);
        $acquired = [];

        try {
            foreach (array_unique($lockNames) as $lockName) {
                $lock = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);
                if ((int) ($lock->acquired ?? 0) !== 1) {
                    throw new \RuntimeException('Supplier identity is busy. Please retry the request.');
                }
                $acquired[] = $lockName;
            }

            return $callback();
        } finally {
            $this->releaseIdentityLocks($connection, $acquired);
        }
    }

    /**
     * @param  list<string>  $acquired
     */
    private function releaseIdentityLocks($connection, array $acquired): void
    {
        foreach (array_reverse($acquired) as $lockName) {
            try {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            } catch (\Throwable $exception) {
                \Log::warning('Failed to release supplier identity lock.', [
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
